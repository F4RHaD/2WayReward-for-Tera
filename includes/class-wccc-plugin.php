<?php
/**
 * Main loader for Customer Club.
 *
 * Boots the plugin, stores the shared module instances and owns the
 * activation / deactivation / upgrade housekeeping. Everything else lives
 * in the module classes under includes/.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Plugin' ) ) {

	/**
	 * Plugin container.
	 */
	final class WCCC_Plugin {

		const VERSION          = '1.1.0';
		// The layout of the two tables. Only a change to the tables needs a new
		// value here; a release that leaves them alone (such as 1.1.0) keeps it.
		const DB_VERSION       = '1.0.0';
		const TEXT_DOMAIN      = 'wc-customer-club';
		const OPTION_REFERRALS = 'wccc_referrals_settings';
		const OPTION_SMS       = 'wccc_sms_settings';
		const OPTION_GENERAL   = 'wccc_general_settings';
		const OPTION_OCCASIONS = 'wccc_occasions';
		const OPTION_SYSTEM    = 'wccc_system';
		const AS_GROUP         = 'wc-customer-club';
		const MENU_SLUG        = 'wc-customer-club';
		const ACCOUNT_ENDPOINT = 'customer-club';
		const DAILY_HOOK       = 'wccc_daily_routine';

		/**
		 * Singleton.
		 *
		 * @var WCCC_Plugin|null
		 */
		private static $instance = null;

		/**
		 * Module instances, keyed by short name.
		 *
		 * @var array<string, object>
		 */
		private $modules = array();

		/**
		 * Register the bootstrap hooks. Called from the main plugin file.
		 *
		 * @param string $file Main plugin file path.
		 */
		public static function boot( $file ) {
			$constants = array(
				'WCCC_VERSION'     => self::VERSION,
				'WCCC_DB_VERSION'  => self::DB_VERSION,
				'WCCC_PLUGIN_FILE' => $file,
				'WCCC_PLUGIN_DIR'  => plugin_dir_path( $file ),
				'WCCC_PLUGIN_URL'  => plugin_dir_url( $file ),
			);
			foreach ( $constants as $name => $value ) {
				if ( ! defined( $name ) ) {
					define( $name, $value );
				}
			}

			// A referral link must never be served from a page cache, otherwise the
			// cookie is never written. This constant is honoured by the common caching plugins.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check for the presence of a public query parameter.
			if ( isset( $_GET['ref'] ) && is_string( $_GET['ref'] ) && '' !== trim( $_GET['ref'] ) ) {
				if ( ! defined( 'DONOTCACHEPAGE' ) ) {
					define( 'DONOTCACHEPAGE', true );
				}
			}

			register_activation_hook( $file, array( __CLASS__, 'activate' ) );
			register_deactivation_hook( $file, array( __CLASS__, 'deactivate' ) );
			add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_hpos' ) );
			add_action( 'plugins_loaded', array( __CLASS__, 'start' ), 20 );
		}

		/**
		 * Load the module classes and start them.
		 */
		public static function start() {
			if ( null !== self::$instance ) {
				return;
			}
			self::$instance = new self();
			self::$instance->includes();
			self::$instance->load_textdomain();

			$plugin =& self::$instance;

			$plugin->modules['settings']   = new WCCC_Settings();
			$plugin->modules['wallet']     = new WCCC_Wallet_Bridge();
			$plugin->modules['sms']        = new WCCC_Sms_Adapter();
			$plugin->modules['referrals']  = new WCCC_Referrals();
			$plugin->modules['rewards']    = new WCCC_Rewards();
			$plugin->modules['wallet_sms'] = new WCCC_Wallet_Sms();
			$plugin->modules['occasions']  = new WCCC_Occasions();
			$plugin->modules['account']    = new WCCC_Account_Page();
			$plugin->modules['admin']      = new WCCC_Admin();

			add_action( 'admin_init', array( $plugin, 'maybe_install' ) );
			add_action( self::DAILY_HOOK, array( $plugin, 'daily_routine' ) );
		}

		/**
		 * Once-a-day housekeeping, run by Action Scheduler: trim the SMS log, expire
		 * referrals, retry interrupted reward payments and send today's occasion SMS.
		 */
		public function daily_routine() {
			// Book the next run first, so an error further down can never break the daily chain.
			$hour = (int) WCCC_Settings::get( 'general', 'occasion_hour' );
			self::schedule_single( WCCC_Occasions::next_run_timestamp( $hour ), self::DAILY_HOOK );

			$sms = $this->module( 'sms' );
			if ( $sms ) {
				$sms->purge_old();
				$sms->fail_stale();
			}

			$rewards = $this->module( 'rewards' );
			if ( $rewards ) {
				$rewards->daily_housekeeping();
			}

			$occasions = $this->module( 'occasions' );
			if ( $occasions ) {
				$occasions->run();
			}
		}

		/**
		 * Include the module files.
		 */
		private function includes() {
			$path = WCCC_PLUGIN_DIR . 'includes/';
			require_once $path . 'class-wccc-deps.php';
			require_once $path . 'class-wccc-install.php';
			require_once $path . 'class-wccc-settings.php';
			require_once $path . 'class-wccc-wallet-bridge.php';
			require_once $path . 'class-wccc-sms-adapter.php';
			require_once $path . 'class-wccc-referrals.php';
			require_once $path . 'class-wccc-rewards.php';
			require_once $path . 'class-wccc-wallet-sms.php';
			require_once $path . 'class-wccc-occasions.php';
			require_once $path . 'class-wccc-account-page.php';
			require_once $path . 'class-wccc-admin.php';
		}

		/**
		 * Plugin container.
		 *
		 * @return WCCC_Plugin
		 */
		public static function instance() {
			return self::$instance;
		}

		/**
		 * Shared module instance.
		 *
		 * @param string $name Short module name (settings, wallet, sms, referrals, ...).
		 * @return object|null
		 */
		public function module( $name ) {
			return isset( $this->modules[ $name ] ) ? $this->modules[ $name ] : null;
		}

		/**
		 * Load translations. The plugin ships a Persian catalogue and falls back to it
		 * when the site language has no catalogue of its own, so the UI is never a
		 * mix of Persian and English.
		 */
		private function load_textdomain() {
			$locale  = sanitize_text_field( determine_locale() );
			$rel     = dirname( plugin_basename( WCCC_PLUGIN_FILE ) ) . '/languages';
			$mofile  = self::TEXT_DOMAIN . '-' . $locale . '.mo';

			if ( file_exists( WP_PLUGIN_DIR . '/' . $rel . '/' . $mofile ) ) {
				load_plugin_textdomain( self::TEXT_DOMAIN, false, $rel );
			} elseif ( file_exists( WCCC_PLUGIN_DIR . 'languages/' . self::TEXT_DOMAIN . '-fa_IR.mo' ) ) {
				load_textdomain( self::TEXT_DOMAIN, WCCC_PLUGIN_DIR . 'languages/' . self::TEXT_DOMAIN . '-fa_IR.mo' );
			}
		}

		/**
		 * Officially declare compatibility with WooCommerce HPOS (custom order tables).
		 */
		public static function declare_hpos() {
			if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WCCC_PLUGIN_FILE, true );
			}
		}

		/**
		 * Activation: create tables and the daily schedule (only when WooCommerce is active).
		 */
		public static function activate() {
			$path = WCCC_PLUGIN_DIR . 'includes/';
			require_once $path . 'class-wccc-deps.php';
			require_once $path . 'class-wccc-install.php';
			require_once $path . 'class-wccc-settings.php';
			require_once $path . 'class-wccc-occasions.php';

			if ( ! WCCC_Deps::woocommerce() ) {
				return;
			}

			self::store_install_result( true );
			update_option( 'woocommerce_queue_flush_rewrite_rules', 'yes' );
			self::ensure_schedule( true );
		}

		/**
		 * Remember whether the tables could be created, in the system option.
		 *
		 * @param bool $reset_schedule Start the daily schedule from scratch as well.
		 */
		private static function store_install_result( $reset_schedule = false ) {
			$system = get_option( self::OPTION_SYSTEM, array() );
			if ( ! is_array( $system ) ) {
				$system = array();
			}
			$created = WCCC_Install::create_tables();
			if ( is_wp_error( $created ) ) {
				// Tried again on the next admin request (see maybe_install()); the admin panel shows the message.
				$system['db_error'] = $created->get_error_message();
			} else {
				$system['db_version'] = self::DB_VERSION;
				unset( $system['db_error'] );
			}
			if ( $reset_schedule ) {
				$system['schedule'] = '';
			}
			update_option( self::OPTION_SYSTEM, $system, false );
		}

		/**
		 * Deactivation keeps all data; only the timed jobs are removed.
		 */
		public static function deactivate() {
			$path = WCCC_PLUGIN_DIR . 'includes/';
			require_once $path . 'class-wccc-deps.php';

			if ( WCCC_Deps::action_scheduler() ) {
				as_unschedule_all_actions( '', array(), self::AS_GROUP );
			} else {
				foreach ( array( self::DAILY_HOOK, 'wccc_occasion_continue', 'wccc_send_wallet_sms', 'wccc_send_occasion_sms', 'wccc_retry_reward', 'wccc_send_first_purchase_sms' ) as $hook ) {
					self::unschedule( $hook );
				}
			}
			update_option( 'woocommerce_queue_flush_rewrite_rules', 'yes' );
		}

		/**
		 * Upgrade housekeeping on admin requests: table version, the daily schedule
		 * and (once per plugin version) a settings health check.
		 */
		public function maybe_install() {
			$system = get_option( self::OPTION_SYSTEM, array() );
			if ( ! is_array( $system ) ) {
				$system = array();
			}
			$upgrade = isset( $system['db_version'] ) && self::DB_VERSION !== $system['db_version'];
			if ( $upgrade || ! isset( $system['db_version'] ) ) {
				// After a failed creation the version stays unset, so it is tried again on every
				// admin request until it works. Only a real upgrade restarts the daily schedule.
				self::store_install_result( $upgrade );
				$system = get_option( self::OPTION_SYSTEM, array() );
				$system = is_array( $system ) ? $system : array();
			}
			// One-time repair after each update: a broken stored value (for example a
			// half-saved settings row) must never reach the customer pages again.
			$checked = isset( $system['settings_checked'] ) ? (string) $system['settings_checked'] : '';
			if ( self::VERSION !== $checked ) {
				self::repair_settings();
				$system['settings_checked'] = self::VERSION;
				update_option( self::OPTION_SYSTEM, $system, false );
			}
			self::ensure_schedule( false, $system );
		}

		/**
		 * Repair the stored settings after an update: re-seed anything that ended
		 * up empty or missing from the defaults. The customer pages then always
		 * show a complete text ("30 days", a status label), never a blank again.
		 */
		private static function repair_settings() {
			if ( ! class_exists( 'WCCC_Settings' ) ) {
				return;
			}
			// Keys that must be a positive whole number; 0 breaks the customer
			// page text exactly like an empty string does ("within 0 days").
			$positive_ints = array( 'referrals' => array( 'expire_days', 'cookie_days' ) );
			foreach ( array( 'referrals', 'sms', 'general' ) as $group ) {
				$name   = WCCC_Settings::option_name( $group );
				$stored = get_option( $name, array() );
				if ( ! is_array( $stored ) ) {
					// A corrupted row is replaced by the defaults wholesale.
					update_option( $name, WCCC_Settings::defaults( $group ), false );
					continue;
				}
				$fixed = false;
				foreach ( WCCC_Settings::defaults( $group ) as $key => $default ) {
					if ( ! array_key_exists( $key, $stored ) ) {
						$stored[ $key ] = $default;
						$fixed          = true;
						continue;
					}
					$value = $stored[ $key ];
					// Empty string in a scalar slot: fall back to the default.
					if ( is_scalar( $default ) && ( '' === $value || null === $value ) ) {
						$stored[ $key ] = $default;
						$fixed          = true;
						continue;
					}
					// A positive-number slot stored as 0 (or junk) repairs the same way.
					if ( in_array( $key, $positive_ints[ $group ] ?? array(), true ) && ( ! is_numeric( $value ) || (int) $value < 1 ) ) {
						$stored[ $key ] = $default;
						$fixed          = true;
					}
				}
				if ( $fixed ) {
					update_option( $name, $stored, false );
				}
			}
			WCCC_Settings::flush();
		}

		/**
		 * Make sure the daily routine is armed for the configured send hour.
		 *
		 * The routine is a chain of one-time actions: each run books the next one
		 * at the next occurrence of the send hour in Tehran time. Unlike a fixed
		 * 24-hour interval this stays correct when the hour is changed or the
		 * clock shifts. As a safety net the chain is re-checked twice a day.
		 *
		 * @param bool  $reset  Re-create the chain now (activation, changed send hour).
		 * @param array $system Already-read value of the system option, optional.
		 */
		public static function ensure_schedule( $reset = false, $system = null ) {
			if ( ! WCCC_Deps::woocommerce() ) {
				return;
			}
			if ( null === $system ) {
				$system = get_option( self::OPTION_SYSTEM, array() );
			}
			if ( ! is_array( $system ) ) {
				$system = array();
			}

			$hour   = (int) WCCC_Settings::get( 'general', 'occasion_hour' );
			$hash   = 'hour:' . $hour . ':v' . self::VERSION;
			$stored = isset( $system['schedule'] ) ? (string) $system['schedule'] : '';

			if ( $reset || $hash !== $stored ) {
				$changed = ( $hash !== $stored );
				self::unschedule( self::DAILY_HOOK );
				// A changed send hour also cancels a follow-up run that may be pending;
				// a plain re-arm leaves it alone, so today's remaining messages still go out.
				if ( $changed ) {
					self::unschedule( 'wccc_occasion_continue' );
				}
				self::schedule_single( WCCC_Occasions::next_run_timestamp( $hour ), self::DAILY_HOOK );
				$system['schedule']         = $hash;
				$system['schedule_checked'] = time();
				update_option( self::OPTION_SYSTEM, $system, false );
				return;
			}

			$checked = isset( $system['schedule_checked'] ) ? (int) $system['schedule_checked'] : 0;
			if ( time() - $checked < 12 * HOUR_IN_SECONDS ) {
				return;
			}
			if ( false === self::next_scheduled( self::DAILY_HOOK ) ) {
				self::schedule_single( WCCC_Occasions::next_run_timestamp( $hour ), self::DAILY_HOOK );
			}
			$system['schedule_checked'] = time();
			update_option( self::OPTION_SYSTEM, $system, false );
		}

		/**
		 * Book a one-time background job (Action Scheduler, or WP-Cron as a fallback).
		 *
		 * @param int    $timestamp Unix time to run at.
		 * @param string $hook      Action hook.
		 * @param array  $args      Arguments.
		 * @return bool
		 */
		public static function schedule_single( $timestamp, $hook, array $args = array() ) {
			if ( WCCC_Deps::action_scheduler() ) {
				return (bool) as_schedule_single_action( (int) $timestamp, $hook, $args, self::AS_GROUP );
			}
			return wp_schedule_single_event( (int) $timestamp, $hook, $args );
		}

		/**
		 * Book a background job to run as soon as possible.
		 *
		 * @param string $hook Action hook.
		 * @param array  $args Arguments.
		 * @return bool
		 */
		public static function schedule_async( $hook, array $args = array() ) {
			if ( WCCC_Deps::action_scheduler() ) {
				return (bool) as_enqueue_async_action( $hook, $args, self::AS_GROUP );
			}
			if ( wp_next_scheduled( $hook, $args ) ) {
				return true;
			}
			return wp_schedule_single_event( time() + 1, $hook, $args );
		}

		/**
		 * When will the next matching job run?
		 *
		 * @param string $hook Action hook.
		 * @param array  $args Arguments.
		 * @return int|bool|true Timestamp, true while it is running, or false when none is booked.
		 */
		public static function next_scheduled( $hook, array $args = array() ) {
			if ( WCCC_Deps::action_scheduler() ) {
				return as_next_scheduled_action( $hook, $args, self::AS_GROUP );
			}
			return wp_next_scheduled( $hook, $args );
		}

		/**
		 * Remove every booked job for a hook.
		 *
		 * @param string $hook Action hook.
		 * @param array  $args Arguments.
		 */
		public static function unschedule( $hook, array $args = array() ) {
			if ( WCCC_Deps::action_scheduler() ) {
				as_unschedule_all_actions( $hook, $args, self::AS_GROUP );
				return;
			}
			$timestamp = wp_next_scheduled( $hook, $args );
			while ( $timestamp ) {
				wp_unschedule_event( $timestamp, $hook, $args );
				$timestamp = wp_next_scheduled( $hook, $args );
			}
		}
	}
}
