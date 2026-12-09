<?php
/**
 * Table management and complete data removal.
 *
 * Two small tables belong to this plugin:
 *  - wccc_referrals : one row per introduced customer (the reward ledger).
 *  - wccc_sms_log   : every queued/sent SMS; doubles as the "send only once"
 *                     guard and is purged after 30 days.
 * Wallet transactions and balances belong to TeraWallet and are never touched here.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Install' ) ) {

	/**
	 * Installer / uninstaller.
	 */
	final class WCCC_Install {

		/**
		 * Name of the referrals table on the current blog.
		 *
		 * @return string
		 */
		public static function referrals_table() {
			global $wpdb;
			return $wpdb->prefix . 'wccc_referrals';
		}

		/**
		 * Name of the SMS log table on the current blog.
		 *
		 * @return string
		 */
		public static function sms_log_table() {
			global $wpdb;
			return $wpdb->prefix . 'wccc_sms_log';
		}

		/**
		 * User meta keys owned by this plugin.
		 *
		 * @return string[]
		 */
		public static function user_meta_keys() {
			return array(
				'_wccc_referral_code',
				'_wccc_referrer',
				'_wccc_manual_limiter',
				'_wccc_test_sms_limiter',
				'_wccc_birthdate',
				'_wccc_birth_md',
				'_wccc_occasion_optin',
				'_wccc_wallet_sms_optin',
			);
		}

		/**
		 * Order meta keys owned by this plugin.
		 *
		 * @return string[]
		 */
		public static function order_meta_keys() {
			return array(
				'_wccc_referral_rewarded',
				'_wccc_referral_id',
			);
		}

		/**
		 * Create / upgrade the tables (idempotent).
		 *
		 * @return array|\WP_Error Messages produced by dbDelta, or a WP_Error when the tables are missing afterwards.
		 */
		public static function create_tables() {
			global $wpdb;

			$charset_collate = $wpdb->get_charset_collate();
			$referrals       = self::referrals_table();
			$sms_log         = self::sms_log_table();

			$sql = array();

			$sql[] = "CREATE TABLE {$referrals} (
				id bigint(20) unsigned NOT NULL auto_increment,
				referrer_id bigint(20) unsigned NOT NULL,
				invitee_id bigint(20) unsigned NOT NULL,
				status varchar(20) NOT NULL default 'pending',
				source varchar(10) NOT NULL default 'link',
				referrer_amount decimal(19,4) NOT NULL default 0,
				invitee_amount decimal(19,4) NOT NULL default 0,
				referrer_paid tinyint(1) NOT NULL default 0,
				invitee_paid tinyint(1) NOT NULL default 0,
				order_id bigint(20) unsigned NOT NULL default 0,
				pay_attempts tinyint(2) NOT NULL default 0,
				notes varchar(255) NOT NULL default '',
				created_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				paid_at datetime NULL default NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY invitee (invitee_id),
				KEY referrer_status (referrer_id,status),
				KEY status_expires (status,expires_at)
			) {$charset_collate};";

			$sql[] = "CREATE TABLE {$sms_log} (
				id bigint(20) unsigned NOT NULL auto_increment,
				dedupe_key varchar(64) NULL default NULL,
				context varchar(16) NOT NULL default '',
				ref_id bigint(20) unsigned NOT NULL default 0,
				user_id bigint(20) unsigned NOT NULL default 0,
				mobile varchar(20) NOT NULL default '',
				template varchar(32) NOT NULL default '',
				amount decimal(19,4) NOT NULL default 0,
				currency varchar(8) NOT NULL default '',
				message text NULL default NULL,
				status varchar(12) NOT NULL default 'queued',
				attempts tinyint(2) NOT NULL default 0,
				error varchar(255) NOT NULL default '',
				created_at datetime NOT NULL,
				sent_at datetime NULL default NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY dedupe (dedupe_key),
				KEY created (created_at),
				KEY status_created (status,created_at)
			) {$charset_collate};";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$messages = dbDelta( $sql );

			foreach ( array( $referrals, $sms_log ) as $table ) {
				// A portable existence check: the query fails only when the table is missing.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( false === $wpdb->query( "SELECT 1 FROM {$table} LIMIT 1" ) ) {
					return new WP_Error( 'wccc_tables_missing', __( 'The plugin tables could not be created. Please check the WordPress debug log.', 'wc-customer-club' ) );
				}
			}

			return $messages;
		}

		/**
		 * Remove every trace of the plugin on the current blog (uninstall only).
		 *
		 * Wallet transactions and balances are owned by TeraWallet and stay untouched.
		 */
		public static function delete_everything() {
			global $wpdb;

			foreach ( self::user_meta_keys() as $key ) {
				delete_metadata( 'user', 0, $key, '', true );
			}

			self::delete_order_meta();

			foreach ( array( 'wccc_referrals_settings', 'wccc_sms_settings', 'wccc_general_settings', 'wccc_occasions', 'wccc_occasion_run', 'wccc_system' ) as $option ) {
				delete_option( $option );
			}

			if ( WCCC_Deps::action_scheduler() ) {
				as_unschedule_all_actions( '', array(), 'wc-customer-club' );
			} else {
				// Without Action Scheduler (WooCommerce already removed) the rows are deleted
				// directly. actionscheduler_actions.group_id holds the numeric id from
				// actionscheduler_groups, so the slug is joined in.
				$actions = $wpdb->prefix . 'actionscheduler_actions';
				$groups  = $wpdb->prefix . 'actionscheduler_groups';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- uninstall fallback, no user input.
				$wpdb->query( "DELETE a FROM {$actions} a INNER JOIN {$groups} g ON g.group_id = a.group_id WHERE g.slug = 'wc-customer-club'" );
			}

			foreach ( array( self::referrals_table(), self::sms_log_table() ) as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- table name is generated by this class.
				$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
			}
		}

		/**
		 * Delete the plugin's order meta through the WooCommerce CRUD API, so it works
		 * with both the legacy orders table and HPOS. Falls back to direct SQL only
		 * when WooCommerce itself is no longer active.
		 */
		private static function delete_order_meta() {
			global $wpdb;

			if ( ! WCCC_Deps::woocommerce() || ! function_exists( 'wc_get_orders' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- uninstall fallback without WooCommerce.
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( '_wccc_referral_rewarded', '_wccc_referral_id' )" );
				$hpos_meta = $wpdb->prefix . 'wc_orders_meta';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- uninstall fallback without WooCommerce.
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hpos_meta ) ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- uninstall fallback without WooCommerce.
					$wpdb->query( "DELETE FROM {$hpos_meta} WHERE meta_key IN ( '_wccc_referral_rewarded', '_wccc_referral_id' )" );
				}
				return;
			}

			// One pass per key; orders already cleaned in an earlier pass are not matched again.
			foreach ( self::order_meta_keys() as $key ) {
				$looped = 0;
				do {
					$order_ids = wc_get_orders(
						array(
							'limit'    => 500,
							'status'   => 'any',
							'return'   => 'ids',
							'orderby'  => 'ID',
							'order'    => 'ASC',
							// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- uninstall runs once.
							'meta_key' => $key,
						)
					);
					foreach ( (array) $order_ids as $order_id ) {
						$order = wc_get_order( $order_id );
						if ( $order ) {
							foreach ( self::order_meta_keys() as $order_key ) {
								$order->delete_meta_data( $order_key );
							}
							$order->save();
						}
					}
					++$looped;
				} while ( ! empty( $order_ids ) && $looped < 200 );
			}
		}
	}
}
