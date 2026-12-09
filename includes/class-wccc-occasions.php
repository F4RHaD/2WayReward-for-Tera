<?php
/**
 * Occasions and birthdays.
 *
 * Three jobs live here:
 *  1. The date-of-birth field and the two consent switches in the WooCommerce
 *     "Account details" form (and the same fields on the admin user profile).
 *  2. The list of occasions the store maintains in the admin panel: one built-in
 *     "birthday" row plus rows of two kinds - a fixed Jalali date that returns
 *     every year (Nowruz) and a date of one specific Jalali year (the store
 *     enters lunar occasions such as Women's Day every year itself; nothing is
 *     hard-coded).
 *  3. The daily background run that sends the day's messages.
 *
 * Dates: the visitor chooses a Jalali date with three drop-downs; the plugin
 * stores the Gregorian date (YYYY-MM-DD) plus a Jalali "MM-DD" index used to find
 * today's birthdays with one indexed query. Every conversion goes through the
 * Jalali library shipped by "Persian WooCommerce":
 *   Morilog\Jalali\CalendarUtils::toJalali( $gy, $gm, $gd ), ::toGregorian( $jy, $jm, $jd ),
 *   ::isValidateJalaliDate( $jy, $jm, $jd ), ::jalaliMonthLength( $jy, $jm )
 * (verified in persian-woocommerce/vendor/morilog/jalali/src/CalendarUtils.php).
 *
 * "Today" is always evaluated in Tehran time, whatever the WordPress time zone is.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Occasions' ) ) {

	/**
	 * Occasions and birthdays.
	 */
	final class WCCC_Occasions {

		const STATE_OPTION    = 'wccc_occasion_run';
		const CONTINUE_HOOK   = 'wccc_occasion_continue';
		const SEND_HOOK       = 'wccc_send_occasion_sms';
		const BIRTHDATE_META  = '_wccc_birthdate';
		const BIRTH_MD_META   = '_wccc_birth_md';
		const OPTIN_META      = '_wccc_occasion_optin';
		const TYPE_BIRTHDAY   = 'birthday';
		const TYPE_FIXED      = 'fixed';
		const TYPE_YEARLY     = 'yearly';
		const BIRTHDAY_ID     = 'birthday';
		const CONTINUE_DELAY  = 120;
		const MIN_BIRTH_YEAR  = 1300;

		/**
		 * Wire hooks.
		 */
		public function __construct() {
			add_action( 'woocommerce_edit_account_form', array( $this, 'account_fields' ), 20 );
			add_action( 'woocommerce_save_account_details_errors', array( $this, 'validate_account_fields' ), 10, 2 );
			add_action( 'woocommerce_save_account_details', array( $this, 'save_account_fields' ), 20 );

			add_action( 'show_user_profile_fields', array( $this, 'profile_fields' ) );
			add_action( 'edit_user_profile_fields', array( $this, 'profile_fields' ) );
			add_action( 'personal_options_update', array( $this, 'save_profile_fields' ), 20 );
			add_action( 'edit_user_profile_update', array( $this, 'save_profile_fields' ), 20 );

			add_action( self::CONTINUE_HOOK, array( $this, 'continue_run' ) );
			add_action( self::SEND_HOOK, array( $this, 'send_reserved' ) );
		}

		/* ---------------------------------------------------------------------
		 * Calendar helpers
		 * ------------------------------------------------------------------- */

		/**
		 * Can Jalali dates be converted (library of "Persian WooCommerce" loaded)?
		 *
		 * @return bool
		 */
		public static function jalali_available() {
			return WCCC_Deps::jalali();
		}

		/**
		 * Current moment in Tehran time.
		 *
		 * @return \DateTimeImmutable|null
		 */
		public static function tehran_now() {
			try {
				return new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Tehran' ) );
			} catch ( \Exception $e ) {
				return null;
			}
		}

		/**
		 * Today's Jalali date in Tehran.
		 *
		 * @return array|null {year, month, day} or null when the calendar is unavailable.
		 */
		public static function today() {
			$now = self::tehran_now();
			if ( ! $now || ! WCCC_Deps::jalali() ) {
				return null;
			}
			$j = \Morilog\Jalali\CalendarUtils::toJalali( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), (int) $now->format( 'j' ) );
			return array(
				'year'  => (int) $j[0],
				'month' => (int) $j[1],
				'day'   => (int) $j[2],
			);
		}

		/**
		 * Next occurrence of an hour of the day in Tehran time.
		 *
		 * @param int $hour 0-23.
		 * @return int Unix timestamp.
		 */
		public static function next_run_timestamp( $hour ) {
			$now = self::tehran_now();
			if ( ! $now ) {
				return time() + DAY_IN_SECONDS;
			}
			$hour = min( 23, max( 0, (int) $hour ) );
			$next = $now->setTime( $hour, 0, 0 );
			if ( $next->getTimestamp() <= $now->getTimestamp() ) {
				$next = $next->modify( '+1 day' );
			}
			return $next->getTimestamp();
		}

		/**
		 * Gregorian YYYY-MM-DD -> Jalali parts.
		 *
		 * @param string $gregorian Date.
		 * @return array|null {year, month, day}
		 */
		public static function to_jalali( $gregorian ) {
			$parts = explode( '-', (string) $gregorian );
			if ( ! WCCC_Deps::jalali() || 3 !== count( $parts ) || ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
				return null;
			}
			$j = \Morilog\Jalali\CalendarUtils::toJalali( (int) $parts[0], (int) $parts[1], (int) $parts[2] );
			return array(
				'year'  => (int) $j[0],
				'month' => (int) $j[1],
				'day'   => (int) $j[2],
			);
		}

		/**
		 * Jalali "MM-DD" of a Gregorian date (the birthday index).
		 *
		 * @param string $gregorian Date.
		 * @return string
		 */
		public static function jalali_md( $gregorian ) {
			$j = self::to_jalali( $gregorian );
			return $j ? sprintf( '%02d-%02d', $j['month'], $j['day'] ) : '';
		}

		/**
		 * Validate a date of birth chosen in a form and convert it to Gregorian YYYY-MM-DD.
		 *
		 * @param array $source Submitted fields (the $_POST array).
		 * @return array {date, error} An empty date means "remove the date of birth".
		 */
		public static function birthdate_from_input( $source ) {
			$parts = array();
			foreach ( array( 'year', 'month', 'day' ) as $unit ) {
				$key          = 'wccc_birth_' . $unit;
				$parts[ $unit ] = isset( $source[ $key ] ) && is_string( $source[ $key ] ) ? preg_replace( '/\D/', '', WCCC_Format::latin_digits( wp_unslash( $source[ $key ] ) ) ) : '';
			}
			if ( '' === $parts['year'] && '' === $parts['month'] && '' === $parts['day'] ) {
				return array(
					'date'  => '',
					'error' => '',
				);
			}
			if ( '' === $parts['year'] || '' === $parts['month'] || '' === $parts['day'] ) {
				return array(
					'date'  => '',
					'error' => __( 'Please choose the complete date of birth (year, month and day).', 'wc-customer-club' ),
				);
			}

			$today = self::today();
			if ( ! $today ) {
				return array(
					'date'  => '',
					'error' => __( 'The Jalali calendar is not available right now, so the date of birth was not saved. Please try again later.', 'wc-customer-club' ),
				);
			}

			$year  = (int) $parts['year'];
			$month = (int) $parts['month'];
			$day   = (int) $parts['day'];
			if ( $year < self::MIN_BIRTH_YEAR || $year > $today['year'] || ! \Morilog\Jalali\CalendarUtils::isValidateJalaliDate( $year, $month, $day ) ) {
				return array(
					'date'  => '',
					'error' => __( 'The date of birth you chose is not a valid date.', 'wc-customer-club' ),
				);
			}

			$g = \Morilog\Jalali\CalendarUtils::toGregorian( $year, $month, $day );
			return array(
				'date'  => sprintf( '%04d-%02d-%02d', $g[0], $g[1], $g[2] ),
				'error' => '',
			);
		}

		/**
		 * Save (or remove) the date of birth and its birthday index.
		 *
		 * @param int    $user_id   User.
		 * @param string $gregorian YYYY-MM-DD, or an empty string to remove.
		 */
		public static function store_birthdate( $user_id, $gregorian ) {
			$user_id = absint( $user_id );
			if ( ! $user_id ) {
				return;
			}
			if ( '' === $gregorian ) {
				delete_user_meta( $user_id, self::BIRTHDATE_META );
				delete_user_meta( $user_id, self::BIRTH_MD_META );
				return;
			}
			$md = self::jalali_md( $gregorian );
			update_user_meta( $user_id, self::BIRTHDATE_META, $gregorian );
			if ( $md ) {
				update_user_meta( $user_id, self::BIRTH_MD_META, $md );
			}
		}

		/**
		 * Meta keys of date-of-birth fields owned by other plugins.
		 *
		 * The source of "Persian WooCommerce" 10.0.7 and Pinova 1.3.0 contains no
		 * birthday field, so this list is empty by default. A developer who runs
		 * another birthday plugin registers its meta key with the filter
		 * `wccc_birthdate_meta_keys`; the value must be a Gregorian YYYY-MM-DD (or YYYY/MM/DD).
		 *
		 * @return string[]
		 */
		public static function external_meta_keys() {
			$keys = apply_filters( 'wccc_birthdate_meta_keys', array() );
			$keys = is_array( $keys ) ? $keys : array();
			return array_values( array_unique( array_filter( array_map( 'sanitize_key', $keys ) ) ) );
		}

		/**
		 * A user's date of birth as Gregorian YYYY-MM-DD (own field first, then other plugins' fields).
		 *
		 * @param int $user_id User.
		 * @return string Empty when unknown.
		 */
		public static function get_birthdate( $user_id ) {
			$user_id = absint( $user_id );
			$own     = (string) get_user_meta( $user_id, self::BIRTHDATE_META, true );
			if ( self::is_gregorian_date( $own ) ) {
				return $own;
			}
			foreach ( self::external_meta_keys() as $key ) {
				$value = trim( str_replace( '/', '-', (string) get_user_meta( $user_id, $key, true ) ) );
				if ( self::is_gregorian_date( $value ) ) {
					return $value;
				}
			}
			return '';
		}

		/**
		 * Is this a real Gregorian YYYY-MM-DD date?
		 *
		 * @param string $date Date.
		 * @return bool
		 */
		private static function is_gregorian_date( $date ) {
			$parts = explode( '-', $date );
			return 3 === count( $parts ) && preg_match( '/^\d{4}$/', $parts[0] ) && checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] );
		}

		/**
		 * Give users whose date of birth lives in another plugin's field their birthday index.
		 *
		 * @param int $limit Maximum users per run.
		 */
		private function sync_external_birthdates( $limit ) {
			$keys = self::external_meta_keys();
			if ( ! $keys ) {
				return;
			}
			$clauses = array();
			foreach ( $keys as $key ) {
				$clauses[] = array(
					'key'     => $key,
					'compare' => 'EXISTS',
				);
			}
			$query = new \WP_User_Query(
				array(
					'fields'       => 'ID',
					'number'       => $limit,
					'orderby'      => 'ID',
					'order'        => 'ASC',
					'count_total'  => false,
					'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- background job only.
						'relation' => 'AND',
						array_merge( array( 'relation' => 'OR' ), $clauses ),
						array(
							'key'     => self::BIRTH_MD_META,
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);
			foreach ( (array) $query->get_results() as $user_id ) {
				$gregorian = self::get_birthdate( $user_id );
				$md        = $gregorian ? self::jalali_md( $gregorian ) : '';
				if ( $md ) {
					update_user_meta( absint( $user_id ), self::BIRTH_MD_META, $md );
				}
			}
		}

		/* ---------------------------------------------------------------------
		 * Account form and admin profile
		 * ------------------------------------------------------------------- */

		/**
		 * Jalali month names.
		 *
		 * @return array<int, string>
		 */
		public static function month_names() {
			return array(
				1  => __( 'Farvardin', 'wc-customer-club' ),
				2  => __( 'Ordibehesht', 'wc-customer-club' ),
				3  => __( 'Khordad', 'wc-customer-club' ),
				4  => __( 'Tir', 'wc-customer-club' ),
				5  => __( 'Mordad', 'wc-customer-club' ),
				6  => __( 'Shahrivar', 'wc-customer-club' ),
				7  => __( 'Mehr', 'wc-customer-club' ),
				8  => __( 'Aban', 'wc-customer-club' ),
				9  => __( 'Azar', 'wc-customer-club' ),
				10 => __( 'Dey', 'wc-customer-club' ),
				11 => __( 'Bahman', 'wc-customer-club' ),
				12 => __( 'Esfand', 'wc-customer-club' ),
			);
		}

		/**
		 * The three date-of-birth drop-downs (Jalali year, month, day).
		 *
		 * @param int    $user_id User (selects her stored date).
		 * @param string $suffix  Text appended to the label, for the admin profile.
		 * @return string HTML
		 */
		public static function birth_selects( $user_id, $suffix = '' ) {
			$today = self::today();
			if ( ! $today ) {
				return '';
			}
			$stored   = self::to_jalali( self::get_birthdate( $user_id ) );
			$selected = $stored ? $stored : array( 'year' => 0, 'month' => 0, 'day' => 0 );
			$suffix   = '' !== $suffix ? '<span class="description"> ' . esc_html( $suffix ) . '</span>' : '';

			$html  = '<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide wccc-birth-row">';
			$html .= '<label>' . esc_html__( 'Date of birth (Solar Hijri)', 'wc-customer-club' ) . $suffix . '</label>';
			$html .= '<span class="wccc-birth-selects">';

			$html .= '<select name="wccc_birth_year" aria-label="' . esc_attr__( 'Year of birth', 'wc-customer-club' ) . '">';
			$html .= '<option value="">' . esc_html__( 'Year', 'wc-customer-club' ) . '</option>';
			for ( $year = $today['year']; $year >= self::MIN_BIRTH_YEAR; $year-- ) {
				$html .= sprintf( '<option value="%1$d"%2$s>%1$d</option>', $year, selected( $selected['year'], $year, false ) );
			}
			$html .= '</select>';

			$html .= '<select name="wccc_birth_month" aria-label="' . esc_attr__( 'Month of birth', 'wc-customer-club' ) . '">';
			$html .= '<option value="">' . esc_html__( 'Month', 'wc-customer-club' ) . '</option>';
			foreach ( self::month_names() as $number => $name ) {
				$html .= sprintf( '<option value="%1$d"%2$s>%3$s</option>', $number, selected( $selected['month'], $number, false ), esc_html( $name ) );
			}
			$html .= '</select>';

			$html .= '<select name="wccc_birth_day" aria-label="' . esc_attr__( 'Day of birth', 'wc-customer-club' ) . '">';
			$html .= '<option value="">' . esc_html__( 'Day', 'wc-customer-club' ) . '</option>';
			for ( $day = 1; $day <= 31; $day++ ) {
				$html .= sprintf( '<option value="%1$d"%2$s>%1$d</option>', $day, selected( $selected['day'], $day, false ) );
			}
			$html .= '</select>';

			$html .= '</span></p>';
			return $html;
		}

		/**
		 * Has the customer agreed to occasion SMS?
		 *
		 * @param int $user_id User.
		 * @return bool
		 */
		public static function opted_in( $user_id ) {
			$stored = get_user_meta( absint( $user_id ), self::OPTIN_META, true );
			if ( '' === $stored || false === $stored ) {
				return (bool) WCCC_Settings::get( 'sms', 'occasion_optin_default' );
			}
			return '1' === (string) $stored;
		}

		/**
		 * Checkbox for occasion SMS.
		 *
		 * @param int $user_id User.
		 * @return string HTML
		 */
		public static function optin_checkbox( $user_id ) {
			return sprintf(
				'<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide wccc-consent-row"><label><input type="checkbox" name="wccc_occasion_optin" value="1" %1$s /> %2$s</label></p>',
				checked( self::opted_in( $user_id ), true, false ),
				esc_html__( 'Send me congratulations SMS on my birthday and special occasions', 'wc-customer-club' )
			);
		}

		/**
		 * Checkbox for wallet SMS.
		 *
		 * @param int $user_id User.
		 * @return string HTML
		 */
		public static function wallet_checkbox( $user_id ) {
			return sprintf(
				'<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide wccc-consent-row"><label><input type="checkbox" name="wccc_wallet_sms" value="1" %1$s /> %2$s</label></p>',
				checked( '0' !== (string) get_user_meta( absint( $user_id ), WCCC_Wallet_Sms::OPTIN_META, true ), true, false ),
				esc_html__( 'Send me an SMS when credit is added to my wallet', 'wc-customer-club' )
			);
		}

		/**
		 * Add the fields to the WooCommerce "Account details" form.
		 */
		public function account_fields() {
			$user_id = get_current_user_id();
			if ( ! $user_id ) {
				return;
			}
			echo '<input type="hidden" name="wccc_account_fields" value="1" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<div class="wccc-account-fields">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( self::jalali_available() ) {
				echo self::birth_selects( $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::optin_checkbox( $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo self::wallet_checkbox( $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		/**
		 * Validate the submitted fields (WooCommerce has already verified the form nonce).
		 *
		 * @param \WP_Error $errors Errors collected by WooCommerce.
		 * @param \WP_User  $user   Account being saved.
		 */
		public function validate_account_fields( $errors, $user ) {
			if ( ! is_object( $errors ) || empty( $_POST['wccc_account_fields'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				return;
			}
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by WooCommerce before this hook.
			$parsed = self::birthdate_from_input( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			// phpcs:enable
			if ( '' !== $parsed['error'] ) {
				$errors->add( 'wccc_birthdate', $parsed['error'] );
			}
		}

		/**
		 * Save the submitted fields (runs only when the form had no errors).
		 *
		 * @param int $user_id User.
		 */
		public function save_account_fields( $user_id ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by WooCommerce before this hook.
			if ( empty( $_POST['wccc_account_fields'] ) ) {
				return;
			}
			$parsed = self::birthdate_from_input( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( '' === $parsed['error'] ) {
				self::store_birthdate( $user_id, $parsed['date'] );
			}
			$this->save_switches( $user_id, $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			// phpcs:enable
		}

		/**
		 * Store the two consent switches.
		 *
		 * @param int   $user_id User.
		 * @param array $source  Submitted fields.
		 */
		private function save_switches( $user_id, $source ) {
			update_user_meta( absint( $user_id ), self::OPTIN_META, empty( $source['wccc_occasion_optin'] ) ? '0' : '1' );
			update_user_meta( absint( $user_id ), WCCC_Wallet_Sms::OPTIN_META, empty( $source['wccc_wallet_sms'] ) ? '0' : '1' );
		}

		/**
		 * Same fields on the admin user profile, so the store can maintain them for a customer
		 * (for example after the customer replies "stop").
		 *
		 * @param \WP_User $user Profile being edited.
		 */
		public function profile_fields( $user ) {
			if ( ! current_user_can( 'edit_user', $user->ID ) ) {
				return;
			}
			echo '<h2>' . esc_html__( 'Customer Club', 'wc-customer-club' ) . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<table class="form-table" role="presentation"><tr class="wccc-profile-row"><th scope="row">' . esc_html__( 'SMS and date of birth', 'wc-customer-club' ) . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( self::jalali_available() ) {
				echo self::birth_selects( $user->ID, __( 'Stored as a Gregorian date.', 'wc-customer-club' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::optin_checkbox( $user->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} else {
				echo '<p class="description">' . esc_html__( 'The Jalali calendar is not available, so the date of birth and occasion SMS cannot be edited here.', 'wc-customer-club' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo self::wallet_checkbox( $user->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			wp_nonce_field( 'wccc_profile_' . $user->ID, 'wccc_profile_nonce' );
			echo '</td></tr></table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		/**
		 * Save the admin profile fields.
		 *
		 * @param int $user_id User.
		 */
		public function save_profile_fields( $user_id ) {
			$user_id = absint( $user_id );
			if ( ! isset( $_POST['wccc_profile_nonce'] ) || ! current_user_can( 'edit_user', $user_id ) ) {
				return;
			}
			check_admin_referer( 'wccc_profile_' . $user_id, 'wccc_profile_nonce' );

			// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$source = $_POST;
			// phpcs:enable
			$parsed = self::birthdate_from_input( $source );
			if ( '' === $parsed['error'] ) {
				self::store_birthdate( $user_id, $parsed['date'] );
			}
			$this->save_switches( $user_id, $source );
		}

		/* ---------------------------------------------------------------------
		 * The occasion list
		 * ------------------------------------------------------------------- */

		/**
		 * Variables allowed in occasion texts.
		 *
		 * @return string[]
		 */
		public static function message_variables() {
			return array( 'name', 'site_name', 'occasion' );
		}

		/**
		 * Factory defaults: the birthday row and one fixed example (Nowruz).
		 *
		 * @return array
		 */
		public static function default_rows() {
			return array(
				array(
					'id'      => self::BIRTHDAY_ID,
					'type'    => self::TYPE_BIRTHDAY,
					'name'    => '',
					'year'    => 0,
					'month'   => 0,
					'day'     => 0,
					'message' => __( 'Dear {name}, happy birthday! We wish you a wonderful year ahead. {site_name}', 'wc-customer-club' ),
					'enabled' => 1,
				),
				array(
					'id'      => 'o0000001',
					'type'    => self::TYPE_FIXED,
					'name'    => __( 'Nowruz', 'wc-customer-club' ),
					'year'    => 0,
					'month'   => 1,
					'day'     => 1,
					'message' => __( 'Dear {name}, happy {occasion}! May the new year bring you health and joy. {site_name}', 'wc-customer-club' ),
					'enabled' => 1,
				),
			);
		}

		/**
		 * All occasion rows.
		 *
		 * @return array
		 */
		public static function rows() {
			$rows = get_option( WCCC_Plugin::OPTION_OCCASIONS, null );
			if ( ! is_array( $rows ) ) {
				$rows = self::default_rows();
			}
			return $rows;
		}

		/**
		 * Public name of a row.
		 *
		 * @param array $row Row.
		 * @return string
		 */
		public static function row_name( $row ) {
			if ( self::TYPE_BIRTHDAY === $row['type'] ) {
				return __( 'Birthday', 'wc-customer-club' );
			}
			return (string) $row['name'];
		}

		/**
		 * Validate the occasion table submitted in the admin panel.
		 *
		 * @param mixed $input Submitted rows.
		 * @return array {rows, errors}
		 */
		public static function sanitize_rows( $input ) {
			$rows     = array();
			$errors   = array();
			$ids      = array();
			$input    = is_array( $input ) ? $input : array();
			$types    = array( self::TYPE_BIRTHDAY, self::TYPE_FIXED, self::TYPE_YEARLY );
			$previous = array();

			// The stored rows by id: when an edited row turns out invalid, its previous version is kept.
			foreach ( self::rows() as $old ) {
				if ( is_array( $old ) && isset( $old['id'] ) ) {
					$previous[ (string) $old['id'] ] = $old;
				}
			}

			$has_birthday = false;

			foreach ( $input as $position => $raw ) {
				$raw     = is_array( $raw ) ? $raw : array();
				$line    = (int) $position + 1;
				$type    = isset( $raw['type'] ) ? sanitize_key( wp_unslash( $raw['type'] ) ) : '';
				$deleted = ! empty( $raw['delete'] );

				if ( ! in_array( $type, $types, true ) || ( $deleted && self::TYPE_BIRTHDAY !== $type ) ) {
					continue;
				}
				// There is only one birthday row; a second one in the request is ignored.
				if ( self::TYPE_BIRTHDAY === $type && $has_birthday ) {
					continue;
				}
				$has_birthday = ( self::TYPE_BIRTHDAY === $type );

				$label = self::TYPE_BIRTHDAY === $type ? __( 'Birthday', 'wc-customer-club' ) : sprintf( __( 'Row %s', 'wc-customer-club' ), WCCC_Format::persian_digits( (string) $line ) );
				// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the caller verified the nonce; the value is normalized here.
				$stored_id = ( self::TYPE_BIRTHDAY === $type ) ? self::BIRTHDAY_ID : ( isset( $raw['id'] ) && is_string( $raw['id'] ) ? sanitize_key( wp_unslash( $raw['id'] ) ) : '' );
				// phpcs:enable

				// The empty row at the end of the form, left untouched, is ignored silently.
				if ( self::TYPE_BIRTHDAY !== $type && '' === $stored_id && empty( $raw['name'] ) && empty( $raw['message'] ) ) {
					continue;
				}

				$row = array(
					'id'      => self::BIRTHDAY_ID,
					'type'    => $type,
					'name'    => '',
					'year'    => 0,
					'month'   => 0,
					'day'     => 0,
					'message' => '',
					'enabled' => empty( $raw['enabled'] ) ? 0 : 1,
				);

				if ( self::TYPE_BIRTHDAY !== $type ) {
					$row['name'] = trim( wp_strip_all_tags( (string) wp_unslash( isset( $raw['name'] ) && is_scalar( $raw['name'] ) ? $raw['name'] : '' ) ) );
					if ( function_exists( 'mb_substr' ) ) {
						$row['name'] = mb_substr( $row['name'], 0, 60, 'UTF-8' );
					} else {
						$row['name'] = substr( $row['name'], 0, 60 );
					}
					if ( '' === $row['name'] ) {
						self::reject_row( $label, __( 'the occasion name is missing', 'wc-customer-club' ), $stored_id, $previous, $rows, $ids, $errors );
						continue;
					}

					$year  = self::int_from( $raw, 'year' );
					$month = self::int_from( $raw, 'month' );
					$day   = self::int_from( $raw, 'day' );
					$valid = ( self::TYPE_YEARLY === $type ) ? $year >= self::MIN_BIRTH_YEAR && $year <= 1600 : true;
					if ( ! $valid || $month < 1 || $month > 12 || $day < 1 || $day > 31 ) {
						self::reject_row( $label, __( 'the date is not a valid Solar Hijri date', 'wc-customer-club' ), $stored_id, $previous, $rows, $ids, $errors );
						continue;
					}
					// A fixed date is checked in a leap year, so the last day of Esfand is accepted too.
					if ( self::jalali_available() && ! \Morilog\Jalali\CalendarUtils::isValidateJalaliDate( self::TYPE_YEARLY === $type ? $year : self::leap_year(), $month, $day ) ) {
						self::reject_row( $label, __( 'the date is not a valid Solar Hijri date', 'wc-customer-club' ), $stored_id, $previous, $rows, $ids, $errors );
						continue;
					}
					$row['year']  = self::TYPE_YEARLY === $type ? $year : 0;
					$row['month'] = $month;
					$row['day']    = $day;

					$id = $stored_id;
					if ( ! preg_match( '/^[a-z0-9]{6,16}$/', $id ) || isset( $ids[ $id ] ) || self::BIRTHDAY_ID === $id ) {
						$id = 'o' . substr( strtolower( wp_generate_password( 8, false ) ), 0, 8 );
					}
					$ids[ $id ] = true;
					$row['id']  = $id;
				}

				$error   = '';
				$message = WCCC_Settings::clean_template( isset( $raw['message'] ) && is_scalar( $raw['message'] ) ? $raw['message'] : '', self::message_variables(), $error );
				if ( null === $message ) {
					self::reject_row( $label, $error, $stored_id, $previous, $rows, $ids, $errors );
					continue;
				}
				$row['message'] = $message;

				if ( self::TYPE_BIRTHDAY === $type ) {
					array_unshift( $rows, $row );
				} else {
					$rows[] = $row;
				}
			}

			// The birthday row cannot be deleted; restore it (switched off) when it is missing.
			if ( empty( $rows[0]['type'] ) || self::TYPE_BIRTHDAY !== $rows[0]['type'] ) {
				$defaults            = self::default_rows();
				$birthday            = $defaults[0];
				$birthday['enabled'] = 0;
				array_unshift( $rows, $birthday );
			}

			return array(
				'rows'   => array_values( $rows ),
				'errors' => $errors,
			);
		}

		/**
		 * Report an invalid row. When the row exists already, its stored version is kept,
		 * so a typing mistake can never make an occasion disappear.
		 *
		 * @param string $label     Row label for the message.
		 * @param string $reason    Why the row is rejected.
		 * @param string $stored_id Id of the stored row ('' for a new row).
		 * @param array  $previous  Stored rows by id.
		 * @param array  $rows      Accepted rows (by reference).
		 * @param array  $ids       Ids in use (by reference).
		 * @param array  $errors    Error messages (by reference).
		 */
		private static function reject_row( $label, $reason, $stored_id, array $previous, array &$rows, array &$ids, array &$errors ) {
			if ( '' !== $stored_id && isset( $previous[ $stored_id ] ) ) {
				$kept = $previous[ $stored_id ];
				if ( self::TYPE_BIRTHDAY === $kept['type'] ) {
					array_unshift( $rows, $kept );
				} else {
					$rows[] = $kept;
				}
				$ids[ $stored_id ] = true;
				/* translators: 1: row label, 2: reason */
				$errors[] = sprintf( __( '%1$s: %2$s. Your change was not saved and the previous version of the row was kept.', 'wc-customer-club' ), $label, $reason );
				return;
			}
			/* translators: 1: row label, 2: reason */
			$errors[] = sprintf( __( '%1$s: %2$s. The row was not saved.', 'wc-customer-club' ), $label, $reason );
		}

		/**
		 * A Jalali year in which Esfand has 30 days (found with the library itself).
		 *
		 * @return int
		 */
		private static function leap_year() {
			if ( WCCC_Deps::jalali() ) {
				for ( $year = 1400; $year <= 1412; $year++ ) {
					if ( 30 === (int) \Morilog\Jalali\CalendarUtils::jalaliMonthLength( $year, 12 ) ) {
						return $year;
					}
				}
			}
			return 1403;
		}

		/**
		 * Integer field of a submitted row (Persian digits allowed).
		 *
		 * @param array  $raw Row.
		 * @param string $key Key.
		 * @return int 0 when empty or not a number.
		 */
		private static function int_from( $raw, $key ) {
			if ( ! isset( $raw[ $key ] ) || ! is_scalar( $raw[ $key ] ) ) {
				return 0;
			}
			$text = WCCC_Format::latin_digits( wp_unslash( (string) $raw[ $key ] ) );
			return preg_match( '/^\d{1,4}$/', $text ) ? (int) $text : 0;
		}

		/* ---------------------------------------------------------------------
		 * Daily run
		 * ------------------------------------------------------------------- */

		/**
		 * Is everything needed for sending present?
		 *
		 * @return true|\WP_Error
		 */
		public function readiness() {
			if ( ! WCCC_Settings::get( 'sms', 'occasion_sms_enabled' ) ) {
				return new \WP_Error( 'wccc_occasions_off', __( 'Occasion SMS is switched off on the SMS tab.', 'wc-customer-club' ) );
			}
			if ( ! WCCC_Deps::sms() ) {
				return new \WP_Error( 'wccc_sms_plugin', __( 'The "Persian WooCommerce SMS" plugin is not active, so no SMS can be sent.', 'wc-customer-club' ) );
			}
			if ( ! WCCC_Deps::jalali() ) {
				return new \WP_Error( 'wccc_jalali', __( 'The "Persian WooCommerce" plugin is not active, so Jalali dates cannot be used.', 'wc-customer-club' ) );
			}
			return true;
		}

		/**
		 * The occasions whose date is today.
		 *
		 * @param array $today Jalali date.
		 * @return array
		 */
		public function due_today( $today ) {
			$due           = array();
			// In a year without Esfand 30, a date fixed on Esfand 30 is observed on the last day.
			$short_esfand  = ( 12 === (int) $today['month'] && 29 === (int) $today['day'] && ! self::is_leap_year( (int) $today['year'] ) );
			foreach ( self::rows() as $row ) {
				if ( empty( $row['enabled'] ) ) {
					continue;
				}
				if ( self::TYPE_BIRTHDAY === $row['type'] ) {
					$due[] = $row;
					continue;
				}
				$day_matches  = (int) $row['day'] === (int) $today['day'] || ( $short_esfand && 30 === (int) $row['day'] );
				$year_matches = self::TYPE_FIXED === $row['type'] || (int) $row['year'] === (int) $today['year'];
				if ( (int) $row['month'] === (int) $today['month'] && $day_matches && $year_matches ) {
					$due[] = $row;
				}
			}
			return $due;
		}

		/**
		 * Does this Jalali year have a 30th day of Esfand?
		 *
		 * @param int $year Jalali year.
		 * @return bool
		 */
		private static function is_leap_year( $year ) {
			return WCCC_Deps::jalali() && 30 === (int) \Morilog\Jalali\CalendarUtils::jalaliMonthLength( $year, 12 );
		}

		/**
		 * Reserve today's occasion SMS, at most "Maximum SMS per run" of them.
		 * The remainder is picked up by an automatic follow-up run two minutes later.
		 *
		 * @return int|\WP_Error Number of messages reserved.
		 */
		public function run() {
			$ready = $this->readiness();
			if ( true !== $ready ) {
				return $ready;
			}
			$today = self::today();
			if ( ! $today ) {
				return new \WP_Error( 'wccc_jalali', __( 'The Jalali calendar is not available right now.', 'wc-customer-club' ) );
			}

			$this->sync_external_birthdates( 200 );

			$due     = $this->due_today( $today );
			$day_key = sprintf( '%04d-%02d-%02d', $today['year'], $today['month'], $today['day'] );
			$state   = get_option( self::STATE_OPTION, array() );
			if ( ! is_array( $state ) || ! isset( $state['day'], $state['index'], $state['offset'] ) || $day_key !== $state['day'] ) {
				$state = array(
					'day'    => $day_key,
					'index'  => 0,
					'offset' => 0,
				);
			}

			$cap  = max( 1, (int) WCCC_Settings::get( 'general', 'occasion_batch' ) );
			$sent = 0;
			while ( (int) $state['index'] < count( $due ) && $sent < $cap ) {
				$offset = (int) $state['offset'];
				if ( $this->process( $due[ (int) $state['index'] ], $today, $offset, $cap - $sent, $sent ) ) {
					$state['index']++;
					$state['offset'] = 0;
				} else {
					$state['offset'] = $offset;
					break;
				}
			}

			update_option( self::STATE_OPTION, $state, false );

			// Exactly one follow-up run: cancel a stale one, book a new one when work is left.
			WCCC_Plugin::unschedule( self::CONTINUE_HOOK );
			if ( (int) $state['index'] < count( $due ) ) {
				WCCC_Plugin::schedule_single( time() + self::CONTINUE_DELAY, self::CONTINUE_HOOK );
			}
			return $sent;
		}

		/**
		 * Follow-up run for the remainder of a large day.
		 */
		public function continue_run() {
			$this->run();
		}

		/**
		 * Work through one occasion.
		 *
		 * @param array $row    Occasion row.
		 * @param array $today  Jalali date.
		 * @param int   $offset Users already looked at (advanced in place).
		 * @param int   $limit  Messages still allowed in this run.
		 * @param int   $sent   Messages reserved in this run (advanced in place).
		 * @return bool True when this occasion is finished for today.
		 */
		private function process( $row, $today, &$offset, $limit, &$sent ) {
			while ( $sent < $limit ) {
				$ids = $this->candidate_ids( $row, $today, $offset, max( 20, $limit ) );
				if ( ! $ids ) {
					return true;
				}
				foreach ( $ids as $user_id ) {
					if ( $sent >= $limit ) {
						return false;
					}
					if ( $this->reserve( $row, $today, absint( $user_id ) ) ) {
						++$sent;
					}
					++$offset;
				}
				if ( count( $ids ) < max( 20, $limit ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Users who may receive one occasion today, in pages ordered by id.
		 *
		 * @param array $row    Occasion row.
		 * @param array $today  Jalali date.
		 * @param int   $offset Page offset.
		 * @param int   $number Page size.
		 * @return int[] User ids.
		 */
		private function candidate_ids( $row, $today, $offset, $number ) {
			$meta_query = array( 'relation' => 'AND' );

			$consent = array(
				'key'   => self::OPTIN_META,
				'value' => '1',
			);
			if ( WCCC_Settings::get( 'sms', 'occasion_optin_default' ) ) {
				// On by default: everyone who did not switch it off.
				$consent = array(
					'relation' => 'OR',
					$consent,
					array(
						'key'     => self::OPTIN_META,
						'compare' => 'NOT EXISTS',
					),
				);
			}
			$meta_query[] = $consent;

			if ( self::TYPE_BIRTHDAY === $row['type'] ) {
				$meta_query[] = array(
					'key'     => self::BIRTH_MD_META,
					'value'   => $this->birthdays_today( $today ),
					'compare' => 'IN',
				);
			}

			$query = new \WP_User_Query(
				array(
					'fields'      => 'ID',
					'number'      => $number,
					'offset'      => $offset,
					'orderby'     => 'ID',
					'order'       => 'ASC',
					'count_total' => false,
					'meta_query'  => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- background job only.
				)
			);
			return array_map( 'absint', (array) $query->get_results() );
		}

		/**
		 * Jalali "MM-DD" values whose birthday is today. In a non-leap year the last
		 * day of Esfand also covers people born on Esfand 30.
		 *
		 * @param array $today Jalali date.
		 * @return string[]
		 */
		private function birthdays_today( $today ) {
			$values = array( sprintf( '%02d-%02d', $today['month'], $today['day'] ) );
			if ( 12 === (int) $today['month'] && 29 === (int) $today['day'] && ! self::is_leap_year( (int) $today['year'] ) ) {
				$values[] = '12-30';
			}
			return $values;
		}

		/**
		 * Reserve one occasion SMS (once per user, occasion and Jalali year).
		 *
		 * @param array $row     Occasion row.
		 * @param array $today   Jalali date.
		 * @param int   $user_id Recipient.
		 * @return int Log row id, or 0 when nothing was reserved.
		 */
		private function reserve( $row, $today, $user_id ) {
			if ( ! self::opted_in( $user_id ) ) {
				return 0;
			}
			$user = get_userdata( $user_id );
			$sms  = WCCC_Plugin::instance()->module( 'sms' );
			if ( ! $user || ! $sms || '' === $sms->resolve_mobile( $user_id ) ) {
				return 0;
			}

			$name    = self::row_name( $row );
			$message = WCCC_Format::render_template(
				$row['message'],
				array(
					'name'      => WCCC_Format::greeting( $user ),
					'site_name' => get_bloginfo( 'name' ),
					'occasion'  => $name,
				)
			);
			$suffix = trim( (string) WCCC_Settings::get( 'sms', 'unsubscribe_suffix' ) );
			if ( '' !== $suffix ) {
				$message .= ' ' . wp_strip_all_tags( $suffix );
			}
			if ( '' === trim( $message ) ) {
				return 0;
			}

			$log_id = $sms->reserve(
				array(
					'dedupe_key' => $this->dedupe_key( $row, $today['year'], $user_id ),
					'context'    => 'occasion',
					'user_id'    => $user_id,
					'template'   => (string) $row['id'],
					'message'    => $message,
				)
			);
			if ( $log_id ) {
				$sms->schedule( self::SEND_HOOK, array( $log_id ) );
			}
			return $log_id;
		}

		/**
		 * Key that makes an occasion SMS unique per user and Jalali year.
		 *
		 * @param array $row     Occasion row.
		 * @param int   $year    Jalali year.
		 * @param int   $user_id User.
		 * @return string
		 */
		private function dedupe_key( $row, $year, $user_id ) {
			return 'occ:' . (string) $row['id'] . ':' . (int) $year . ':' . absint( $user_id );
		}

		/**
		 * Background job: deliver a reserved occasion SMS.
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
					return (string) $row->message;
				}
			);
		}
	}
}
