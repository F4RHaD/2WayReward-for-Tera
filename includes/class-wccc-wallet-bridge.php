<?php
/**
 * The only place that talks to TeraWallet.
 *
 * TeraWallet (woo-wallet) owns the wallet: this bridge only calls its public
 * credit()/debit()/get_wallet_balance() methods and registers three transaction
 * categories so the store owner can recognise our entries in the wallet reports.
 * No wallet table is ever read or written directly.
 *
 * Verified in TeraWallet 1.7.5, includes/class-woo-wallet-wallet.php:
 *   credit( $user_id, $amount, $details, $args ) / debit( ... ) with $args an array
 *   (keys used here: currency, category, created_by); filter `woo_wallet_transaction_types`.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Wallet_Bridge' ) ) {

	/**
	 * TeraWallet bridge.
	 */
	final class WCCC_Wallet_Bridge {

		const CAT_REFERRER = 'customer_club_referrer';
		const CAT_INVITEE  = 'customer_club_invitee';
		const CAT_REVERSAL = 'customer_club_reversal';

		/**
		 * Wire hooks.
		 */
		public function __construct() {
			add_filter( 'woo_wallet_transaction_types', array( $this, 'register_categories' ) );
		}

		/**
		 * Register the plugin's transaction categories in TeraWallet's category list.
		 *
		 * @param array $types Registered categories.
		 * @return array
		 */
		public function register_categories( $types ) {
			if ( ! is_array( $types ) ) {
				return $types;
			}
			$types[ self::CAT_REFERRER ] = array(
				'label'            => __( 'Referral reward (referrer)', 'wc-customer-club' ),
				'description'      => __( 'Paid by Customer Club when an invited friend completes a first order.', 'wc-customer-club' ),
				'default_template' => '',
			);
			$types[ self::CAT_INVITEE ] = array(
				'label'            => __( 'Referral gift (invited friend)', 'wc-customer-club' ),
				'description'      => __( 'Welcome gift paid by Customer Club with the invited friend\'s first order.', 'wc-customer-club' ),
				'default_template' => '',
			);
			$types[ self::CAT_REVERSAL ] = array(
				'label'            => __( 'Customer Club reversal', 'wc-customer-club' ),
				'description'      => __( 'Referral reward taken back after a refund or an admin cancellation.', 'wc-customer-club' ),
				'default_template' => '',
			);
			return $types;
		}

		/**
		 * Is the wallet available?
		 *
		 * @return bool
		 */
		public function is_ready() {
			return WCCC_Deps::wallet();
		}

		/**
		 * Add credit to a user's wallet through TeraWallet.
		 *
		 * @param int    $user_id  User.
		 * @param float  $amount   Amount in the shop currency (toman).
		 * @param string $details  Plain-text note shown in the customer's wallet history.
		 * @param string $category One of the CAT_* constants.
		 * @param string $marker   Optional unique marker (stored by TeraWallet as the transaction's
		 *                         "_type" meta) so a later attempt can see whether this credit
		 *                         already happened. See find_credit_marker().
		 * @return int|false Transaction id, or false when TeraWallet refused the credit.
		 */
		public function credit( $user_id, $amount, $details, $category, $marker = '' ) {
			$wallet = WCCC_Deps::wallet_api();
			if ( ! $wallet || $amount <= 0 ) {
				return false;
			}
			$args = array(
				'currency'   => get_woocommerce_currency(),
				'category'   => $category,
				'created_by' => get_current_user_id(),
			);
			// TeraWallet only stores the marker when a category is given as well, which is the case here.
			if ( '' !== $marker ) {
				$args['for'] = sanitize_key( $marker );
			}
			$result = $wallet->credit( absint( $user_id ), (float) $amount, sanitize_text_field( $details ), $args );
			return ( $result && ! is_wp_error( $result ) ) ? (int) $result : false;
		}

		/**
		 * Was a credit with this marker already written to the wallet?
		 *
		 * This is the last line of defence against paying twice: if a request died right
		 * after TeraWallet stored the credit but before this plugin could note it, the next
		 * attempt finds the transaction here and does not credit again. Read through
		 * TeraWallet's own query helper (no direct table access), bypassing its result cache.
		 *
		 * Verified in TeraWallet 1.7.5: recode_transaction() saves $args['for'] as the
		 * transaction meta "_type"; get_wallet_transactions() accepts where_meta.
		 *
		 * @param int    $user_id User.
		 * @param string $marker  Marker given to credit().
		 * @return object|null The transaction row, or null when there is none.
		 */
		public function find_credit_marker( $user_id, $marker ) {
			if ( ! $this->is_ready() || '' === $marker || ! function_exists( 'get_wallet_transactions' ) ) {
				return null;
			}
			$rows = get_wallet_transactions(
				array(
					'user_id'    => absint( $user_id ),
					'where_meta' => array(
						array(
							'key'      => '_type',
							'value'    => $marker,
							'operator' => '=',
						),
					),
					'limit'   => 1,
					'nocache' => true,
				)
			);
			return ( is_array( $rows ) && $rows && isset( $rows[0] ) ) ? $rows[0] : null;
		}

		/**
		 * Take credit back through TeraWallet (refuses when the balance is too low).
		 *
		 * @param int    $user_id User.
		 * @param float  $amount  Amount in the shop currency (toman).
		 * @param string $details Plain-text note.
		 * @return int|false Transaction id, or false.
		 */
		public function debit( $user_id, $amount, $details ) {
			$wallet = WCCC_Deps::wallet_api();
			if ( ! $wallet || $amount <= 0 ) {
				return false;
			}
			$result = $wallet->debit(
				absint( $user_id ),
				(float) $amount,
				sanitize_text_field( $details ),
				array(
					'currency'   => get_woocommerce_currency(),
					'category'   => self::CAT_REVERSAL,
					'created_by' => get_current_user_id(),
				)
			);
			return ( $result && ! is_wp_error( $result ) ) ? (int) $result : false;
		}

		/**
		 * Raw wallet balance (numeric).
		 *
		 * @param int $user_id User.
		 * @return float
		 */
		public function get_balance( $user_id ) {
			$wallet = WCCC_Deps::wallet_api();
			if ( ! $wallet ) {
				return 0.0;
			}
			return (float) $wallet->get_wallet_balance( absint( $user_id ), 'edit' );
		}

		/**
		 * Is this wallet account locked by TeraWallet?
		 *
		 * @param int $user_id User.
		 * @return bool
		 */
		public function is_locked( $user_id ) {
			return function_exists( 'is_wallet_account_locked' ) && is_wallet_account_locked( absint( $user_id ) );
		}
	}
}
