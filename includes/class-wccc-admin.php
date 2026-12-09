<?php
/**
 * Admin panel: "Customer Club" under the WooCommerce menu.
 *
 * Six tabs, all in the normal WordPress admin style (Settings API, no framework,
 * no build step):
 *  - dashboard : status cards for the dependencies and the key numbers
 *  - referrals : settings of the friend-referral module
 *  - sms       : the four wallet texts (variable buttons, character counter,
 *                preview, test send) and the SMS switches
 *  - occasions : the occasion table and a "run now" button
 *  - reports   : referrals (status filter, pagination, cancel) and the SMS log
 *  - general   : send hour and per-run limit
 *
 * Every form is protected by a nonce and the "manage_woocommerce" capability;
 * every value is validated before it is stored.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Admin' ) ) {

	/**
	 * Admin panel.
	 */
	final class WCCC_Admin {

		const NONCE_OCCASIONS = 'wccc_save_occasions';
		const NONCE_TEST      = 'wccc_send_test';
		const NONCE_CANCEL    = 'wccc_cancel_referral';
		const NONCE_SET_REF   = 'wccc_admin_set_referrer';
		const NONCE_RUN       = 'wccc_run_occasions';
		const TEST_LIMIT_META = '_wccc_test_sms_limiter';
		const TEST_LIMIT      = 3;
		const TEST_WINDOW     = 600;
		const PER_PAGE        = 20;
		const FLASH_LIFETIME  = 900;

		/**
		 * Wire hooks.
		 */
		public function __construct() {
			add_action( 'admin_menu', array( $this, 'menu' ) );
			add_action( 'admin_init', array( $this, 'maybe_save_occasions' ) );
			add_action( 'admin_post_wccc_send_test', array( $this, 'send_test' ) );
			add_action( 'admin_post_wccc_cancel_referral', array( $this, 'cancel_referral' ) );
			add_action( 'admin_post_wccc_admin_set_referrer', array( $this, 'admin_set_referrer' ) );
			add_action( 'admin_post_wccc_run_occasions', array( $this, 'run_occasions' ) );
			add_action( 'admin_notices', array( $this, 'dependency_notices' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		}

		/* ---------------------------------------------------------------------
		 * Menu, tabs, notices
		 * ------------------------------------------------------------------- */

		/**
		 * Register the page under the WooCommerce menu.
		 */
		public function menu() {
			if ( ! WCCC_Deps::woocommerce() ) {
				return;
			}
			$title = __( 'Customer Club', 'wc-customer-club' );
			add_submenu_page( 'woocommerce', $title, $title, 'manage_woocommerce', WCCC_Plugin::MENU_SLUG, array( $this, 'render_page' ) );
		}

		/**
		 * Styles and script, only on this page.
		 */
		public function assets() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with a constant, never used as data.
			if ( ! isset( $_GET['page'] ) || WCCC_Plugin::MENU_SLUG !== $_GET['page'] ) {
				return;
			}
			$url = WCCC_PLUGIN_URL . 'assets/';
			wp_enqueue_style( 'wccc-admin', $url . 'css/wccc-admin.css', array(), WCCC_Plugin::VERSION );
			wp_enqueue_script( 'wccc-admin', $url . 'js/wccc-admin.js', array(), WCCC_Plugin::VERSION, true );
			wp_localize_script(
				'wccc-admin',
				'wcccAdmin',
				array(
					'samples' => self::sample_values( get_current_user_id() ),
					'testUrl' => admin_url( 'admin-post.php' ),
					'strings' => array(
						'chars' => __( 'characters', 'wc-customer-club' ),
						'parts' => __( 'SMS', 'wc-customer-club' ),
					),
				)
			);
		}

		/**
		 * Tab labels.
		 *
		 * @return array<string, string>
		 */
		private function tabs() {
			return array(
				'dashboard' => __( 'Dashboard', 'wc-customer-club' ),
				'referrals' => __( 'Friend referrals', 'wc-customer-club' ),
				'sms'       => __( 'SMS', 'wc-customer-club' ),
				'occasions' => __( 'Occasions', 'wc-customer-club' ),
				'reports'   => __( 'Reports', 'wc-customer-club' ),
				'general'   => __( 'General settings', 'wc-customer-club' ),
			);
		}

		/**
		 * URL of a tab.
		 *
		 * @param string $tab  Tab slug.
		 * @param array  $args Extra query arguments.
		 * @return string
		 */
		private function tab_url( $tab, array $args = array() ) {
			return add_query_arg(
				array_merge( $args, array( 'page' => WCCC_Plugin::MENU_SLUG, 'tab' => $tab ) ),
				admin_url( 'admin.php' )
			);
		}

		/**
		 * Integer from the query string (navigation values such as the page number).
		 *
		 * @param string $key     Query argument.
		 * @param int    $default Value when absent or malformed.
		 * @return int
		 */
		private function query_int( $key, $default = 0 ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only navigation value.
			return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? absint( $_GET[ $key ] ) : $default;
		}

		/**
		 * The page.
		 */
		public function render_page() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'wc-customer-club' ) );
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only navigation value, validated below.
			$asked = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard';
			$tabs  = $this->tabs();
			$tab   = isset( $tabs[ $asked ] ) ? $asked : 'dashboard';

			$this->print_notices();

			echo '<div class="wrap wccc-wrap">';
			echo '<h1>' . esc_html( __( 'Customer Club', 'wc-customer-club' ) ) . '</h1>';

			echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Customer Club sections', 'wc-customer-club' ) . '">';
			foreach ( $tabs as $slug => $label ) {
				printf(
					'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
					esc_url( $this->tab_url( $slug ) ),
					$slug === $tab ? ' nav-tab-active' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed string.
					esc_html( $label )
				);
			}
			echo '</nav>';

			switch ( $tab ) {
				case 'referrals':
					$this->render_referrals();
					break;
				case 'sms':
					$this->render_sms();
					break;
				case 'occasions':
					$this->render_occasions();
					break;
				case 'reports':
					$this->render_reports();
					break;
				case 'general':
					$this->render_general();
					break;
				default:
					$this->render_dashboard();
					break;
			}

			echo '</div>';
		}

		/**
		 * Settings errors (after a save through options.php) and the messages kept for one request.
		 */
		private function print_notices() {
			$errors = get_settings_errors( 'wccc' );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress adds this flag after a successful save.
			$updated = isset( $_GET['settings-updated'] );
			$stored  = get_transient( $this->flash_key() );

			if ( is_array( $stored ) ) {
				delete_transient( $this->flash_key() );
				$this->notice( isset( $stored['type'] ) ? $stored['type'] : 'success', isset( $stored['messages'] ) && is_array( $stored['messages'] ) ? $stored['messages'] : array() );
			}

			if ( $errors ) {
				settings_errors( 'wccc' );
			} elseif ( $updated && ! is_array( $stored ) ) {
				$this->notice( 'success', array( __( 'The settings were saved.', 'wc-customer-club' ) ) );
			}
		}

		/**
		 * Print one admin notice.
		 *
		 * @param string $type     success|error.
		 * @param array  $messages Messages (plain text, or HTML built with escaping).
		 */
		private function notice( $type, array $messages ) {
			if ( ! $messages ) {
				return;
			}
			echo '<div class="notice notice-' . esc_attr( 'error' === $type ? 'error' : 'success' ) . ' is-dismissible wccc-notice">';
			foreach ( $messages as $message ) {
				echo '<p>' . wp_kses_post( $message ) . '</p>';
			}
			echo '</div>';
		}

		/**
		 * Keep a message for the next request (used after a redirect).
		 *
		 * @param string $type     success|error.
		 * @param array  $messages Messages.
		 */
		private function flash( $type, array $messages ) {
			set_transient(
				$this->flash_key(),
				array(
					'type'     => $type,
					'messages' => array_values( $messages ),
				),
				self::FLASH_LIFETIME
			);
		}

		/**
		 * Per-user name of the flash transient.
		 *
		 * @return string
		 */
		private function flash_key() {
			return 'wccc_flash_' . get_current_user_id();
		}

		/**
		 * A box inside a tab.
		 *
		 * @param string $type info|success|warning|error.
		 * @param string $html  Content (HTML built with escaping).
		 */
		private function box( $type, $html ) {
			$classes = array( 'info', 'success', 'warning', 'error' );
			echo '<div class="notice notice-' . esc_attr( in_array( $type, $classes, true ) ? $type : 'info' ) . ' inline wccc-box"><p>' . wp_kses_post( $html ) . '</p></div>';
		}

		/**
		 * A Settings API form.
		 *
		 * @param string $group Option group.
		 * @param string $page  Settings page slug.
		 */
		private function settings_form( $group, $page ) {
			echo '<form method="post" action="options.php">';
			settings_fields( $group );
			do_settings_sections( $page );
			submit_button();
			echo '</form>';
		}

		/**
		 * The dependencies that are not available, as readable sentences.
		 *
		 * @return string[]
		 */
		public static function missing_dependencies() {
			$missing = array();

			if ( ! WCCC_Deps::woocommerce() ) {
				$missing[] = __( 'WooCommerce is not active. The Customer Club needs WooCommerce; please activate it.', 'wc-customer-club' );
				return $missing;
			}
			if ( ! WCCC_Deps::wallet() ) {
				$missing[] = __( 'The wallet plugin (TeraWallet) is not active. Friend referrals, reward payments and wallet SMS are paused until you activate it.', 'wc-customer-club' );
			}
			if ( ! WCCC_Deps::jalali() || ! WCCC_Deps::persian_woocommerce() ) {
				$missing[] = __( '"Persian WooCommerce" is not active (or its Jalali calendar is not loaded). Date of birth and occasion SMS are paused until you activate it.', 'wc-customer-club' );
			}
			if ( ! WCCC_Deps::sms() ) {
				$missing[] = __( 'The "Persian WooCommerce SMS" plugin is not active. No SMS is sent until you activate it and connect it to an SMS panel.', 'wc-customer-club' );
			}

			return $missing;
		}

		/**
		 * One admin notice for the missing dependencies, on every admin page.
		 */
		public function dependency_notices() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}
			$missing = self::missing_dependencies();
			if ( ! $missing ) {
				return;
			}
			echo '<div class="notice notice-error wccc-notice"><p><strong>' . esc_html__( 'Customer Club:', 'wc-customer-club' ) . '</strong></p><ul class="wccc-list">';
			foreach ( $missing as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul></div>';
		}

		/* ---------------------------------------------------------------------
		 * Dashboard
		 * ------------------------------------------------------------------- */

		/**
		 * Dashboard tab.
		 */
		private function render_dashboard() {
			$wallet  = WCCC_Deps::wallet();
			$jalali  = WCCC_Deps::jalali() && WCCC_Deps::persian_woocommerce();
			$sms     = WCCC_Deps::sms();
			$enabled = (bool) WCCC_Settings::get( 'referrals', 'enabled' );
			$next    = WCCC_Plugin::next_scheduled( WCCC_Plugin::DAILY_HOOK );
			$counts  = $this->counts();

			$cards = array();

			$cards[] = $this->card(
				$wallet,
				__( 'Wallet (TeraWallet)', 'wc-customer-club' ),
				$wallet
					? __( 'Active. Rewards are added to and taken from wallets only through this plugin.', 'wc-customer-club' )
					: __( 'Not active. Friend referrals, reward payments and wallet SMS are paused.', 'wc-customer-club' )
			);

			$cards[] = $this->card(
				$jalali,
				__( 'Persian WooCommerce (Jalali calendar)', 'wc-customer-club' ),
				$jalali
					? __( 'Active. The date of birth and the occasion dates use its Jalali calendar.', 'wc-customer-club' )
					: __( 'Not active. The date of birth and occasion SMS are paused.', 'wc-customer-club' )
			);

			$cards[] = $this->card(
				$sms,
				__( 'Persian WooCommerce SMS', 'wc-customer-club' ),
				$sms
					? __( 'Active. All messages are sent through this plugin; no panel settings are stored here.', 'wc-customer-club' )
					: __( 'Not active. No SMS is sent.', 'wc-customer-club' )
			);

			$cards[] = $this->card(
				true,
				__( 'Shop currency', 'wc-customer-club' ),
				sprintf(
					/* translators: 1: currency name, 2: currency code */
					__( 'The shop currency is %1$s (%2$s). All amounts of this plugin are entered and shown in this unit.', 'wc-customer-club' ),
					esc_html( WCCC_Settings::currency_name() ),
					esc_html( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' )
				)
			);

			$cards[] = $this->card(
				$enabled,
				__( 'Friend referrals', 'wc-customer-club' ),
				$enabled
					? __( 'Switched on. Customers can share their invitation link.', 'wc-customer-club' )
					: __( 'Switched off (the default). Check the reward amounts on the "Friend referrals" tab and then switch it on.', 'wc-customer-club' )
			);

			if ( self::terawallet_referrals_on() ) {
				$cards[] = $this->card(
					'warn',
					__( 'Referral feature of TeraWallet', 'wc-customer-club' ),
					__( 'It is switched on too. Turn one of the two off (its own or this one), otherwise a customer can be rewarded twice for one invitation.', 'wc-customer-club' )
				);
			}

			if ( is_int( $next ) ) {
				$cards[] = $this->card(
					true,
					__( 'Daily job', 'wc-customer-club' ),
					sprintf(
						/* translators: date and time */
						__( 'Next run: %s (Tehran time). It sends the birthday and occasion messages of that day.', 'wc-customer-club' ),
						esc_html( $this->tehran_date_time( $next ) )
					)
				);
			} elseif ( true === $next ) {
				$cards[] = $this->card( true, __( 'Daily job', 'wc-customer-club' ), __( 'It is running right now.', 'wc-customer-club' ) );
			} else {
				$cards[] = $this->card(
					'warn',
					__( 'Daily job', 'wc-customer-club' ),
					__( 'No run is scheduled at the moment. Save the "General settings" tab once to schedule it again.', 'wc-customer-club' )
				);
			}

			echo '<h2>' . esc_html__( 'Status', 'wc-customer-club' ) . '</h2>';
			echo '<div class="wccc-cards">';
			foreach ( $cards as $card ) {
				echo $card; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with escaping above.
			}
			echo '</div>';

			if ( ! self::tables_ready() ) {
				$this->tables_missing_notice();
			}

			echo '<h2>' . esc_html__( 'Numbers', 'wc-customer-club' ) . '</h2>';
			echo '<div class="wccc-cards wccc-numbers">';
			$this->number( WCCC_Format::persian_digits( number_format_i18n( $counts['total'] ) ), __( 'Referrals recorded', 'wc-customer-club' ) );
			$this->number( WCCC_Format::persian_digits( number_format_i18n( $counts['pending'] ) ), __( 'Rewards awaiting the first purchase', 'wc-customer-club' ) );
			$this->number(
				WCCC_Format::persian_digits( number_format_i18n( $counts['paid'] ) ),
				sprintf(
					/* translators: total amount */
					__( 'Referrals paid, %s in total', 'wc-customer-club' ),
					esc_html( WCCC_Format::price( $counts['paid_amount'] ) )
				)
			);
			$this->number( WCCC_Format::persian_digits( number_format_i18n( $counts['sms_month'] ) ), __( 'SMS sent this month', 'wc-customer-club' ) );
			echo '</div>';

			echo '<p>';
			printf(
				'<a href="%1$s" class="button">%2$s</a> <a href="%3$s" class="button">%4$s</a> <a href="%5$s" class="button">%6$s</a>',
				esc_url( $this->tab_url( 'referrals' ) ),
				esc_html__( 'Referral settings', 'wc-customer-club' ),
				esc_url( $this->tab_url( 'sms' ) ),
				esc_html__( 'SMS texts', 'wc-customer-club' ),
				esc_url( $this->tab_url( 'occasions' ) ),
				esc_html__( 'Occasions', 'wc-customer-club' )
			);
			echo '</p>';
		}

		/**
		 * One status card.
		 *
		 * @param bool|string $state true = fine, false = problem, "warn" = warning.
		 * @param string      $title Title.
		 * @param string      $text  Explanation.
		 * @return string HTML
		 */
		private function card( $state, $title, $text ) {
			$class = true === $state ? 'ok' : ( 'warn' === $state ? 'warn' : 'bad' );
			$mark  = true === $state ? '✓' : '!';
			return sprintf(
				'<div class="wccc-card wccc-card-%1$s"><p class="wccc-card-title"><span class="wccc-badge wccc-badge-%1$s">%2$s</span>%3$s</p><p class="wccc-card-text">%4$s</p></div>',
				esc_attr( $class ),
				esc_html( $mark ),
				esc_html( $title ),
				wp_kses_post( $text )
			);
		}

		/**
		 * One number box.
		 *
		 * @param string $number Formatted number.
		 * @param string $label  Caption.
		 */
		private function number( $number, $label ) {
			echo '<div class="wccc-number"><b>' . esc_html( $number ) . '</b><span>' . esc_html( $label ) . '</span></div>';
		}

		/**
		 * Is the referral feature built into TeraWallet switched on?
		 *
		 * The same check TeraWallet's own admin screen uses
		 * (includes/class-woo-wallet-admin.php, is_referral_action_enabled()).
		 *
		 * @return bool
		 */
		private static function terawallet_referrals_on() {
			if ( ! class_exists( 'WOO_Wallet_Actions' ) ) {
				return false;
			}
			$actions = WOO_Wallet_Actions::instance()->actions;
			return isset( $actions['referrals'] ) && is_object( $actions['referrals'] ) && method_exists( $actions['referrals'], 'is_enabled' ) && $actions['referrals']->is_enabled();
		}

		/**
		 * Do both plugin tables exist?
		 *
		 * They are created on activation and again by WCCC_Plugin::maybe_install() when a
		 * creation failed; until then no query may run against them.
		 *
		 * @return bool
		 */
		public static function tables_ready() {
			global $wpdb;

			$ready = true;
			foreach ( array( WCCC_Install::referrals_table(), WCCC_Install::sms_log_table() ) as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the name is generated by the installer.
				if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) {
					$ready = false;
				}
			}
			return $ready;
		}

		/**
		 * Explanation shown instead of numbers and reports while the tables are missing.
		 */
		private function tables_missing_notice() {
			$system  = get_option( WCCC_Plugin::OPTION_SYSTEM, array() );
			$message = __( 'The plugin tables do not exist yet, so no numbers or reports can be shown. WordPress tries to create them again on every visit to the admin area. If this message stays, ask your host whether the database user may create tables.', 'wc-customer-club' );
			if ( is_array( $system ) && ! empty( $system['db_error'] ) ) {
				$message .= ' ' . (string) $system['db_error'];
			}
			$this->box( 'error', $message );
		}

		/**
		 * Key numbers for the dashboard.
		 *
		 * @return array
		 */
		private function counts() {
			global $wpdb;

			if ( ! self::tables_ready() ) {
				return array(
					'total'       => 0,
					'pending'     => 0,
					'paid'        => 0,
					'paid_amount' => 0,
					'sms_month'   => 0,
				);
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables (names come from the installer); values are prepared.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT COUNT(*) AS total,
						COALESCE(SUM(CASE WHEN status = %s THEN 1 ELSE 0 END), 0) AS pending,
						COALESCE(SUM(CASE WHEN status = %s THEN 1 ELSE 0 END), 0) AS paid,
						COALESCE(SUM(CASE WHEN referrer_paid = 1 THEN referrer_amount ELSE 0 END) + SUM(CASE WHEN invitee_paid = 1 THEN invitee_amount ELSE 0 END), 0) AS paid_amount
					FROM ' . WCCC_Install::referrals_table(),
					WCCC_Referrals::STATUS_PENDING,
					WCCC_Referrals::STATUS_PAID
				),
				ARRAY_A
			);

			$month_start = gmdate( 'Y-m-01 00:00:00', (int) current_time( 'timestamp' ) );
			$sms_month   = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM ' . WCCC_Install::sms_log_table() . ' WHERE status = %s AND created_at >= %s', 'sent', $month_start )
			);
			// phpcs:enable

			return array(
				'total'       => is_array( $row ) ? (int) $row['total'] : 0,
				'pending'     => is_array( $row ) ? (int) $row['pending'] : 0,
				'paid'        => is_array( $row ) ? (int) $row['paid'] : 0,
				'paid_amount' => is_array( $row ) ? (float) $row['paid_amount'] : 0,
				'sms_month'   => $sms_month,
			);
		}

		/* ---------------------------------------------------------------------
		 * Referrals settings tab
		 * ------------------------------------------------------------------- */

		/**
		 * Referrals tab.
		 */
		private function render_referrals() {
			if ( ! WCCC_Deps::wallet() ) {
				$this->box( 'warning', __( 'The wallet plugin (TeraWallet) is not active. You can prepare the settings, but nothing is recorded or paid until it is activated.', 'wc-customer-club' ) );
			}
			if ( self::terawallet_referrals_on() ) {
				$this->box( 'warning', __( 'The referral feature built into TeraWallet is switched on too. Turn one of the two off, otherwise a customer can be rewarded twice for one invitation.', 'wc-customer-club' ) );
			}

			$this->box(
				'info',
				__( 'How it works: a customer shares her invitation link. A friend who registers through the link is recorded under her name. When the friend\'s first order reaches the selected status and the minimum amount, both wallets are credited, once only.', 'wc-customer-club' )
			);

			$this->settings_form( WCCC_Settings::GROUP_REFERRALS, 'wccc-referrals' );
		}

		/* ---------------------------------------------------------------------
		 * SMS tab
		 * ------------------------------------------------------------------- */

		/**
		 * SMS tab.
		 */
		private function render_sms() {
			if ( ! WCCC_Deps::sms() ) {
				$this->box( 'warning', __( 'The "Persian WooCommerce SMS" plugin is not active. The texts can be prepared, but nothing is sent.', 'wc-customer-club' ) );
			}
			if ( ! WCCC_Deps::wallet() ) {
				$this->box( 'warning', __( 'The wallet plugin (TeraWallet) is not active, so the wallet event messages are not triggered.', 'wc-customer-club' ) );
			}

			$this->box(
				'info',
				__( 'The test button sends the current text of its box, filled with sample values, to the mobile number of your own profile. Every test send costs one SMS. A message of up to 70 characters is one SMS; longer messages are split into parts of 67 characters.', 'wc-customer-club' )
			);

			$this->settings_form( WCCC_Settings::GROUP_SMS, 'wccc-sms' );

			// The script builds the test-send form with this token. It stays outside the
			// settings form, because forms must not be nested.
			echo '<input type="hidden" id="wccc_test_nonce" value="' . esc_attr( wp_create_nonce( self::NONCE_TEST ) ) . '" />';
		}

		/**
		 * Sample values for previews and test messages.
		 *
		 * @param int $user_id The admin using the page.
		 * @return array
		 */
		public static function sample_values( $user_id = 0 ) {
			$user_id = absint( $user_id );
			$user    = $user_id ? get_userdata( $user_id ) : null;
			$amount  = (float) WCCC_Settings::get( 'referrals', 'reward_referrer' );
			$name    = '';

			foreach ( WCCC_Occasions::rows() as $row ) {
				if ( isset( $row['type'], $row['enabled'] ) && WCCC_Occasions::TYPE_BIRTHDAY !== $row['type'] && $row['enabled'] ) {
					$name = WCCC_Occasions::row_name( $row );
					break;
				}
			}

			return array(
				'name'              => $user ? WCCC_Format::greeting( $user ) : __( 'Customer', 'wc-customer-club' ),
				'amount'            => WCCC_Format::price( $amount ),
				'balance'           => WCCC_Format::price( $amount * 4 ),
				'referral_code'     => 'SAMPLE23',
				'referral_link'     => home_url( '/?ref=SAMPLE23' ),
				'site_name'         => get_bloginfo( 'name' ),
				'occasion'          => '' !== $name ? $name : __( 'Nowruz', 'wc-customer-club' ),
				'occasion_birthday' => __( 'Birthday', 'wc-customer-club' ),
			);
		}

		/**
		 * Handle the test send.
		 */
		public function send_test() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wc-customer-club' ) );
			}
			check_admin_referer( self::NONCE_TEST, '_wpnonce' );
			$back = $this->tab_url( 'sms' );

			// phpcs:ignore WordPress.Security.NonceVerification -- verified above.
			$key    = isset( $_POST['template'] ) && is_string( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : '';
			$labels = WCCC_Settings::template_labels();
			if ( ! isset( $labels[ $key ] ) ) {
				$this->flash( 'error', array( __( 'The message type is not valid.', 'wc-customer-club' ) ) );
				wp_safe_redirect( $back );
				exit;
			}

			// Rate limit: three test messages per ten minutes per admin.
			if ( ! WCCC_Referrals::allow_attempt( get_current_user_id(), self::TEST_LIMIT_META, self::TEST_LIMIT, self::TEST_WINDOW ) ) {
				$this->flash(
					'error',
					array(
						sprintf(
							/* translators: number of minutes */
							__( 'You have sent too many test messages. Please wait about %s minutes and try again.', 'wc-customer-club' ),
							WCCC_Format::persian_digits( number_format_i18n( self::TEST_WINDOW / MINUTE_IN_SECONDS ) )
						),
					)
				);
				wp_safe_redirect( $back );
				exit;
			}

			$fail = function ( $message ) use ( $back ) {
				$this->flash( 'error', array( $message ) );
				wp_safe_redirect( $back );
				exit;
			};

			$plugin = WCCC_Plugin::instance();
			$sms    = $plugin ? $plugin->module( 'sms' ) : null;
			if ( ! $sms || ! $sms->is_ready() ) {
				$fail( __( 'The "Persian WooCommerce SMS" plugin is not active, so no test message can be sent.', 'wc-customer-club' ) );
			}

			$user_id = get_current_user_id();
			$mobile  = $sms->resolve_mobile( $user_id );
			if ( '' === $mobile ) {
				$fail(
					sprintf(
						/* translators: 1: opening link tag, 2: link text, 3: closing link tag */
						__( 'There is no valid mobile number on your own profile, so the test message was not sent. Open %1$s%2$s%3$s and enter your number in the phone field of the billing address, then try again.', 'wc-customer-club' ),
						'<a href="' . esc_url( get_edit_user_link( $user_id ) ) . '">',
						esc_html__( 'your profile', 'wc-customer-club' ),
						'</a>'
					)
				);
			}

			// phpcs:ignore WordPress.Security.NonceVerification -- verified above.
			$text = isset( $_POST['text'] ) && is_string( $_POST['text'] ) ? wp_unslash( $_POST['text'] ) : '';
			if ( '' === trim( wp_strip_all_tags( $text ) ) ) {
				$text = (string) WCCC_Settings::get( 'sms', $key );
			}

			$variables = WCCC_Settings::template_variables();
			$allowed   = isset( $variables[ $key ] ) ? $variables[ $key ] : array();
			$error     = '';
			$text      = WCCC_Settings::clean_template( $text, $allowed, $error );
			if ( null === $text ) {
				$fail( sprintf( __( 'The test message was not sent: %s', 'wc-customer-club' ), $error ) );
			}

			$message = WCCC_Format::render_template( $text, self::sample_values( $user_id ) );
			$result  = $sms->dispatch( $mobile, $message );
			$sent    = ( true === $result );
			$reason  = is_wp_error( $result ) ? $result->get_error_message() : '';

			// Keep the test in the SMS log, like every other message.
			$sms->reserve(
				array(
					'context'  => 'test',
					'user_id'  => $user_id,
					'mobile'   => $mobile,
					'template' => $key,
					'amount'   => (float) WCCC_Settings::get( 'referrals', 'reward_referrer' ),
					'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
					'message'  => $message,
					'status'   => $sent ? 'sent' : 'failed',
					'attempts' => 1,
					'error'    => $reason,
					'sent_at'  => $sent ? current_time( 'mysql' ) : null,
				)
			);

			if ( $sent ) {
				$this->flash(
					'success',
					array(
						sprintf(
							/* translators: 1: message type, 2: masked mobile number */
							__( 'The test message "%1$s" was sent to %2$s.', 'wc-customer-club' ),
							$labels[ $key ],
							WCCC_Format::mask_mobile( $mobile )
						),
					)
				);
			} else {
				$this->flash(
					'error',
					array(
						sprintf(
							/* translators: 1: message type, 2: masked mobile number, 3: error text */
							__( 'The test message "%1$s" could not be sent to %2$s. Error: %3$s', 'wc-customer-club' ),
							$labels[ $key ],
							WCCC_Format::mask_mobile( $mobile ),
							$reason
						),
					)
				);
			}
			wp_safe_redirect( $back );
			exit;
		}

		/* ---------------------------------------------------------------------
		 * Occasions tab
		 * ------------------------------------------------------------------- */

		/**
		 * Save the occasion table (before any output).
		 */
		public function maybe_save_occasions() {
			// phpcs:disable WordPress.Security.NonceVerification -- the nonce is verified below.
			if ( ! isset( $_GET['page'], $_POST['wccc_form'] ) || WCCC_Plugin::MENU_SLUG !== $_GET['page'] || 'occasions' !== $_POST['wccc_form'] ) {
				return;
			}
			// phpcs:enable
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wc-customer-club' ) );
			}
			check_admin_referer( self::NONCE_OCCASIONS, 'wccc_nonce' );

			// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is validated in WCCC_Occasions::sanitize_rows().
			$input  = isset( $_POST['wccc_occasion'] ) && is_array( $_POST['wccc_occasion'] ) ? wp_unslash( $_POST['wccc_occasion'] ) : array();
			$result = WCCC_Occasions::sanitize_rows( $input );

			update_option( WCCC_Plugin::OPTION_OCCASIONS, $result['rows'], false );

			if ( $result['errors'] ) {
				$this->flash( 'error', $result['errors'] );
			} else {
				$this->flash( 'success', array( __( 'The occasion list was saved.', 'wc-customer-club' ) ) );
			}
			wp_safe_redirect( $this->tab_url( 'occasions' ) );
			exit;
		}

		/**
		 * Occasions tab.
		 */
		private function render_occasions() {
			$problems = array();
			if ( ! WCCC_Settings::get( 'sms', 'occasion_sms_enabled' ) ) {
				$problems[] = __( 'Occasion SMS is switched off on the SMS tab.', 'wc-customer-club' );
			}
			if ( ! WCCC_Occasions::jalali_available() || ! WCCC_Deps::persian_woocommerce() ) {
				$problems[] = __( 'The Jalali calendar of "Persian WooCommerce" is not available, so no date can be checked and nothing is sent.', 'wc-customer-club' );
			}
			if ( ! WCCC_Deps::sms() ) {
				$problems[] = __( 'The "Persian WooCommerce SMS" plugin is not active, so nothing can be sent.', 'wc-customer-club' );
			}

			echo '<div class="wccc-occasion-layout">';
			echo '<div class="wccc-occasion-side">';

			if ( $problems ) {
				$this->box( 'warning', implode( ' ', $problems ) );
			} else {
				$this->box(
					'success',
					sprintf(
						/* translators: 1: hour, 2: maximum number per run */
						__( 'Ready. The job runs every day at %1$s:00 (Tehran time) and sends at most %2$s messages per run; the rest follow in an automatic next run.', 'wc-customer-club' ),
						esc_html( WCCC_Format::persian_digits( number_format_i18n( (int) WCCC_Settings::get( 'general', 'occasion_hour' ) ) ) ),
						esc_html( WCCC_Format::persian_digits( number_format_i18n( (int) WCCC_Settings::get( 'general', 'occasion_batch' ) ) ) )
					)
				);
			}

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wccc-run-now">';
			wp_nonce_field( self::NONCE_RUN );
			echo '<input type="hidden" name="action" value="wccc_run_occasions" />';
			submit_button( __( 'Run the daily job now', 'wc-customer-club' ), 'secondary', 'submit', false );
			echo '<p class="description">' . esc_html__( 'Meant for testing: it reserves today\'s birthday and occasion messages exactly like the scheduled run, without repeating any message that was already sent. Reserved messages are delivered in the background within a few minutes.', 'wc-customer-club' ) . '</p>';
			echo '</form>';

			$this->box(
				'info',
				__( 'Two kinds of dates: a fixed date that returns every year (for example Nowruz), and a date of one specific year. Lunar occasions such as Women\'s Day move every year, so enter them again each year as a new row; nothing is hard-coded. Each customer receives one message per occasion per year, and only after agreeing to it in the account details form.', 'wc-customer-club' )
			);

			echo '</div>';

			$today = WCCC_Occasions::today();
			$year  = $today ? (int) $today['year'] : ( (int) gmdate( 'Y' ) - 621 );
			$rows  = WCCC_Occasions::rows();

			echo '<div class="wccc-occasion-main">';
			echo '<form method="post" id="wccc-occasions-form">';
			wp_nonce_field( self::NONCE_OCCASIONS, 'wccc_nonce' );
			echo '<input type="hidden" name="wccc_form" value="occasions" />';

			echo '<table class="widefat striped wccc-occasion-table"><thead><tr>';
			$columns = array(
				__( 'On', 'wc-customer-club' ),
				__( 'Occasion', 'wc-customer-club' ),
				__( 'Date type', 'wc-customer-club' ),
				__( 'Date', 'wc-customer-club' ),
				__( 'SMS text', 'wc-customer-club' ),
				__( 'Delete', 'wc-customer-club' ),
			);
			foreach ( $columns as $column ) {
				echo '<th scope="col">' . esc_html( $column ) . '</th>';
			}
			echo '</tr></thead><tbody>';

			$index = 0;
			foreach ( $rows as $row ) {
				$this->occasion_row( is_array( $row ) ? $row : array(), $index, $year );
				++$index;
			}

			// An empty row at the end: fill it to add an occasion.
			$this->occasion_row(
				array(
					'id'      => '',
					'type'    => WCCC_Occasions::TYPE_YEARLY,
					'name'    => '',
					'year'    => $year,
					'month'   => $today ? (int) $today['month'] : 1,
					'day'     => $today ? (int) $today['day'] : 1,
					'message' => '',
					'enabled' => 1,
				),
				$index,
				$year,
				true
			);

			echo '</tbody></table>';
			echo '<p class="description wccc-new-row-help">' . esc_html__( 'To add an occasion, fill in the last (empty) row; it becomes a normal row after saving. To take a date out, tick "Delete".', 'wc-customer-club' ) . '</p>';
			submit_button( __( 'Save the occasion list', 'wc-customer-club' ) );
			echo '</form>';
			echo '</div></div>';
		}

		/**
		 * One row of the occasion table.
		 *
		 * @param array  $row     Occasion row.
		 * @param int    $index   Row number in the form.
		 * @param int    $year    Current Jalali year (centre of the year drop-down).
		 * @param bool   $is_new  The empty row for a new occasion.
		 */
		private function occasion_row( array $row, $index, $year, $is_new = false ) {
			$name       = 'wccc_occasion[' . (int) $index . ']';
			$type       = isset( $row['type'] ) ? (string) $row['type'] : WCCC_Occasions::TYPE_YEARLY;
			$is_birthday = ( WCCC_Occasions::TYPE_BIRTHDAY === $type );
			$today       = WCCC_Occasions::today();
			$row_year    = isset( $row['year'] ) ? (int) $row['year'] : 0;
			$years       = array( $year - 1, $year, $year + 1 );
			if ( $row_year && ! in_array( $row_year, $years, true ) ) {
				$years[] = $row_year;
			}
			$past = ( WCCC_Occasions::TYPE_YEARLY === $type && $today && $row_year < (int) $today['year'] );

			echo '<tr class="wccc-row' . ( $is_new ? ' wccc-row-new' : '' ) . '"' . ( $is_birthday ? ' data-occasion="birthday"' : '' ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes.

			// On / off.
			echo '<td class="wccc-col-on" data-label="' . esc_attr__( 'On', 'wc-customer-club' ) . '">';
			printf( '<input type="checkbox" name="%1$s[enabled]" value="1" %2$s />', esc_attr( $name ), checked( empty( $row['enabled'] ) ? 0 : 1, 1, false ) );
			echo '</td>';

			// Name.
			echo '<td class="wccc-col-name" data-label="' . esc_attr__( 'Occasion', 'wc-customer-club' ) . '">';
			printf( '<input type="hidden" name="%1$s[id]" value="%2$s" />', esc_attr( $name ), esc_attr( $is_new ? '' : ( isset( $row['id'] ) ? (string) $row['id'] : '' ) ) );
			if ( $is_birthday ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '[type]" value="' . esc_attr( WCCC_Occasions::TYPE_BIRTHDAY ) . '" />';
				echo '<strong>' . esc_html__( 'Birthday', 'wc-customer-club' ) . '</strong>';
				echo '<p class="description">' . esc_html__( 'Sent on each customer\'s own date of birth.', 'wc-customer-club' ) . '</p>';
			} else {
				if ( $is_new ) {
					echo '<p class="description">' . esc_html__( 'New occasion', 'wc-customer-club' ) . '</p>';
				}
				printf(
					'<input type="text" class="regular-text" name="%1$s[name]" value="%2$s" maxlength="60" placeholder="%3$s" />',
					esc_attr( $name ),
					esc_attr( isset( $row['name'] ) ? (string) $row['name'] : '' ),
					esc_attr__( 'For example: Women\'s Day', 'wc-customer-club' )
				);
			}
			echo '</td>';

			// Date type.
			echo '<td class="wccc-col-type" data-label="' . esc_attr__( 'Date type', 'wc-customer-club' ) . '">';
			if ( $is_birthday ) {
				echo '—';
			} else {
				printf( '<select name="%1$s[type]" class="wccc-type">', esc_attr( $name ) );
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( WCCC_Occasions::TYPE_FIXED ), selected( $type, WCCC_Occasions::TYPE_FIXED, false ), esc_html__( 'Fixed date, every year', 'wc-customer-club' ) );
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( WCCC_Occasions::TYPE_YEARLY ), selected( $type, WCCC_Occasions::TYPE_YEARLY, false ), esc_html__( 'A date of one year only (enter it again each year)', 'wc-customer-club' ) );
				echo '</select>';
			}
			echo '</td>';

			// Date.
			echo '<td class="wccc-col-date" data-label="' . esc_attr__( 'Date', 'wc-customer-club' ) . '">';
			if ( $is_birthday ) {
				echo esc_html__( 'Each customer\'s own date of birth', 'wc-customer-club' );
			} else {
				printf(
					'<span class="wccc-year-wrap"%1$s><select name="%2$s[year]" class="wccc-year" aria-label="%3$s">%4$s</select></span>',
					( WCCC_Occasions::TYPE_YEARLY === $type ) ? '' : ' hidden',
					esc_attr( $name ),
					esc_attr__( 'Year', 'wc-customer-club' ),
					$this->number_options( $years, $row_year ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with escaping.
				);
				printf( '<select name="%1$s[month]" aria-label="%2$s">%3$s</select>', esc_attr( $name ), esc_attr__( 'Month', 'wc-customer-club' ), $this->month_options( isset( $row['month'] ) ? (int) $row['month'] : 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				printf( '<select name="%1$s[day]" aria-label="%2$s">%3$s</select>', esc_attr( $name ), esc_attr__( 'Day', 'wc-customer-club' ), $this->number_options( range( 1, 31 ), isset( $row['day'] ) ? (int) $row['day'] : 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				if ( $past ) {
					echo '<p class="description wccc-past">' . esc_html__( 'This date belongs to a past year. Enter the new date as a new row.', 'wc-customer-club' ) . '</p>';
				}
			}
			echo '</td>';

			// Text.
			echo '<td class="wccc-col-message" data-label="' . esc_attr__( 'SMS text', 'wc-customer-club' ) . '">';
			printf(
				'<textarea name="%1$s[message]" rows="3" class="large-text wccc-tmpl" data-key="occasion">%2$s</textarea>',
				esc_attr( $name ),
				esc_textarea( isset( $row['message'] ) ? (string) $row['message'] : '' )
			);
			echo '<div class="wccc-tmpl-tools">';
			foreach ( WCCC_Occasions::message_variables() as $variable ) {
				printf( '<button type="button" class="button wccc-var" data-var="%1$s">{%1$s}</button>', esc_attr( $variable ) );
			}
			echo '<span class="wccc-count"></span></div>';
			echo '<div class="wccc-preview-wrap"><strong>' . esc_html__( 'Preview:', 'wc-customer-club' ) . '</strong> <span class="wccc-preview"></span></div>';
			echo '</td>';

			// Delete.
			echo '<td class="wccc-col-delete" data-label="' . esc_attr__( 'Delete', 'wc-customer-club' ) . '">';
			if ( $is_birthday || $is_new ) {
				echo '—';
			} else {
				printf( '<label><input type="checkbox" name="%1$s[delete]" value="1" /> %2$s</label>', esc_attr( $name ), esc_html__( 'Delete', 'wc-customer-club' ) );
			}
			echo '</td>';

			echo '</tr>';
		}

		/**
		 * Options of a numeric drop-down (Persian digits in the labels).
		 *
		 * @param int[] $values   Option values.
		 * @param int   $selected Selected value.
		 * @return string HTML
		 */
		private function number_options( array $values, $selected ) {
			$values = array_values( array_unique( array_map( 'intval', $values ) ) );
			sort( $values );
			$html = '';
			foreach ( $values as $value ) {
				$html .= sprintf( '<option value="%1$d"%2$s>%3$s</option>', $value, selected( (int) $selected, $value, false ), esc_html( WCCC_Format::persian_digits( $value ) ) );
			}
			return $html;
		}

		/**
		 * Options of the month drop-down.
		 *
		 * @param int $selected Selected month.
		 * @return string HTML
		 */
		private function month_options( $selected ) {
			$html = '';
			foreach ( WCCC_Occasions::month_names() as $number => $name ) {
				$html .= sprintf( '<option value="%1$d"%2$s>%3$s</option>', $number, selected( (int) $selected, $number, false ), esc_html( $name ) );
			}
			return $html;
		}

		/**
		 * Handle "Run the daily job now".
		 */
		public function run_occasions() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wc-customer-club' ) );
			}
			check_admin_referer( self::NONCE_RUN );
			$back = $this->tab_url( 'occasions' );

			$plugin    = WCCC_Plugin::instance();
			$occasions = $plugin ? $plugin->module( 'occasions' ) : null;
			$result    = $occasions ? $occasions->run() : new WP_Error( 'wccc_unavailable', __( 'The occasions module is not available.', 'wc-customer-club' ) );

			if ( is_wp_error( $result ) ) {
				$this->flash( 'error', array( $result->get_error_message() ) );
			} else {
				$this->flash(
					'success',
					array(
						sprintf(
							/* translators: number of reserved messages */
							_n( 'The daily job ran and reserved %s occasion message. It is delivered in the background within a few minutes.', 'The daily job ran and reserved %s occasion messages. They are delivered in the background within a few minutes.', (int) $result, 'wc-customer-club' ),
							number_format_i18n( (int) $result )
						),
					)
				);
			}
			wp_safe_redirect( $back );
			exit;
		}

		/* ---------------------------------------------------------------------
		 * Reports tab
		 * ------------------------------------------------------------------- */

		/**
		 * URL of the reports tab with a status filter and a page number.
		 *
		 * @param string   $status Status filter.
		 * @param int|string $paged Page number ("%#%" for paginate_links()).
		 * @return string
		 */
		private function reports_url( $status = '', $paged = 1 ) {
			$args = array();
			if ( '' !== $status ) {
				$args['status'] = $status;
			}
			if ( ! is_int( $paged ) || $paged > 1 ) {
				$args['paged'] = $paged;
			}
			return $this->tab_url( 'reports', $args );
		}

		/**
		 * Reports tab: referrals and the SMS log.
		 */
		private function render_reports() {
			if ( ! self::tables_ready() ) {
				$this->tables_missing_notice();
				return;
			}

			$statuses  = WCCC_Referrals::statuses();
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
			$status    = isset( $_GET['status'] ) && is_string( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
			$status    = isset( $statuses[ $status ] ) ? $status : '';
			$paged     = max( 1, $this->query_int( 'paged', 1 ) );
			$data      = $this->referrals_page( $status, $paged );
			$paged     = min( $paged, $data['pages'] );

			echo '<h2 id="wccc-referrals" class="wccc-h2">' . esc_html__( 'Referrals', 'wc-customer-club' ) . '</h2>';

			$this->render_admin_referrer_form();

			$links = array();
			$links[] = $this->status_link( '', __( 'All', 'wc-customer-club' ), $data['total'], $status );
			foreach ( $statuses as $key => $label ) {
				$links[] = $this->status_link( $key, $label, isset( $data['counts'][ $key ] ) ? (int) $data['counts'][ $key ]->n : 0, $status );
			}
			echo '<ul class="subsubsub">' . implode( ' | ', $links ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with escaping.

			$this->pagination( $this->reports_url( $status, '%#%' ), $paged, $data['pages'], '#wccc-referrals' );

			echo '<div class="wccc-table-scroll">';
			echo '<table class="wp-list-table widefat fixed striped wccc-report-table"><thead><tr>';
			$columns = array(
				__( 'No.', 'wc-customer-club' ),
				__( 'Referrer', 'wc-customer-club' ),
				__( 'Invited friend', 'wc-customer-club' ),
				__( 'Status', 'wc-customer-club' ),
				__( 'Reward', 'wc-customer-club' ),
				__( 'Recorded', 'wc-customer-club' ),
				__( 'Action', 'wc-customer-club' ),
			);
			foreach ( $columns as $column ) {
				echo '<th scope="col">' . esc_html( $column ) . '</th>';
			}
			echo '</tr></thead><tbody>';

			if ( ! $data['rows'] ) {
				echo '<tr class="no-items"><td colspan="' . count( $columns ) . '">' . esc_html__( 'No referrals have been recorded yet.', 'wc-customer-club' ) . '</td></tr>';
			}
			foreach ( $data['rows'] as $referral ) {
				$this->referral_row( $referral, $statuses, $status, $paged );
			}

			echo '</tbody></table></div>';
			$this->pagination( $this->reports_url( $status, '%#%' ), $paged, $data['pages'], '#wccc-referrals' );

			$this->render_sms_log();
		}

		/**
		 * One page of referrals.
		 *
		 * @param string $status Status filter.
		 * @param int    $paged  Page number.
		 * @return array
		 */
		private function referrals_page( $status, $paged ) {
			global $wpdb;

			$table = WCCC_Install::referrals_table();
			$args  = array();
			$from  = ' FROM ' . $table;
			if ( '' !== $status ) {
				$from   .= ' WHERE status = %s';
				$args[] = $status;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table; values are prepared.
			$total  = $args ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*)' . $from, $args ) ) : (int) $wpdb->get_var( 'SELECT COUNT(*)' . $from );
			$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT *' . $from . ' ORDER BY id DESC LIMIT %d OFFSET %d', array_merge( $args, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) ) ) );
			$counts = $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . $table . ' GROUP BY status', OBJECT_K );
			// phpcs:enable

			return array(
				'rows'   => is_array( $rows ) ? $rows : array(),
				'total'  => $total,
				'counts' => is_array( $counts ) ? $counts : array(),
				'pages'  => max( 1, (int) ceil( $total / self::PER_PAGE ) ),
			);
		}

		/**
		 * One entry of the status filter above the referrals table.
		 *
		 * @param string $key     Status key (empty = all).
		 * @param string $label   Label.
		 * @param int    $count   Number of rows.
		 * @param string $current Active filter.
		 * @return string HTML
		 */
		private function status_link( $key, $label, $count, $current ) {
			$text = sprintf( '%s <span class="count">(%s)</span>', esc_html( $label ), esc_html( WCCC_Format::persian_digits( number_format_i18n( $count ) ) ) );
			if ( $key === $current ) {
				return '<a href="' . esc_url( $this->reports_url( $key, 1 ) ) . '" class="current" aria-current="page">' . $text . '</a>';
			}
			return '<a href="' . esc_url( $this->reports_url( $key, 1 ) ) . '">' . $text . '</a>';
		}

		/**
		 * One referral row.
		 *
		 * @param object $referral  Row.
		 * @param array  $statuses  Status labels.
		 * @param string $status    Active filter.
		 * @param int    $paged     Current page.
		 */
		private function referral_row( $referral, array $statuses, $status, $paged ) {
			$referrer_id = (int) $referral->referrer_id;
			$invitee_id  = (int) $referral->invitee_id;
			$referrer    = get_userdata( $referrer_id );
			$invitee     = get_userdata( $invitee_id );
			$label       = isset( $statuses[ $referral->status ] ) ? $statuses[ $referral->status ] : $referral->status;

			echo '<tr>';
			echo '<td>' . esc_html( WCCC_Format::persian_digits( (string) $referral->id ) ) . '</td>';
			echo '<td>' . $this->user_cell( $referrer, $referrer_id ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . $this->user_cell( $invitee, $invitee_id ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td><span class="wccc-status wccc-status-' . esc_attr( $referral->status ) . '">' . esc_html( $label ) . '</span>';
			if ( '' !== (string) $referral->notes ) {
				echo '<br /><small>' . esc_html( $referral->notes ) . '</small>';
			}
			echo '</td>';

			echo '<td>';
			printf( esc_html__( 'Referrer: %s', 'wc-customer-club' ), esc_html( $this->reward_text( $referral->referrer_paid, $referral->referrer_amount ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both parts are escaped.
			echo '<br />';
			printf( esc_html__( 'Friend: %s', 'wc-customer-club' ), esc_html( $this->reward_text( $referral->invitee_paid, $referral->invitee_amount ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</td>';

			echo '<td>' . esc_html( $this->format_date( $referral->created_at ) );
			if ( (int) $referral->order_id ) {
				echo '<br />' . $this->order_link( (int) $referral->order_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			if ( WCCC_Referrals::STATUS_PAID === $referral->status && $referral->paid_at ) {
				echo '<br /><small>' . esc_html( sprintf( __( 'Paid: %s', 'wc-customer-club' ), $this->format_date( $referral->paid_at ) ) ) . '</small>';
			}
			echo '</td>';

			echo '<td>';
			if ( in_array( $referral->status, array( WCCC_Referrals::STATUS_PENDING, WCCC_Referrals::STATUS_PAID ), true ) ) {
				$url = wp_nonce_url(
					add_query_arg(
						array(
							'action'           => 'wccc_cancel_referral',
							'referral'         => (int) $referral->id,
							'_wp_http_referer' => $this->reports_url( $status, $paged ),
						),
						admin_url( 'admin-post.php' )
					),
					self::NONCE_CANCEL . '_' . (int) $referral->id
				);
				echo '<a href="' . $url . '" class="wccc-cancel">' . esc_html__( 'Cancel the referral', 'wc-customer-club' ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_url() returns an escaped URL.
			} else {
				echo '—';
			}
			echo '</td>';
			echo '</tr>';
		}

		/**
		 * Amount with its payment state.
		 *
		 * @param mixed $paid   1 when the money was credited.
		 * @param mixed $amount Amount.
		 * @return string Plain text.
		 */
		private function reward_text( $paid, $amount ) {
			$amount = (float) $amount;
			if ( $amount <= 0 ) {
				return '—';
			}
			$price = WCCC_Format::price( $amount );
			return (int) $paid ? $price : sprintf( __( '%s (not paid)', 'wc-customer-club' ), $price );
		}

		/**
		 * Name and link of a user in a report cell.
		 *
		 * @param \WP_User|false $user    User.
		 * @param int            $user_id User id (shown when the account was deleted).
		 * @return string HTML
		 */
		private function user_cell( $user, $user_id ) {
			if ( ! $user ) {
				return '<span class="wccc-deleted">' . esc_html( sprintf( __( 'Deleted account (#%s)', 'wc-customer-club' ), WCCC_Format::persian_digits( (string) $user_id ) ) ) . '</span>';
			}
			$label = $this->user_label( $user );
			$link  = get_edit_user_link( $user->ID );
			$html  = $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
			return $html . '<br /><small>' . esc_html( '#' . WCCC_Format::persian_digits( (string) $user->ID ) ) . '</small>';
		}

		/**
		 * Name to show for a user in the admin panel: never a raw mobile number or e-mail address.
		 *
		 * @param \WP_User $user User.
		 * @return string Plain text.
		 */
		private function user_label( $user ) {
			$name = WCCC_Format::display_name( $user );
			if ( '' !== $name ) {
				return $name;
			}
			$login  = (string) $user->user_login;
			$mobile = WCCC_Format::normalize_mobile( $login );
			if ( '' !== $mobile ) {
				return WCCC_Format::mask_mobile( $mobile );
			}
			return '' !== $login ? $login : (string) $user->display_name;
		}

		/**
		 * Link to an order in the admin panel (works with HPOS and the legacy tables).
		 *
		 * @param int $order_id Order id.
		 * @return string HTML
		 */
		private function order_link( $order_id ) {
			$text  = sprintf( __( 'Order #%s', 'wc-customer-club' ), WCCC_Format::persian_digits( (string) $order_id ) );
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
			if ( ! $order ) {
				return esc_html( $text );
			}
			// WC_Order::get_edit_order_url() (includes/class-wc-order.php).
			$url = method_exists( $order, 'get_edit_order_url' ) ? $order->get_edit_order_url() : '';
			return $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>' : esc_html( $text );
		}

		/**
		 * Pagination links.
		 *
		 * @param string $base    URL containing "%#%".
		 * @param int    $paged   Current page.
		 * @param int    $pages   Number of pages.
		 * @param string $anchor  Fragment added to the links.
		 */
		private function pagination( $base, $paged, $pages, $anchor ) {
			if ( $pages < 2 ) {
				return;
			}
			$links = paginate_links(
				array(
					'base'         => $base,
					'total'        => $pages,
					'current'      => $paged,
					'add_fragment' => $anchor,
				)
			);
			if ( $links ) {
				echo '<div class="tablenav wccc-tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
			}
		}

		/**
		 * The SMS log.
		 */
		private function render_sms_log() {
			global $wpdb;

			$paged  = max( 1, $this->query_int( 'log_page', 1 ) );
			$table  = WCCC_Install::sms_log_table();

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table; values are prepared.
			$total = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $table );
			$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
			$paged = min( $paged, $pages );
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $table . ' ORDER BY id DESC LIMIT %d OFFSET %d', self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) );
			// phpcs:enable

			echo '<h2 id="wccc-sms-log" class="wccc-h2">' . esc_html__( 'SMS log', 'wc-customer-club' ) . '</h2>';
			echo '<p class="description">' . esc_html__( 'Every message of the last 30 days that was queued, sent, failed or skipped. Older rows are deleted automatically once a day.', 'wc-customer-club' ) . '</p>';

			$this->pagination( $this->tab_url( 'reports', array( 'log_page' => '%#%' ) ), $paged, $pages, '#wccc-sms-log' );

			echo '<div class="wccc-table-scroll">';
			echo '<table class="wp-list-table widefat fixed striped wccc-report-table"><thead><tr>';
			$columns = array(
				__( 'Date', 'wc-customer-club' ),
				__( 'Recipient', 'wc-customer-club' ),
				__( 'Message type', 'wc-customer-club' ),
				__( 'Status', 'wc-customer-club' ),
				__( 'Message', 'wc-customer-club' ),
			);
			foreach ( $columns as $column ) {
				echo '<th scope="col">' . esc_html( $column ) . '</th>';
			}
			echo '</tr></thead><tbody>';

			if ( ! is_array( $rows ) || ! $rows ) {
				echo '<tr class="no-items"><td colspan="' . count( $columns ) . '">' . esc_html__( 'No message has been sent yet.', 'wc-customer-club' ) . '</td></tr>';
			}

			$statuses = $this->sms_statuses();
			foreach ( (array) $rows as $row ) {
				$user    = (int) $row->user_id ? get_userdata( (int) $row->user_id ) : false;
				$message = (string) $row->message;
				$short   = ( function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 90, 'UTF-8' ) : substr( $message, 0, 90 ) );
				$detail  = ( 'failed' === $row->status || 'skipped' === $row->status ) ? (string) $row->error : '';
				$state   = isset( $statuses[ $row->status ] ) ? $statuses[ $row->status ] : $row->status;

				echo '<tr>';
				echo '<td>' . esc_html( $this->format_date( $row->created_at ) ) . '</td>';
				echo '<td>' . esc_html( WCCC_Format::mask_mobile( (string) $row->mobile ) );
				if ( $user ) {
					echo '<br /><small>' . esc_html( $this->user_label( $user ) ) . '</small>';
				} elseif ( $row->user_id ) {
					echo '<br /><small>' . esc_html( sprintf( __( 'Deleted account (#%s)', 'wc-customer-club' ), WCCC_Format::persian_digits( (string) $row->user_id ) ) ) . '</small>';
				}
				echo '</td>';
				echo '<td>' . esc_html( $this->sms_label( $row ) );
				if ( (float) $row->amount > 0 ) {
					echo '<br /><small>' . esc_html( WCCC_Format::price( $row->amount, (string) $row->currency ) ) . '</small>';
				}
				echo '</td>';
				echo '<td><span class="wccc-status wccc-log-' . esc_attr( $row->status ) . '">' . esc_html( $state ) . '</span></td>';
				echo '<td class="wccc-log-message">';
				if ( '' !== $message ) {
					echo '<span title="' . esc_attr( $message ) . '">' . esc_html( $short ) . '</span>';
				} else {
					echo '—';
				}
				if ( '' !== $detail ) {
					echo '<br /><small>' . esc_html( $detail ) . '</small>';
				}
				echo '</td>';
				echo '</tr>';
			}

			echo '</tbody></table></div>';
			$this->pagination( $this->tab_url( 'reports', array( 'log_page' => '%#%' ) ), $paged, $pages, '#wccc-sms-log' );
		}

		/**
		 * Status labels of a log row.
		 *
		 * @return array<string, string>
		 */
		private function sms_statuses() {
			return array(
				'queued'  => __( 'Queued', 'wc-customer-club' ),
				'sent'    => __( 'Sent', 'wc-customer-club' ),
				'failed'  => __( 'Failed', 'wc-customer-club' ),
				'skipped' => __( 'Skipped', 'wc-customer-club' ),
			);
		}

		/**
		 * Readable type of a logged message.
		 *
		 * @param object $row Log row.
		 * @return string Plain text.
		 */
		private function sms_label( $row ) {
			$labels = WCCC_Settings::template_labels();
			$key    = (string) $row->template;

			if ( isset( $labels[ $key ] ) ) {
				return $labels[ $key ];
			}
			if ( WCCC_Occasions::BIRTHDAY_ID === $key ) {
				return __( 'Birthday SMS', 'wc-customer-club' );
			}
			foreach ( WCCC_Occasions::rows() as $occasion ) {
				if ( isset( $occasion['id'] ) && $occasion['id'] === $key ) {
					return WCCC_Occasions::row_name( $occasion );
				}
			}
			return __( 'Message', 'wc-customer-club' );
		}

		/* ---------------------------------------------------------------------
		 * Cancel a referral
		 * ------------------------------------------------------------------- */

		/**
		 * Cancel a referral from the reports page (with a confirmation step).
		 */
		public function cancel_referral() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wc-customer-club' ) );
			}

			// phpcs:ignore WordPress.Security.NonceVerification -- the nonce is verified right below, bound to this id.
			$id = isset( $_REQUEST['referral'] ) && is_string( $_REQUEST['referral'] ) ? absint( $_REQUEST['referral'] ) : 0;
			check_admin_referer( self::NONCE_CANCEL . '_' . $id, '_wpnonce' );

			$back     = $this->back_url( $this->tab_url( 'reports' ) );
			$plugin   = WCCC_Plugin::instance();
			$rewards  = $plugin ? $plugin->module( 'rewards' ) : null;
			$referral = $rewards ? $rewards->get( $id ) : null;

			// First visit: show the question. Second visit (POST with "confirm"): do it.
			// phpcs:ignore WordPress.Security.NonceVerification -- verified above.
			if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || empty( $_POST['confirm'] ) ) {
				if ( ! $referral ) {
					$this->flash( 'error', array( __( 'The referral was not found.', 'wc-customer-club' ) ) );
					wp_safe_redirect( $back );
					exit;
				}
				$this->cancel_confirmation( $referral, $back );
			}

			if ( ! $referral || ! $rewards ) {
				$this->flash( 'error', array( __( 'The referral was not found.', 'wc-customer-club' ) ) );
			} elseif ( WCCC_Referrals::STATUS_PAID === $referral->status && ! WCCC_Deps::wallet() ) {
				$this->flash( 'error', array( __( 'The rewards were already paid, but the wallet plugin (TeraWallet) is not active, so they cannot be taken back right now. Activate it and try again.', 'wc-customer-club' ) ) );
			} else {
				$result = $rewards->admin_cancel( $id );
				if ( true === $result ) {
					$this->flash( 'success', array( __( 'The referral was cancelled.', 'wc-customer-club' ) ) );
				} else {
					$this->flash( 'error', array( is_wp_error( $result ) ? $result->get_error_message() : __( 'The referral could not be cancelled.', 'wc-customer-club' ) ) );
				}
			}

			wp_safe_redirect( $back );
			exit;
		}

		/**
		 * The "correct a referrer" form on the reports tab. The customer can never
		 * change a recorded referrer; this is the store's tool for special cases
		 * (a mistyped code, a lost cookie reported too late, and so on).
		 */
		private function render_admin_referrer_form() {
			$referrals = WCCC_Plugin::instance()->module( 'referrals' );
			if ( ! $referrals ) {
				return;
			}

			echo '<div class="wccc-box wccc-admin-referrer">';
			echo '<h3>' . esc_html__( 'Correct a referrer (special cases)', 'wc-customer-club' ) . '</h3>';
			echo '<p class="description">' . esc_html__( 'Customers can enter a referrer only once, before their first order, and it can never be changed on their side. Use this form only for special cases: a mistyped code, a lost cookie, a wrong entry. Everything is recorded in the referral row.', 'wc-customer-club' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wccc-referrer-form">';
			wp_nonce_field( self::NONCE_SET_REF );
			echo '<input type="hidden" name="action" value="wccc_admin_set_referrer" />';
			echo '<p class="wccc-link-row">';
			echo '<label for="wccc-admin-invitee">' . esc_html__( 'Invited friend (user id or e-mail):', 'wc-customer-club' ) . '</label> ';
			echo '<input type="text" id="wccc-admin-invitee" name="invitee" class="regular-text" autocomplete="off" /> ';
			echo '<label for="wccc-admin-code">' . esc_html__( 'Referrer (user id, e-mail or referral code):', 'wc-customer-club' ) . '</label> ';
			echo '<input type="text" id="wccc-admin-code" name="referrer" class="regular-text" autocomplete="off" /> ';
			submit_button( __( 'Save correction', 'wc-customer-club' ), 'secondary', 'submit', false );
			echo '</p>';
			echo '</form></div>';
		}

		/**
		 * Handle the "correct a referrer" form.
		 */
		public function admin_set_referrer() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wc-customer-club' ) );
			}
			check_admin_referer( self::NONCE_SET_REF, '_wpnonce' );
			$back = $this->back_url( $this->tab_url( 'reports' ) );

			// phpcs:ignore WordPress.Security.NonceVerification -- verified above.
			$invitee_raw = isset( $_POST['invitee'] ) && is_string( $_POST['invitee'] ) ? trim( wp_unslash( $_POST['invitee'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification -- verified above.
			$referrer_raw = isset( $_POST['referrer'] ) && is_string( $_POST['referrer'] ) ? trim( wp_unslash( $_POST['referrer'] ) ) : '';

			$fail = function ( $message ) use ( $back ) {
				$this->flash( 'error', array( $message ) );
				wp_safe_redirect( $back );
				exit;
			};

			$invitee_id  = $this->resolve_user( $invitee_raw );
			$referrer_id = $this->resolve_user( $referrer_raw, true );
			if ( ! $invitee_id ) {
				$fail( __( 'No account was found for the invited friend. Enter a user id, an e-mail address or a referral code.', 'wc-customer-club' ) );
			}
			if ( ! $referrer_id ) {
				$fail( __( 'No account was found for the referrer. Enter a user id, an e-mail address or a referral code.', 'wc-customer-club' ) );
			}

			$existing = WCCC_Referrals::get_referral_by_invitee( $invitee_id );
			$result   = self::admin_write_referrer( $invitee_id, $referrer_id );

			if ( is_wp_error( $result ) ) {
				$fail( $result->get_error_message() );
			}

			$referrer = get_userdata( $referrer_id );
			$invitee  = get_userdata( $invitee_id );
			if ( $existing ) {
				$this->flash(
					'success',
					array(
						sprintf(
							/* translators: 1: invited friend, 2: new referrer */
							__( 'Corrected: the referrer of "%1$s" is now "%2$s". The old referral row was closed and the reward history stays untouched.', 'wc-customer-club' ),
							$invitee ? $this->user_label( $invitee ) : '#' . WCCC_Format::persian_digits( (string) $invitee_id ),
							$referrer ? $this->user_label( $referrer ) : '#' . WCCC_Format::persian_digits( (string) $referrer_id )
						)
					)
				);
			} else {
				$this->flash(
					'success',
					array(
						sprintf(
							/* translators: 1: invited friend, 2: referrer */
							__( 'Recorded: the referrer of "%1$s" is now "%2$s".', 'wc-customer-club' ),
							$invitee ? $this->user_label( $invitee ) : '#' . WCCC_Format::persian_digits( (string) $invitee_id ),
							$referrer ? $this->user_label( $referrer ) : '#' . WCCC_Format::persian_digits( (string) $referrer_id )
						)
					)
				);
			}
			wp_safe_redirect( $back );
			exit;
		}

		/**
		 * Resolve a user id, e-mail address, username or referral code to a user id.
		 *
		 * @param string $raw         Raw input.
		 * @param bool   $accept_code Also accept an 8-character referral code.
		 * @return int 0 when unknown.
		 */
		private function resolve_user( $raw, $accept_code = false ) {
			$raw = trim( (string) $raw );
			if ( '' === $raw ) {
				return 0;
			}
			if ( ctype_digit( $raw ) ) {
				$user = get_userdata( absint( $raw ) );
				return $user ? (int) $user->ID : 0;
			}
			$user = get_user_by( 'email', $raw );
			if ( $user ) {
				return (int) $user->ID;
			}
			if ( $accept_code ) {
				$code = WCCC_Referrals::sanitize_code( $raw );
				if ( '' !== $code ) {
					return WCCC_Referrals::get_user_id_by_code( $code );
				}
			}
			$user = get_user_by( 'login', $raw );
			return $user ? (int) $user->ID : 0;
		}

		/**
		 * Store or correct the referrer of one invited friend, from the admin panel only.
		 *
		 * The referral table has a unique key on invitee_id ("one row per invited
		 * friend"), so a correction never inserts a second row: an existing open
		 * row is rewritten in place (referrer, source, expiry) and a paid row is
		 * refused. When nothing exists yet, a fresh row is recorded.
		 *
		 * @param int $invitee_id  Invited friend.
		 * @param int $referrer_id Referrer.
		 * @return true|WP_Error
		 */
		public static function admin_write_referrer( $invitee_id, $referrer_id ) {
			global $wpdb;

			$invitee_id  = absint( $invitee_id );
			$referrer_id = absint( $referrer_id );
			if ( ! $invitee_id || ! $referrer_id || ! get_userdata( $invitee_id ) || ! get_userdata( $referrer_id ) ) {
				return new WP_Error( 'wccc_user_missing', __( 'The user account could not be found.', 'wc-customer-club' ) );
			}
			if ( $invitee_id === $referrer_id ) {
				return new WP_Error( 'wccc_self_referral', __( 'You cannot introduce yourself.', 'wc-customer-club' ) );
			}

			$existing = WCCC_Referrals::get_referral_by_invitee( $invitee_id );
			if ( $existing && (int) $existing->referrer_id === $referrer_id ) {
				return true; // Nothing to change.
			}
			if ( $existing && in_array( $existing->status, array( WCCC_Referrals::STATUS_PAID, WCCC_Referrals::STATUS_REVERSED ), true ) ) {
				return new WP_Error( 'wccc_already_paid', __( 'The reward of this referral was already paid (or taken back), so the referrer can no longer be corrected. Cancel the referral first if that is really what you want.', 'wc-customer-club' ) );
			}

			if ( $existing ) {
				// Rewrite the open row in place: same invitee, new referrer, full validity.
				$expires = gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) + (int) WCCC_Settings::get( 'referrals', 'expire_days' ) * DAY_IN_SECONDS );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
				$updated = $wpdb->update(
					WCCC_Install::referrals_table(),
					array(
						'referrer_id' => $referrer_id,
						'source'      => 'admin',
						'status'      => WCCC_Referrals::STATUS_PENDING,
						'expires_at'  => $expires,
						'notes'       => __( 'Referrer corrected by the store.', 'wc-customer-club' ),
					),
					array( 'id' => (int) $existing->id ),
					array( '%d', '%s', '%s', '%s', '%s' ),
					array( '%d' )
				);
				if ( false === $updated ) {
					return new WP_Error( 'wccc_not_saved', __( 'The referral could not be saved. Please try again later.', 'wc-customer-club' ) );
				}
				update_user_meta( $invitee_id, WCCC_Referrals::REFERRER_META, $referrer_id );
				WCCC_Referrals::log(
					sprintf(
						'Referrer of user #%1$d corrected by the store: #%2$d -> #%3$d (row #%4$d rewritten).',
						$invitee_id,
						(int) $existing->referrer_id,
						$referrer_id,
						(int) $existing->id
					)
				);
				return true;
			}

			$result = WCCC_Referrals::create( $referrer_id, $invitee_id, 'admin' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			WCCC_Referrals::log( sprintf( 'Referrer of user #%1$d recorded by the store: #%2$d.', $invitee_id, $referrer_id ) );
			return true;
		}

		/**
		 * The "are you sure?" page of the cancel action.
		 *
		 * @param object $referral Referral row.
		 * @param string $back     Validated address to return to.
		 */
		private function cancel_confirmation( $referral, $back ) {
			$statuses = WCCC_Referrals::statuses();
			$label    = isset( $statuses[ $referral->status ] ) ? $statuses[ $referral->status ] : $referral->status;
			$referrer = get_userdata( (int) $referral->referrer_id );
			$invitee  = get_userdata( (int) $referral->invitee_id );
			$paid     = ( WCCC_Referrals::STATUS_PAID === $referral->status );
			$id       = (int) $referral->id;

			$html  = '<div class="wccc-confirm">';
			$html .= '<p>' . sprintf(
				/* translators: 1: referrer, 2: invited friend, 3: status */
				esc_html__( 'Do you really want to cancel the referral from "%1$s" to "%2$s"? Its status is "%3$s".', 'wc-customer-club' ),
				esc_html( $referrer ? $this->user_label( $referrer ) : sprintf( __( 'Deleted account (#%s)', 'wc-customer-club' ), WCCC_Format::persian_digits( (string) $referral->referrer_id ) ) ),
				esc_html( $invitee ? $this->user_label( $invitee ) : sprintf( __( 'Deleted account (#%s)', 'wc-customer-club' ), WCCC_Format::persian_digits( (string) $referral->invitee_id ) ) ),
				esc_html( $label )
			) . '</p>';
			$html .= '<p>' . ( $paid ? esc_html__( 'The rewards were already paid. Cancelling takes them back from both wallets, as far as the balances allow.', 'wc-customer-club' ) : esc_html__( 'No reward has been paid yet. Cancelling only closes the referral.', 'wc-customer-club' ) ) . '</p>';

			$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$html .= wp_nonce_field( self::NONCE_CANCEL . '_' . $id, '_wpnonce', true, false );
			$html .= '<input type="hidden" name="action" value="wccc_cancel_referral" />';
			$html .= '<input type="hidden" name="referral" value="' . $id . '" />';
			$html .= '<input type="hidden" name="confirm" value="1" />';
			$html .= '<input type="hidden" name="_wp_http_referer" value="' . esc_url( $back ) . '" />';
			$html .= '<p><button type="submit" class="button button-primary wccc-button-danger">' . esc_html__( 'Yes, cancel it', 'wc-customer-club' ) . '</button> ';
			$html .= '<a class="button" href="' . esc_url( $back ) . '">' . esc_html__( 'No, go back', 'wc-customer-club' ) . '</a></p>';
			$html .= '</form></div>';

			wp_die( wp_kses_post( $html ), esc_html__( 'Cancel the referral', 'wc-customer-club' ), array( 'response' => 200 ) );
		}

		/**
		 * Where to return after an action: only an address on this site's own admin area
		 * that belongs to this plugin's page; anything else falls back to the given URL.
		 *
		 * @param string $fallback Fallback URL.
		 * @return string
		 */
		private function back_url( $fallback ) {
			// phpcs:ignore WordPress.Security.NonceVerification -- only the redirect target is validated here; the nonce was verified before.
			$referer = isset( $_REQUEST['_wp_http_referer'] ) && is_string( $_REQUEST['_wp_http_referer'] ) ? wp_unslash( $_REQUEST['_wp_http_referer'] ) : '';
			if ( '' === $referer ) {
				return $fallback;
			}

			$parts = wp_parse_url( $referer );
			$admin = wp_parse_url( admin_url() );
			$query = array();
			if ( is_array( $parts ) && isset( $parts['query'] ) ) {
				wp_parse_str( $parts['query'], $query );
			}

			if (
				! is_array( $parts ) || ! is_array( $admin )
				|| empty( $parts['scheme'] ) || empty( $admin['scheme'] ) || $parts['scheme'] !== $admin['scheme']
				|| empty( $parts['host'] ) || empty( $admin['host'] ) || $parts['host'] !== $admin['host']
				|| empty( $parts['path'] ) || false === strpos( $parts['path'], '/wp-admin/' )
				|| ! isset( $query['page'] ) || WCCC_Plugin::MENU_SLUG !== $query['page']
			) {
				return $fallback;
			}
			return $referer;
		}

		/* ---------------------------------------------------------------------
		 * General settings tab
		 * ------------------------------------------------------------------- */

		/**
		 * General settings tab.
		 */
		private function render_general() {
			$next = WCCC_Plugin::next_scheduled( WCCC_Plugin::DAILY_HOOK );

			if ( is_int( $next ) ) {
				$this->box( 'info', sprintf( __( 'The daily job is scheduled; its next run is %s (Tehran time). Saving this page schedules it again for the chosen hour.', 'wc-customer-club' ), esc_html( $this->tehran_date_time( $next ) ) ) );
			} elseif ( true === $next ) {
				$this->box( 'info', __( 'The daily job is running right now.', 'wc-customer-club' ) );
			} else {
				$this->box( 'warning', __( 'The daily job is not scheduled at the moment. Saving this page schedules it.', 'wc-customer-club' ) );
			}

			$this->settings_form( WCCC_Settings::GROUP_GENERAL, 'wccc-general' );
		}

		/* ---------------------------------------------------------------------
		 * Dates
		 * ------------------------------------------------------------------- */

		/**
		 * A stored date-time (site time, "Y-m-d H:i:s") as a Jalali date, or unchanged when
		 * the Jalali calendar is not available.
		 *
		 * @param string $mysql Date-time.
		 * @return string
		 */
		private function format_date( $mysql ) {
			$mysql = (string) $mysql;
			$date  = substr( $mysql, 0, 10 );
			$time  = substr( $mysql, 11, 5 );
			$j     = WCCC_Occasions::to_jalali( $date );
			$text  = $j ? sprintf( '%04d/%02d/%02d', $j['year'], $j['month'], $j['day'] ) : $date;
			if ( '' !== $time ) {
				$text .= ' ' . $time;
			}
			return WCCC_Format::persian_digits( $text );
		}

		/**
		 * A Unix timestamp as a Jalali date and time in Tehran.
		 *
		 * @param int $timestamp Unix timestamp.
		 * @return string
		 */
		private function tehran_date_time( $timestamp ) {
			try {
				$local = ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( new DateTimeZone( 'Asia/Tehran' ) );
			} catch ( Exception $e ) {
				return '';
			}
			return $this->format_date( $local->format( 'Y-m-d H:i:s' ) );
		}
	}
}
