<?php
/**
 * Wallet event SMS.
 *
 * Listens to the one transaction hook TeraWallet fires after it records a wallet
 * transaction and sends an SMS for exactly four events:
 *  - cashback of a purchase              (TeraWallet category "cashback")
 *  - referral reward, referrer side      (category registered by this plugin)
 *  - referral gift, invited friend       (category registered by this plugin)
 *  - manual credit by the store          (TeraWallet category "adjustment")
 * Withdrawals, wallet payments, top-ups and every debit stay silent.
 *
 * TeraWallet fires that hook while it still holds a per-user database lock, so
 * the listener only reserves one log row and books the real sending as a
 * background job. The reserved row is the "send only once" guarantee: its key
 * "wallet:{transaction id}" is unique in the table.
 *
 * Verified in TeraWallet 1.7.5:
 *   do_action( 'woo_wallet_transaction_recorded', $transaction_id, $user_id, $stored_amount, $type )
 *   get_wallet_transaction( $transaction_id )  -> row with category, type, amount, currency,
 *                                                 original_amount, original_currency
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Wallet_Sms' ) ) {

	/**
	 * Wallet event SMS.
	 */
	final class WCCC_Wallet_Sms {

		const SEND_HOOK  = 'wccc_send_wallet_sms';
		const CONTEXT    = 'wallet';
		const OPTIN_META = '_wccc_wallet_sms_optin';

		/**
		 * Wire hooks.
		 */
		public function __construct() {
			add_action( 'woo_wallet_transaction_recorded', array( $this, 'on_transaction' ), 30, 4 );
			add_action( self::SEND_HOOK, array( $this, 'send_reserved' ) );
		}

		/**
		 * Are wallet SMS switched on and is the SMS plugin available?
		 *
		 * @return bool
		 */
		public function is_enabled() {
			return (bool) WCCC_Settings::get( 'sms', 'wallet_sms_enabled' ) && WCCC_Deps::sms();
		}

		/**
		 * The four wallet events that may send an SMS: TeraWallet category => text key.
		 *
		 * @return array
		 */
		public static function templates() {
			return array(
				'cashback'                       => 'tmpl_cashback',
				WCCC_Wallet_Bridge::CAT_REFERRER => 'tmpl_referrer',
				WCCC_Wallet_Bridge::CAT_INVITEE  => 'tmpl_invitee',
				'adjustment'                     => 'tmpl_manual',
			);
		}

		/**
		 * Has the customer switched wallet SMS off in the account details form?
		 *
		 * @param int $user_id User.
		 * @return bool
		 */
		public static function allows( $user_id ) {
			return '0' !== (string) get_user_meta( absint( $user_id ), self::OPTIN_META, true );
		}

		/**
		 * Reserve one SMS for a wallet transaction (runs inside TeraWallet's lock: keep it light).
		 *
		 * @param int    $transaction_id Wallet transaction id.
		 * @param int    $user_id       Wallet owner.
		 * @param float  $amount        Stored amount (unused, the row carries the original amount).
		 * @param string $type          "credit" or "debit".
		 */
		public function on_transaction( $transaction_id, $user_id, $amount, $type ) {
			if ( 'credit' !== $type || ! $this->is_enabled() || ! function_exists( 'get_wallet_transaction' ) ) {
				return;
			}
			$transaction = get_wallet_transaction( $transaction_id );
			if ( ! $transaction || empty( $transaction->category ) ) {
				return;
			}
			$templates = self::templates();
			$category  = isset( $transaction->category ) ? (string) $transaction->category : '';
			if ( ! isset( $templates[ $category ] ) ) {
				return;
			}

			$user_id = absint( $user_id );
			$sms     = WCCC_Plugin::instance()->module( 'sms' );
			if ( ! $user_id || ! $sms || '' === $sms->resolve_mobile( $user_id ) || ! self::allows( $user_id ) ) {
				return;
			}

			$log_id = $sms->reserve(
				array(
					'dedupe_key' => 'wallet:' . (int) $transaction_id,
					'context'    => self::CONTEXT,
					'ref_id'     => (int) $transaction_id,
					'user_id'    => $user_id,
					'template'   => $templates[ $category ],
					'amount'     => isset( $transaction->original_amount ) ? (float) $transaction->original_amount : (float) $transaction->amount,
					'currency'   => isset( $transaction->original_currency ) ? (string) $transaction->original_currency : (string) $transaction->currency,
				)
			);
			if ( $log_id ) {
				$sms->schedule( self::SEND_HOOK, array( $log_id ) );
			}
		}

		/**
		 * Background job: deliver a reserved wallet SMS.
		 *
		 * @param int $log_id Log row id.
		 */
		public function send_reserved( $log_id ) {
			$sms = WCCC_Plugin::instance()->module( 'sms' );
			if ( ! $sms ) {
				return;
			}
			$sms->deliver(
				$log_id,
				function ( $user, $row ) {
					return $this->message( $user, $row );
				}
			);
		}

		/**
		 * The final text for one wallet SMS.
		 *
		 * @param \WP_User $user Recipient.
		 * @param object   $row  Reserved log row (template, amount, currency).
		 * @return string
		 */
		public function message( $user, $row ) {
			$template = (string) WCCC_Settings::get( 'sms', (string) $row->template );
			if ( '' === $template ) {
				return '';
			}

			$plugin    = WCCC_Plugin::instance();
			$wallet    = $plugin->module( 'wallet' );
			$referrals = $plugin->module( 'referrals' );

			return WCCC_Format::render_template(
				$template,
				array(
					'name'          => WCCC_Format::greeting( $user ),
					'amount'        => WCCC_Format::price( $row->amount, $row->currency ),
					'balance'       => WCCC_Format::price( $wallet ? $wallet->get_balance( $user->ID ) : 0 ),
					'referral_link' => ( $referrals && $referrals->is_enabled() ) ? $referrals->get_referral_link( $user->ID ) : '',
					'site_name'     => get_bloginfo( 'name' ),
				)
			);
		}
	}
}
