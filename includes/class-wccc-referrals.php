<?php
/**
 * Friend referrals: referral codes, links, the cookie, recording a referral and
 * the anti-fraud rules. Reward payment itself lives in WCCC_Rewards.
 *
 * Privacy rule from the specification: the cookie only ever holds the random
 * referral code, never a user id.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Referrals' ) ) {

	/**
	 * Referral module.
	 */
	final class WCCC_Referrals {

		const CODE_META         = '_wccc_referral_code';
		const REFERRER_META     = '_wccc_referrer';
		const COOKIE            = 'wccc_ref';
		const ALPHABET          = 'ABCDEFGHJKLMNPQRSTUVWXYZ234567';
		const CODE_LENGTH       = 8;
		const STATUS_PENDING    = 'pending';
		const STATUS_PAID       = 'paid';
		const STATUS_EXPIRED    = 'expired';
		const STATUS_CANCELLED  = 'cancelled';
		const STATUS_REVERSED   = 'reversed';
		const MANUAL_LIMIT_META = '_wccc_manual_limiter';

		/**
		 * Wire hooks.
		 */
		public function __construct() {
			add_action( 'init', array( $this, 'capture_cookie' ), 5 );
			add_action( 'user_register', array( $this, 'record_from_cookie' ), 20 );
			add_action( 'wp_login', array( $this, 'forget_cookie' ) );
			add_action( 'admin_post_wccc_set_referrer', array( $this, 'handle_manual_form' ) );
			add_action( 'admin_post_nopriv_wccc_set_referrer', array( $this, 'handle_manual_form_nopriv' ) );
		}

		/**
		 * Is the referral module switched on and is the wallet available?
		 *
		 * @return bool
		 */
		public function is_enabled() {
			return (bool) WCCC_Settings::get( 'referrals', 'enabled' ) && WCCC_Deps::wallet();
		}

		/**
		 * Why are referrals paused? (A clear message for the account page and the dashboard.)
		 *
		 * @return true|\WP_Error
		 */
		public function availability() {
			if ( ! WCCC_Settings::get( 'referrals', 'enabled' ) ) {
				return new WP_Error( 'wccc_referrals_off', __( 'Friend referrals are turned off at the moment.', 'wc-customer-club' ) );
			}
			if ( ! WCCC_Deps::wallet() ) {
				return new WP_Error( 'wccc_wallet_missing', __( 'The wallet plugin (TeraWallet) is not active, so friend referrals are paused.', 'wc-customer-club' ) );
			}
			return true;
		}

		/**
		 * Simple numbers for one referrer: introduced friends, pending purchases, rewards received.
		 *
		 * @param int $user_id User.
		 * @return array {total, pending, earned}
		 */
		public static function stats_for( $user_id ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$row = $wpdb->get_row(
				$wpdb->prepare(
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the installer.
					'SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN status = %s THEN 1 ELSE 0 END), 0) AS pending, COALESCE(SUM(CASE WHEN referrer_paid = 1 THEN referrer_amount ELSE 0 END), 0) AS earned FROM ' . WCCC_Install::referrals_table() . ' WHERE referrer_id = %d',
					// phpcs:enable
					self::STATUS_PENDING,
					absint( $user_id )
				),
				ARRAY_A
			);
			return array(
				'total'   => $row ? (int) $row['total'] : 0,
				'pending' => $row ? (int) $row['pending'] : 0,
				'earned'  => $row ? (float) $row['earned'] : 0,
			);
		}

		/**
		 * The newest referrals of one referrer.
		 *
		 * @param int $user_id User.
		 * @param int $limit   Rows.
		 * @return object[]
		 */
		public static function list_for( $user_id, $limit = 10 ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			return (array) $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the installer.
					'SELECT * FROM ' . WCCC_Install::referrals_table() . ' WHERE referrer_id = %d ORDER BY id DESC LIMIT %d',
					// phpcs:enable
					absint( $user_id ),
					absint( $limit )
				)
			);
		}

		/**
		 * Status labels (Persian through the translation catalogue).
		 *
		 * @return array<string, string>
		 */
		public static function statuses() {
			return array(
				self::STATUS_PENDING   => __( 'Awaiting purchase', 'wc-customer-club' ),
				self::STATUS_PAID      => __( 'Reward paid', 'wc-customer-club' ),
				self::STATUS_EXPIRED   => __( 'Expired', 'wc-customer-club' ),
				self::STATUS_CANCELLED => __( 'Cancelled', 'wc-customer-club' ),
				self::STATUS_REVERSED  => __( 'Reward taken back', 'wc-customer-club' ),
			);
		}

		/**
		 * Account page URL of the "Introduce friends" section.
		 *
		 * @return string
		 */
		public function account_url() {
			$url = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( WCCC_Plugin::ACCOUNT_ENDPOINT ) : '';
			if ( ! $url ) {
				$url = get_permalink( (int) wc_get_page_id( 'myaccount' ) );
			}
			return $url ? $url : home_url( '/' );
		}

		/* ---------------------------------------------------------------------
		 * Referral codes
		 * ------------------------------------------------------------------- */

		/**
		 * Validate a code: 8 characters, no look-alike letters (0/O, 1/I).
		 *
		 * @param mixed $raw Raw value.
		 * @return string The code, or an empty string when invalid.
		 */
		public static function sanitize_code( $raw ) {
			$code = strtoupper( trim( WCCC_Format::latin_digits( (string) $raw ) ) );
			return ( 1 === preg_match( '/^[A-HJ-NP-Z2-9]{8}$/', $code ) ) ? $code : '';
		}

		/**
		 * Generate a random code with a cryptographically secure generator.
		 *
		 * @return string
		 */
		private static function generate_code() {
			$last = strlen( self::ALPHABET ) - 1;
			$code = '';
			try {
				for ( $i = 0; $i < self::CODE_LENGTH; $i++ ) {
					$code .= self::ALPHABET[ random_int( 0, $last ) ];
				}
			} catch ( \Exception $e ) {
				return '';
			}
			return $code;
		}

		/**
		 * Owner of a referral code.
		 *
		 * @param string $code Code.
		 * @return int User id, 0 when unknown.
		 */
		public static function get_user_id_by_code( $code ) {
			$code = self::sanitize_code( $code );
			if ( '' === $code ) {
				return 0;
			}
			$ids = get_users(
				array(
					'meta_key'   => self::CODE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $code, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'number'     => 1,
					'fields'     => 'ID',
				)
			);
			return ( $ids && is_array( $ids ) ) ? (int) $ids[0] : 0;
		}

		/**
		 * Referral code of a user; created on first use and then permanent.
		 *
		 * @param int  $user_id User.
		 * @param bool $create  Create when missing.
		 * @return string Empty string when it cannot be issued.
		 */
		public static function get_code( $user_id, $create = true ) {
			$user_id = absint( $user_id );
			if ( ! $user_id || ! get_userdata( $user_id ) ) {
				return '';
			}
			$stored = get_user_meta( $user_id, self::CODE_META, true );
			$code   = is_string( $stored ) ? self::sanitize_code( $stored ) : '';
			if ( '' !== $code || ! $create ) {
				return $code;
			}
			for ( $try = 0; $try < 8; $try++ ) {
				$candidate = self::generate_code();
				if ( '' === $candidate || self::get_user_id_by_code( $candidate ) ) {
					continue;
				}
				// The unique flag makes the creation race-safe.
				if ( false === add_user_meta( $user_id, self::CODE_META, $candidate, true ) ) {
					$stored = get_user_meta( $user_id, self::CODE_META, true );
					return is_string( $stored ) ? self::sanitize_code( $stored ) : '';
				}
				return $candidate;
			}
			return '';
		}

		/**
		 * Statuses that count as "this customer has really bought something":
		 * everything except the three that never took a payment. Used to close
		 * the referrer form after the first real order.
		 *
		 * @return string[]
		 */
		public static function counted_order_statuses() {
			return array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-pending', 'wc-failed', 'wc-cancelled' ) ) );
		}

		/**
		 * Does this customer have at least one real order (anything except
		 * pending, failed and cancelled)? The same definition as manual_eligibility().
		 * Not the rule for the invitation link: see has_completed_order().
		 *
		 * @param int $user_id User.
		 * @return bool
		 */
		public static function has_qualifying_purchase( $user_id ) {
			$user_id = absint( $user_id );
			if ( ! $user_id || ! function_exists( 'wc_get_orders' ) ) {
				return false;
			}
			$orders = wc_get_orders(
				array(
					'customer_id' => $user_id,
					'limit'       => 1,
					'return'      => 'ids',
					'status'      => self::counted_order_statuses(),
					'type'        => 'shop_order',
				)
			);
			return ! empty( $orders );
		}

		/**
		 * The order status that counts as a completed purchase in the club: the
		 * status that pays the reward (shop setting, "completed" by default),
		 * without the "wc-" prefix. The invitation link and the referral-code
		 * SMS are issued when an order reaches this status; "on hold" and
		 * "processing" orders are still on their way and do not count.
		 *
		 * @return string
		 */
		public static function reward_status() {
			$status = (string) WCCC_Settings::get( 'referrals', 'reward_order_status' );
			$status = 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
			$known  = function_exists( 'wc_get_order_statuses' ) ? array_keys( wc_get_order_statuses() ) : array();
			return ( '' !== $status && in_array( 'wc-' . $status, $known, true ) ) ? $status : 'completed';
		}

		/**
		 * Statuses of an order that has reached the status that pays the reward:
		 * the reward status itself, and — when the shop pays before the order is
		 * completed (for example at "processing") — the final "completed" status,
		 * because a completed order is already past that point. Statuses before
		 * the reward status (pending, on-hold, …) are never in the list.
		 *
		 * @return string[] With the "wc-" prefix, as WooCommerce expects them.
		 */
		public static function rewarded_order_statuses() {
			$status = self::reward_status();
			$list   = array( 'wc-' . $status );
			if ( 'completed' !== $status ) {
				$list[] = 'wc-completed';
			}
			return $list;
		}

		/**
		 * Does this customer have an order that has reached the status that
		 * counts as a completed purchase (see reward_status())? This is the rule
		 * behind the invitation link and the referral code: an order that is
		 * merely on hold or being processed does not count.
		 *
		 * @param int $user_id User.
		 * @return bool
		 */
		public static function has_completed_order( $user_id ) {
			$user_id = absint( $user_id );
			if ( ! $user_id || ! function_exists( 'wc_get_orders' ) ) {
				return false;
			}
			$orders = wc_get_orders(
				array(
					'customer_id' => $user_id,
					'limit'       => 1,
					'return'      => 'ids',
					'status'      => self::rewarded_order_statuses(),
					'type'        => 'shop_order',
				)
			);
			return ! empty( $orders );
		}

		/**
		 * Referral link of a user, or an empty string when it must not be issued yet.
		 *
		 * While the "issue after first purchase" setting is on, the link exists
		 * only once the customer has an order in the status that counts as a
		 * completed purchase (default: completed), so an order that is merely on
		 * hold or being processed never hands out the code.
		 *
		 * @param int  $user_id User.
		 * @param bool $ignore_gate Skip the first-purchase gate (admin tools, SMS text).
		 * @return string
		 */
		public function get_referral_link( $user_id, $ignore_gate = false ) {
			if ( ! $ignore_gate && WCCC_Settings::get( 'referrals', 'link_after_purchase' ) && ! self::has_completed_order( $user_id ) ) {
				return '';
			}
			$code = self::get_code( $user_id );
			return '' !== $code ? add_query_arg( 'ref', $code, home_url( '/' ) ) : '';
		}

		/**
		 * Pull a code out of user input that may be a bare code or a full link.
		 *
		 * @param string $raw Input.
		 * @return string
		 */
		public static function extract_code( $raw ) {
			$raw = trim( (string) $raw );
			if ( preg_match( '/(?:^|[?&;])ref=([A-Za-z0-9%]+)/', $raw, $matches ) ) {
				$raw = rawurldecode( $matches[1] );
			}
			return self::sanitize_code( $raw );
		}

		/* ---------------------------------------------------------------------
		 * Cookie
		 * ------------------------------------------------------------------- */

		/**
		 * Cookie path.
		 *
		 * @return string
		 */
		private static function cookie_path() {
			return defined( 'COOKIEPATH' ) ? COOKIEPATH : '/';
		}

		/**
		 * Store the referrer code for a visitor (HttpOnly, SameSite=Lax, Secure on https).
		 *
		 * @param string $code Validated code.
		 */
		private function set_cookie( $code ) {
			$days = (int) WCCC_Settings::get( 'referrals', 'cookie_days' );
			if ( headers_sent() ) {
				// Another plugin already sent output, so no cookie header can be added:
				// keep the code for the rest of this request only.
				$_COOKIE[ self::COOKIE ] = $code;
				return;
			}
			setcookie(
				self::COOKIE,
				$code,
				array(
					'expires'  => time() + max( 1, $days ) * DAY_IN_SECONDS,
					'path'     => self::cookie_path(),
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
			$_COOKIE[ self::COOKIE ] = $code;
		}

		/**
		 * Remove the cookie (after a referral is recorded, or at login).
		 */
		public function forget_cookie() {
			if ( ! isset( $_COOKIE[ self::COOKIE ] ) ) {
				return;
			}
			if ( headers_sent() ) {
				// Too late for a cookie header (output was already sent); dropping it here is enough.
				unset( $_COOKIE[ self::COOKIE ] );
				return;
			}
			setcookie(
				self::COOKIE,
				'',
				array(
					'expires'  => time() - YEAR_IN_SECONDS,
					'path'     => self::cookie_path(),
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
			unset( $_COOKIE[ self::COOKIE ] );
		}

		/**
		 * Visitor opened a referral link: validate the code, then look it up.
		 */
		public function capture_cookie() {
			if ( is_user_logged_in() || is_admin() || ! $this->is_enabled() ) {
				return;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public query parameter, validated below.
			if ( ! isset( $_GET['ref'] ) || ! is_string( $_GET['ref'] ) || '' === trim( $_GET['ref'] ) ) {
				return;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$code = self::sanitize_code( wp_unslash( $_GET['ref'] ) );
			if ( '' === $code ) {
				return;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_COOKIE[ self::COOKIE ] ) && $code === self::sanitize_code( $_COOKIE[ self::COOKIE ] ) ) {
				return;
			}
			$referrer_id = self::get_user_id_by_code( $code );
			if ( ! $referrer_id ) {
				return;
			}
			$this->set_cookie( $code );
		}

		/* ---------------------------------------------------------------------
		 * Recording
		 * ------------------------------------------------------------------- */

		/**
		 * A new account was just created: read the cookie and store the referrer.
		 *
		 * @param int $user_id New user.
		 */
		public function record_from_cookie( $user_id ) {
			if ( ! isset( $_COOKIE[ self::COOKIE ] ) ) {
				return;
			}
			$code = self::sanitize_code( wp_unslash( $_COOKIE[ self::COOKIE ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated by sanitize_code().
			$this->forget_cookie();

			if ( '' === $code || ! $this->is_enabled() ) {
				return;
			}
			$referrer_id = self::get_user_id_by_code( $code );
			if ( ! $referrer_id ) {
				return;
			}
			$result = self::create( $referrer_id, $user_id, 'link' );
			if ( is_wp_error( $result ) ) {
				self::log( sprintf( 'Referral not recorded for user #%d: %s', $user_id, $result->get_error_message() ) );
			}
		}

		/**
		 * Locked referrer of a user (0 when none).
		 *
		 * @param int $invitee_id User.
		 * @return int
		 */
		public static function get_referrer_id( $invitee_id ) {
			return absint( get_user_meta( absint( $invitee_id ), self::REFERRER_META, true ) );
		}

		/**
		 * The open referral row of a user: pending or paid, never one that the
		 * store closed (cancelled) or time ran out on (expired). The admin
		 * correction tool and the expiry job close old rows, so a closed row
		 * must not count as "a referrer is already recorded" — but the newest
		 * open row is what the reward engine must pay.
		 *
		 * @param int $invitee_id User.
		 * @return object|null
		 */
		public static function get_referral_by_invitee( $invitee_id ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$row = $wpdb->get_row(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the installer.
					'SELECT * FROM ' . WCCC_Install::referrals_table() . ' WHERE invitee_id = %d AND status IN (%s, %s) ORDER BY id DESC LIMIT 1',
					absint( $invitee_id ),
					self::STATUS_PENDING,
					self::STATUS_PAID
				)
			);
			return $row ? $row : null;
		}

		/**
		 * All mobile numbers on file for a user (billing phone, Pinova mobile).
		 *
		 * @param int $user_id User.
		 * @return string[]
		 */
		public static function phones( $user_id ) {
			$out    = array();
			$number = WCCC_Format::normalize_mobile( get_user_meta( $user_id, 'billing_phone', true ) );
			if ( '' !== $number ) {
				$out[] = $number;
			}
			if ( WCCC_Deps::pinova() ) {
				$number = WCCC_Format::normalize_mobile( get_user_meta( $user_id, 'pinova_mobile', true ) );
				if ( '' !== $number ) {
					$out[] = $number;
				}
			}
			return array_values( array_unique( $out ) );
		}

		/**
		 * Do the two accounts share any mobile number?
		 *
		 * @param int $referrer_id Referrer.
		 * @param int $invitee_id  Invited user.
		 * @return bool
		 */
		public static function share_phone( $referrer_id, $invitee_id ) {
			return (bool) array_intersect( self::phones( $referrer_id ), self::phones( $invitee_id ) );
		}

		/**
		 * Local (site timezone) start of today, in MySQL format.
		 *
		 * @return string
		 */
		private static function day_start() {
			return gmdate( 'Y-m-d 00:00:00', (int) current_time( 'timestamp' ) );
		}

		/**
		 * Create a referral after every anti-fraud rule has passed.
		 *
		 * @param int    $referrer_id Referrer.
		 * @param int    $invitee_id  Invited user.
		 * @param string $source      link|manual|admin.
		 * @return int|WP_Error Row id, or a WP_Error with a Persian message.
		 */
		public static function create( $referrer_id, $invitee_id, $source ) {
			global $wpdb;

			$referrer_id = absint( $referrer_id );
			$invitee_id  = absint( $invitee_id );
			if ( ! $referrer_id || ! $invitee_id || ! get_userdata( $referrer_id ) || ! get_userdata( $invitee_id ) ) {
				return new WP_Error( 'wccc_user_missing', __( 'The user account could not be found.', 'wc-customer-club' ) );
			}
			if ( $referrer_id === $invitee_id ) {
				return new WP_Error( 'wccc_self_referral', __( 'You cannot introduce yourself.', 'wc-customer-club' ) );
			}
			if ( self::get_referrer_id( $invitee_id ) || self::get_referral_by_invitee( $invitee_id ) ) {
				return new WP_Error( 'wccc_has_referrer', __( 'A referrer is already recorded for this account and cannot be changed.', 'wc-customer-club' ) );
			}
			// After the invited friend's first real order a referrer can no longer be
			// recorded at all: there would be nothing to pay the reward for. Only the
			// admin tools (source "admin") may still record a correction.
			if ( 'admin' !== $source && self::has_qualifying_purchase( $invitee_id ) ) {
				return new WP_Error( 'wccc_after_purchase', __( 'A referrer can only be recorded before the first order. Later the store can correct it from the admin panel.', 'wc-customer-club' ) );
			}

			$settings = WCCC_Settings::all( 'referrals' );

			$daily_cap = (int) $settings['daily_cap'];
			if ( $daily_cap > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
				$count = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM ' . WCCC_Install::referrals_table() . ' WHERE referrer_id = %d AND status <> %s AND created_at >= %s',
						$referrer_id,
						self::STATUS_CANCELLED,
						self::day_start()
					)
				);
				if ( $count >= $daily_cap ) {
					return new WP_Error( 'wccc_daily_cap', __( 'This referrer has reached the daily referral limit. Please try again tomorrow.', 'wc-customer-club' ) );
				}
			}

			if ( ! empty( $settings['block_same_phone'] ) && self::share_phone( $referrer_id, $invitee_id ) ) {
				return new WP_Error( 'wccc_same_phone', __( 'The referrer and the invited friend cannot share a mobile number.', 'wc-customer-club' ) );
			}

			$expires = gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) + (int) $settings['expire_days'] * DAY_IN_SECONDS );

			// The referral table has a unique key on invitee_id ("one row per invited
			// friend"). When an earlier row was closed without any reward — expired,
			// or cancelled by the store — the same row is reopened in place instead
			// of inserting a second one. The friend never collected anything, so a
			// fresh referral with the new referrer is fair.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$closed = $wpdb->get_row(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the installer.
					'SELECT * FROM ' . WCCC_Install::referrals_table() . ' WHERE invitee_id = %d AND status IN (%s, %s) ORDER BY id DESC LIMIT 1',
					$invitee_id,
					self::STATUS_EXPIRED,
					self::STATUS_CANCELLED
				)
			);
			if ( $closed ) {
				if ( (int) $closed->referrer_id === $referrer_id ) {
					// Same friend, same referrer, a fresh validity window.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
					$updated = $wpdb->update(
						WCCC_Install::referrals_table(),
						array(
							'status'     => self::STATUS_PENDING,
							'source'     => in_array( $source, array( 'manual', 'admin' ), true ) ? $source : 'link',
							'expires_at' => $expires,
							'notes'      => '',
						),
						array( 'id' => (int) $closed->id ),
						array( '%s', '%s', '%s', '%s' ),
						array( '%d' )
					);
					if ( false === $updated ) {
						return new WP_Error( 'wccc_not_saved', __( 'The referral could not be saved. Please try again later.', 'wc-customer-club' ) );
					}
					update_user_meta( $invitee_id, self::REFERRER_META, $referrer_id );
					return (int) $closed->id;
				}
				return new WP_Error( 'wccc_has_referrer', __( 'A referrer is already recorded for this account and cannot be changed.', 'wc-customer-club' ) );
			}

			// The unique meta row is the lock: a referrer is recorded once, forever.
			if ( false === add_user_meta( $invitee_id, self::REFERRER_META, $referrer_id, true ) ) {
				return new WP_Error( 'wccc_has_referrer', __( 'A referrer is already recorded for this account and cannot be changed.', 'wc-customer-club' ) );
			}

			$inserted = $wpdb->insert(
				WCCC_Install::referrals_table(),
				array(
					'referrer_id' => $referrer_id,
					'invitee_id'  => $invitee_id,
					'status'      => self::STATUS_PENDING,
					'source'      => in_array( $source, array( 'manual', 'admin' ), true ) ? $source : 'link',
					'created_at'  => current_time( 'mysql' ),
					'expires_at'  => $expires,
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s' )
			);
			if ( false === $inserted ) {
				delete_user_meta( $invitee_id, self::REFERRER_META );
				return new WP_Error( 'wccc_not_saved', __( 'The referral could not be saved. Please try again later.', 'wc-customer-club' ) );
			}

			return (int) $wpdb->insert_id;
		}

		/**
		 * May this user type a referrer by hand?
		 *
		 * @param int $user_id User.
		 * @return true|WP_Error
		 */
		public function manual_eligibility( $user_id ) {
			$user_id = absint( $user_id );
			if ( ! $user_id ) {
				return new WP_Error( 'wccc_login', __( 'Please log in first.', 'wc-customer-club' ) );
			}
			if ( self::get_referrer_id( $user_id ) || self::get_referral_by_invitee( $user_id ) ) {
				return new WP_Error( 'wccc_has_referrer', __( 'A referrer is already recorded for your account and cannot be changed.', 'wc-customer-club' ) );
			}
			// A real order already placed (anything except pending, failed and cancelled)
			// closes the form: nobody may add a referrer after buying and collect a reward for it.
			if ( self::has_qualifying_purchase( $user_id ) ) {
				return new WP_Error( 'wccc_has_orders', __( 'A referrer can only be entered before your first order.', 'wc-customer-club' ) );
			}
			return true;
		}

		/**
		 * Simple per-user rate limiter stored in user meta.
		 *
		 * @param int    $user_id User.
		 * @param string $key     Meta key.
		 * @param int    $limit   Allowed attempts inside the window.
		 * @param int    $window  Window in seconds.
		 * @return bool True while inside the limit.
		 */
		public static function allow_attempt( $user_id, $key, $limit, $window ) {
			$now  = time();
			$data = get_user_meta( $user_id, $key, true );
			if ( ! is_array( $data ) || empty( $data['start'] ) || ( $now - (int) $data['start'] ) > $window ) {
				$data = array(
					'start' => $now,
					'count' => 0,
				);
			}
			++$data['count'];
			update_user_meta( $user_id, $key, $data );
			return (int) $data['count'] <= $limit;
		}

		/**
		 * Visitor who is not logged in submitted the form.
		 */
		public function handle_manual_form_nopriv() {
			wp_safe_redirect( $this->account_url() );
			exit;
		}

		/**
		 * Handle the "enter a referrer" form of the account page.
		 */
		public function handle_manual_form() {
			if ( ! is_user_logged_in() ) {
				wp_safe_redirect( $this->account_url() );
				exit;
			}
			$user_id = get_current_user_id();

			$nonce = isset( $_POST['wccc_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['wccc_nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'wccc_set_referrer' ) ) {
				wc_add_notice( __( 'Your session has expired. Please refresh the page and try again.', 'wc-customer-club' ), 'error' );
				wp_safe_redirect( $this->account_url() );
				exit;
			}

			$fail = function ( $message ) {
				wc_add_notice( $message, 'error' );
				wp_safe_redirect( $this->account_url() );
				exit;
			};

			if ( ! $this->is_enabled() ) {
				$fail( __( 'Friend referrals are turned off at the moment.', 'wc-customer-club' ) );
			}
			if ( ! self::allow_attempt( $user_id, self::MANUAL_LIMIT_META, 5, 10 * MINUTE_IN_SECONDS ) ) {
				$fail( __( 'You have tried too many times. Please wait a few minutes and try again.', 'wc-customer-club' ) );
			}

			$eligibility = $this->manual_eligibility( $user_id );
			if ( is_wp_error( $eligibility ) ) {
				$fail( $eligibility->get_error_message() );
			}

			// phpcs:ignore WordPress.Security.NonceVerification -- verified above.
			$raw  = isset( $_POST['wccc_referrer'] ) ? wp_unslash( $_POST['wccc_referrer'] ) : '';
			$code = self::extract_code( is_string( $raw ) ? $raw : '' );
			if ( '' === $code ) {
				$fail( __( 'The referrer code is not valid. Copy the code or the link exactly as you received it.', 'wc-customer-club' ) );
			}
			$referrer_id = self::get_user_id_by_code( $code );
			if ( ! $referrer_id ) {
				$fail( __( 'No referrer was found with this code. Please check it and try again.', 'wc-customer-club' ) );
			}

			$result = self::create( $referrer_id, $user_id, 'manual' );
			if ( is_wp_error( $result ) ) {
				$fail( $result->get_error_message() );
			}

			wc_add_notice( __( 'Your referrer was recorded. After your first qualifying order, the gift will be added to your wallet.', 'wc-customer-club' ), 'success' );
			wp_safe_redirect( $this->account_url() );
			exit;
		}

		/**
		 * Write to the WooCommerce log (the only place errors are reported).
		 *
		 * @param string $message Message.
		 */
		public static function log( $message ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( $message, array( 'source' => 'wc-customer-club' ) );
			} else {
				error_log( '[wc-customer-club] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}
}
