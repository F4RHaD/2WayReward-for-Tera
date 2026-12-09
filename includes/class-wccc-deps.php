<?php
/**
 * Dependency probes and small formatting helpers.
 *
 * Every probe checks the exact function/class that was found in the source of
 * the dependent plugin (see the research report). Nothing is guessed: when a
 * dependency is missing the related module simply stays off.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Deps' ) ) {

	/**
	 * Dependency probes.
	 */
	final class WCCC_Deps {

		/**
		 * Is WooCommerce running?
		 *
		 * @return bool
		 */
		public static function woocommerce() {
			return class_exists( 'WooCommerce' );
		}

		/**
		 * TeraWallet wallet object (the one with credit()/debit()).
		 *
		 * @return Woo_Wallet_Wallet|false
		 */
		public static function wallet_api() {
			static $cache = null;
			if ( null !== $cache ) {
				return $cache;
			}
			$cache = false;
			if ( function_exists( 'woo_wallet' ) ) {
				$main = woo_wallet();
				if ( is_object( $main ) && isset( $main->wallet ) && is_object( $main->wallet )
					&& method_exists( $main->wallet, 'credit' )
					&& method_exists( $main->wallet, 'debit' )
					&& method_exists( $main->wallet, 'get_wallet_balance' ) ) {
					$cache = $main->wallet;
				}
			}
			return $cache;
		}

		/**
		 * Is TeraWallet usable?
		 *
		 * @return bool
		 */
		public static function wallet() {
			return (bool) self::wallet_api();
		}

		/**
		 * Helper object of the "Persian WooCommerce SMS" plugin.
		 *
		 * @return PW\PWSMS\Helper|false
		 */
		public static function sms_api() {
			static $cache = null;
			if ( null !== $cache ) {
				return $cache;
			}
			$cache = false;
			if ( function_exists( 'PWSMS' ) ) {
				$helper = PWSMS();
				if ( is_object( $helper ) && method_exists( $helper, 'send_sms' ) ) {
					$cache = $helper;
				}
			}
			return $cache;
		}

		/**
		 * Is the SMS plugin usable?
		 *
		 * @return bool
		 */
		public static function sms() {
			return (bool) self::sms_api();
		}

		/**
		 * Is the Jalali library shipped by "Persian WooCommerce" available?
		 *
		 * @return bool
		 */
		public static function jalali() {
			return class_exists( 'Morilog\Jalali\CalendarUtils' )
				&& method_exists( 'Morilog\Jalali\CalendarUtils', 'toJalali' )
				&& method_exists( 'Morilog\Jalali\CalendarUtils', 'toGregorian' )
				&& method_exists( 'Morilog\Jalali\CalendarUtils', 'isValidateJalaliDate' );
		}

		/**
		 * Is "Persian WooCommerce" active?
		 *
		 * @return bool
		 */
		public static function persian_woocommerce() {
			return function_exists( 'PW' );
		}

		/**
		 * Is Pinova active (optional)?
		 *
		 * @return bool
		 */
		public static function pinova() {
			return class_exists( 'Pinova\Pinova' );
		}

		/**
		 * Is Action Scheduler (bundled with WooCommerce) available?
		 *
		 * @return bool
		 */
		public static function action_scheduler() {
			return function_exists( 'as_next_scheduled_action' )
				&& function_exists( 'as_schedule_recurring_action' )
				&& function_exists( 'as_schedule_single_action' )
				&& function_exists( 'as_enqueue_async_action' )
				&& function_exists( 'as_unschedule_action' )
				&& function_exists( 'as_unschedule_all_actions' );
		}
	}
}

if ( ! class_exists( 'WCCC_Format' ) ) {

	/**
	 * Formatting helpers: digits, mobile numbers, money.
	 */
	final class WCCC_Format {

		/**
		 * Convert Persian and Arabic-Indic digits to ASCII digits.
		 *
		 * @param mixed $value Input.
		 * @return string
		 */
		public static function latin_digits( $value ) {
			$from = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' );
			$to   = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' );
			return str_replace( $from, $to, (string) $value );
		}

		/**
		 * Normalise a mobile number to 09xxxxxxxxx. Empty string when invalid.
		 *
		 * @param mixed $mobile Raw number.
		 * @return string
		 */
		public static function normalize_mobile( $mobile ) {
			$number = preg_replace( '/[^0-9]/', '', self::latin_digits( $mobile ) );
			if ( '98' === substr( $number, 0, 2 ) && 12 === strlen( $number ) ) {
				$number = '0' . substr( $number, 2 );
			}
			return ( 11 === strlen( $number ) && '09' === substr( $number, 0, 2 ) ) ? $number : '';
		}

		/**
		 * Show digits as Persian digits. For display only: never for stored values,
		 * form values or anything a computer has to read.
		 *
		 * @param mixed $text Text with Latin digits.
		 * @return string
		 */
		public static function persian_digits( $text ) {
			return str_replace( array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' ), array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ), (string) $text );
		}

		/**
		 * Parse an amount typed by an admin (Persian digits, thousand separators).
		 *
		 * @param mixed $raw Raw input.
		 * @return float|null Null when the input is not a number.
		 */
		public static function parse_amount( $raw ) {
			$text = str_replace( array( ',', '،', ' ', "\xC2\xA0" ), '', self::latin_digits( $raw ) );
			if ( '' === $text || ! preg_match( '/^\d+(\.\d{1,4})?$/', $text ) ) {
				return null;
			}
			return (float) $text;
		}

		/**
		 * Plain-text price using WooCommerce currency settings (no manual currency symbol).
		 *
		 * @param float  $amount   Amount in the shop currency.
		 * @param string $currency Optional ISO code.
		 * @return string
		 */
		public static function price( $amount, $currency = '' ) {
			$args   = array();
			$amount = (float) $amount;
			if ( '' !== $currency ) {
				$args['currency'] = $currency;
			}
			// Toman and Rial have no sub-unit: a whole amount is shown without a meaningless ".00".
			$code = '' !== $currency ? $currency : ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' );
			if ( in_array( $code, array( 'IRR', 'IRT', 'IRHT' ), true ) && abs( $amount - round( $amount ) ) < 0.005 ) {
				$args['decimals'] = 0;
			}
			$html  = wc_price( $amount, $args );
			$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
			return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		}

		/**
		 * Mask the middle digits of a mobile number for logs and reports.
		 *
		 * @param string $mobile Normalised mobile.
		 * @return string
		 */
		public static function mask_mobile( $mobile ) {
			$mobile = (string) $mobile;
			return ( 11 === strlen( $mobile ) ) ? substr( $mobile, 0, 4 ) . '***' . substr( $mobile, 7 ) : $mobile;
		}

		/**
		 * Words that only stand in for a name and must never be shown as one.
		 *
		 * «کاربر» is the first name Pinova gives every customer it registers
		 * (Pinova src/Services/UserService.php); the real name replaces it when the
		 * customer checks out. Without this rule every Pinova customer shows up as
		 * «کاربر» in the reports.
		 *
		 * @return string[] Lower-case.
		 */
		private static function placeholder_names() {
			return array( 'کاربر', 'user' );
		}

		/**
		 * Clean one name field. Empty when it is not a real name: blank, markup,
		 * an e-mail address, a phone number or a placeholder such as «کاربر».
		 *
		 * @param mixed          $value Raw field value.
		 * @param \WP_User|null  $user  Account the field belongs to (kept for clarity; order fields pass null).
		 * @return string
		 */
		private static function clean_name( $value, $user = null ) {
			$name = is_scalar( $value ) ? trim( (string) wp_strip_all_tags( (string) $value ) ) : '';
			$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
			if ( '' === $name ) {
				return '';
			}
			$folded = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
			if ( in_array( $folded, self::placeholder_names(), true ) ) {
				return '';
			}
			if ( is_email( $name ) || preg_match( '/^\+?[0-9\s\-()]{8,}$/', self::latin_digits( $name ) ) ) {
				return '';
			}
			return $name;
		}

		/**
		 * Billing name on the newest order of a customer that carries a real name.
		 *
		 * The order is the last resort of the name logic: a customer may have
		 * typed a name at checkout without the profile having been updated.
		 *
		 * @param int $user_id User.
		 * @return array First and last name, either may be empty.
		 */
		private static function order_name( $user_id ) {
			static $cache = array();

			$user_id = (int) $user_id;
			if ( array_key_exists( $user_id, $cache ) ) {
				return $cache[ $user_id ];
			}
			$found = array( 'first' => '', 'last' => '' );
			if ( $user_id && function_exists( 'wc_get_orders' ) ) {
				$orders = wc_get_orders(
					array(
						'customer_id' => $user_id,
						'limit'       => 3,
						'type'        => 'shop_order',
						'status'      => 'any',
						'orderby'     => 'date',
						'order'       => 'DESC',
					)
				);
				foreach ( (array) $orders as $order ) {
					if ( ! is_a( $order, 'WC_Order' ) ) {
						continue;
					}
					$first = self::clean_name( $order->get_billing_first_name() );
					$last  = self::clean_name( $order->get_billing_last_name() );
					if ( '' !== $first ) {
						$found = array(
							'first' => $first,
							'last'  => $last,
						);
						break;
					}
				}
			}
			// Only a hit is remembered: an order placed later in the same request
			// (a checkout that completes at once) must still be found.
			if ( '' !== $found['first'] ) {
				$cache[ $user_id ] = $found;
			}
			return $found;
		}

		/**
		 * Name to greet a customer with: the first name, or else the name shown on
		 * the account, or else the first name on their newest order. Never a
		 * mobile number, an e-mail address or the placeholder «کاربر».
		 *
		 * @param \WP_User $user User.
		 * @return string Empty when nothing usable is known.
		 */
		public static function display_name( $user ) {
			if ( ! is_object( $user ) || empty( $user->ID ) ) {
				return '';
			}
			$candidates = array( $user->first_name, get_user_meta( $user->ID, 'billing_first_name', true ), $user->display_name );
			foreach ( $candidates as $name ) {
				$name = self::clean_name( $name, $user );
				if ( '' !== $name ) {
					return $name;
				}
			}
			return self::order_name( $user->ID )['first'];
		}

		/**
		 * First and last name of a customer: the profile, the billing details
		 * saved with it, and finally the newest order — so the full name shows as
		 * soon as the customer has ordered once.
		 *
		 * @param \WP_User $user User.
		 * @return string "First Last", or an empty string when no name is known.
		 */
		public static function full_name( $user ) {
			if ( ! is_object( $user ) || empty( $user->ID ) ) {
				return '';
			}
			$first = self::clean_name( $user->first_name, $user );
			$last  = self::clean_name( $user->last_name, $user );
			if ( '' === $first ) {
				$first = self::clean_name( get_user_meta( $user->ID, 'billing_first_name', true ), $user );
			}
			if ( '' === $last ) {
				$last = self::clean_name( get_user_meta( $user->ID, 'billing_last_name', true ), $user );
			}
			if ( '' === $first ) {
				// The shown name may hold "first last" (Pinova writes it at checkout).
				$shown = self::clean_name( $user->display_name, $user );
				if ( '' !== $shown ) {
					$words = preg_split( '/\s+/u', $shown );
					$first = $words[0];
					if ( '' === $last && count( $words ) > 1 ) {
						$last = implode( ' ', array_slice( $words, 1 ) );
					}
				}
			}
			if ( '' === $first || '' === $last ) {
				$from_order = self::order_name( $user->ID );
				$first      = '' !== $first ? $first : $from_order['first'];
				$last       = '' !== $last ? $last : $from_order['last'];
			}
			return trim( $first . ' ' . $last );
		}

		/**
		 * What identifies a customer in the admin panel who has no name yet: the
		 * account name. With Pinova the account name is the mobile number, shown
		 * as 09xxxxxxxxx. Used for labelling only, never as a greeting.
		 *
		 * @param \WP_User $user User.
		 * @return string
		 */
		public static function account_label( $user ) {
			if ( ! is_object( $user ) || empty( $user->ID ) ) {
				return '';
			}
			$login  = trim( (string) $user->user_login );
			$mobile = self::normalize_mobile( $login );
			if ( '' !== $mobile ) {
				return $mobile;
			}
			return '' !== $login ? $login : trim( (string) $user->display_name );
		}

		/**
		 * First name only, for lists that other customers can see.
		 *
		 * Never falls back to the account name: other customers must not see a
		 * friend's mobile number.
		 *
		 * @param \WP_User $user User.
		 * @return string
		 */
		public static function masked_name( $user ) {
			$parts = preg_split( '/\s+/u', self::display_name( $user ) );
			$first = ( $parts && isset( $parts[0] ) ) ? $parts[0] : '';
			return '' !== $first ? $first : __( 'Customer', 'wc-customer-club' );
		}

		/**
		 * Name to greet a customer with: their real name, or else the neutral word
		 * "Customer". Never a mobile number or an account name — nobody is greeted
		 * with their own phone number — and never the placeholder «کاربر».
		 *
		 * @param \WP_User $user User.
		 * @return string
		 */
		public static function greeting( $user ) {
			$name = self::display_name( $user );
			return '' !== $name ? $name : __( 'Customer', 'wc-customer-club' );
		}

		/**
		 * Fill the placeholders of an SMS text.
		 *
		 * Values are reduced to plain text and any leftover {placeholder} is removed,
		 * because an SMS is plain text and the customer must never see raw code.
		 *
		 * @param string $template Text with {placeholders}.
		 * @param array  $vars     Values keyed by placeholder name.
		 * @return string
		 */
		public static function render_template( $template, array $vars ) {
			$text = (string) $template;
			$safe = array();
			foreach ( $vars as $key => $value ) {
				$value            = trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
				$safe[ '{' . $key . '}' ] = $value;
			}
			$text = strtr( $text, $safe );
			$text = preg_replace( '/\{[A-Za-z0-9_]+\}/u', '', $text );
			$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
			// Tidy the gaps left by an empty value (", ," or a doubled comma) without touching Persian punctuation.
			$text = preg_replace( '/[ \t]{2,}/u', ' ', $text );
			$text = preg_replace( '/^\s*[،,]\s*/u', '', $text );
			return trim( (string) $text );
		}
	}
}
