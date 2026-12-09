<?php
/**
 * The single SMS adapter.
 *
 * Every message of this plugin goes through dispatch(): one class, one gateway
 * (the "Persian WooCommerce SMS" plugin), no direct panel API and no gateway
 * settings here. Errors are only logged, a failed send is retried once, and
 * nothing here can ever break a page.
 *
 * The same class owns the SMS log table. A message is "reserved" (inserted with
 * a unique dedupe key) before it is sent, which is what makes every event send
 * exactly one SMS.
 *
 * Verified in the SMS plugin 7.3.3, src/Helper.php:
 *   PWSMS()->send_sms( array( 'mobile' => ..., 'message' => ... ) )  -> true | error string
 *   PWSMS()->validate_mobile( $mobile )                             -> bool
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Sms_Adapter' ) ) {

	/**
	 * SMS adapter and log.
	 */
	final class WCCC_Sms_Adapter {

		const MAX_ATTEMPTS = 2;

		/**
		 * Wire hooks.
		 */
		public function __construct() {
		}

		/**
		 * Is the SMS plugin available?
		 *
		 * @return bool
		 */
		public function is_ready() {
			return WCCC_Deps::sms();
		}

		/* ---------------------------------------------------------------------
		 * Mobile numbers
		 * ------------------------------------------------------------------- */

		/**
		 * Best mobile number for sending to a user (billing phone first, then
		 * Pinova, then the account name: Pinova accounts are named after the
		 * mobile number, so the message still reaches a customer whose billing
		 * phone was never saved).
		 *
		 * @param int $user_id User.
		 * @return string 09xxxxxxxxx, or an empty string when there is none.
		 */
		public function resolve_mobile( $user_id ) {
			$user_id = absint( $user_id );
			if ( ! $user_id ) {
				return '';
			}
			$number = WCCC_Format::normalize_mobile( get_user_meta( $user_id, 'billing_phone', true ) );
			if ( '' === $number && WCCC_Deps::pinova() ) {
				$number = WCCC_Format::normalize_mobile( get_user_meta( $user_id, 'pinova_mobile', true ) );
			}
			if ( '' === $number ) {
				$user   = get_userdata( $user_id );
				$number = $user ? WCCC_Format::normalize_mobile( $user->user_login ) : '';
			}
			if ( '' === $number ) {
				return '';
			}
			$helper = WCCC_Deps::sms_api();
			if ( $helper && method_exists( $helper, 'validate_mobile' ) && ! $helper->validate_mobile( $number ) ) {
				return '';
			}
			return $number;
		}

		/* ---------------------------------------------------------------------
		 * Log table
		 * ------------------------------------------------------------------- */

		/**
		 * Insert a reserved message. Returns 0 when the dedupe key already exists.
		 *
		 * @param array $row Row data.
		 * @return int
		 */
		public function reserve( array $row ) {
			global $wpdb;

			$row = wp_parse_args(
				$row,
				array(
					'dedupe_key' => null,
					'context'    => '',
					'ref_id'     => 0,
					'user_id'    => 0,
					'mobile'     => '',
					'template'   => '',
					'amount'     => 0,
					'currency'   => '',
					'message'    => null,
					'status'     => 'queued',
					'attempts'   => 0,
					'error'      => '',
					'created_at' => current_time( 'mysql' ),
				)
			);
			if ( null !== $row['dedupe_key'] ) {
				$row['dedupe_key'] = substr( (string) $row['dedupe_key'], 0, 64 );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$inserted = $wpdb->insert(
				WCCC_Install::sms_log_table(),
				$row,
				array( '%s', '%s', '%d', '%d', '%s', '%s', '%f', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
			return false === $inserted ? 0 : (int) $wpdb->insert_id;
		}

		/**
		 * Read one log row.
		 *
		 * @param int $id Row id.
		 * @return object|null
		 */
		public function get_log( $id ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . WCCC_Install::sms_log_table() . ' WHERE id = %d LIMIT 1', absint( $id ) ) );
			return $row ? $row : null;
		}

		/**
		 * Update one log row.
		 *
		 * @param int   $id   Row id.
		 * @param array $data Columns.
		 * @return bool
		 */
		public function update_log( $id, array $data ) {
			global $wpdb;

			$allowed = array( 'status', 'attempts', 'error', 'mobile', 'message', 'sent_at' );
			$format  = array();
			$clean   = array();
			foreach ( $data as $column => $value ) {
				if ( in_array( $column, $allowed, true ) ) {
					$clean[ $column ] = $value;
					$format[]         = ( 'attempts' === $column ) ? '%d' : '%s';
				}
			}
			if ( isset( $clean['error'] ) ) {
				$clean['error'] = substr( (string) $clean['error'], 0, 255 );
			}
			if ( ! $clean ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			return false !== $wpdb->update( WCCC_Install::sms_log_table(), $clean, array( 'id' => absint( $id ) ), $format, array( '%d' ) );
		}

		/**
		 * Delete log rows older than the retention period (30 days).
		 */
		public function purge_old() {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM ' . WCCC_Install::sms_log_table() . ' WHERE created_at < %s',
					gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) - 30 * DAY_IN_SECONDS )
				)
			);
		}

		/**
		 * A message that could not be delivered for a whole day is stale (for example an
		 * old "credit added" SMS); close it instead of sending it late.
		 */
		public function fail_stale() {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE ' . WCCC_Install::sms_log_table() . ' SET status = %s, error = %s WHERE status = %s AND created_at < %s',
					'failed',
					__( 'It could not be delivered within one day.', 'wc-customer-club' ),
					'queued',
					gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) - DAY_IN_SECONDS )
				)
			);
		}

		/* ---------------------------------------------------------------------
		 * Sending
		 * ------------------------------------------------------------------- */

		/**
		 * Book the real sending as a background job, so no HTTP call ever happens
		 * inside the database lock TeraWallet holds while it fires its hook.
		 *
		 * @param string $hook Action hook.
		 * @param array  $args Arguments.
		 */
		public function schedule( $hook, array $args ) {
			WCCC_Plugin::schedule_async( $hook, $args );
		}

		/**
		 * Send one SMS through the SMS plugin. Never throws.
		 *
		 * @param string $mobile  Mobile number.
		 * @param string $message Message.
		 * @return true|WP_Error
		 */
		public function dispatch( $mobile, $message ) {
			$helper = WCCC_Deps::sms_api();
			if ( ! $helper ) {
				return new WP_Error( 'wccc_sms_plugin_missing', __( 'The SMS plugin is not active.', 'wc-customer-club' ) );
			}

			$mobile  = WCCC_Format::normalize_mobile( $mobile );
			$message = trim( (string) $message );
			if ( '' === $mobile || '' === $message ) {
				return new WP_Error( 'wccc_sms_invalid', __( 'There is no valid mobile number or the message is empty.', 'wc-customer-club' ) );
			}

			$last_error = '';
			for ( $attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++ ) {
				try {
					$result = $helper->send_sms(
						array(
							'mobile'  => $mobile,
							'message' => $message,
						)
					);
					if ( true === $result ) {
						return true;
					}
					$last_error = ( is_string( $result ) && '' !== trim( $result ) ) ? trim( $result ) : __( 'The SMS panel gave an unexpected answer.', 'wc-customer-club' );
				} catch ( \Throwable $e ) {
					$last_error = $e->getMessage();
				}
				// One retry only.
				if ( $attempt < self::MAX_ATTEMPTS ) {
					sleep( 1 );
				}
			}

			WCCC_Referrals::log( sprintf( 'SMS to %1$s failed: %2$s', WCCC_Format::mask_mobile( $mobile ), $last_error ) );
			return new WP_Error( 'wccc_sms_failed', $last_error );
		}

		/**
		 * Deliver a reserved message: resolve the mobile, build the text, send, record.
		 *
		 * @param callable $builder function( WP_User $user, object $row ): string. An empty string skips the message.
		 * @param int      $log_id  Log row id.
		 */
		public function deliver( $log_id, $builder ) {
			$log_id = absint( $log_id );
			$row    = $this->get_log( $log_id );
			if ( ! $row || 'queued' !== $row->status ) {
				return;
			}
			$this->update_log( $log_id, array( 'attempts' => ( (int) $row->attempts ) + 1 ) );

			$user = get_userdata( (int) $row->user_id );
			if ( ! $user ) {
				$this->update_log( $log_id, array( 'status' => 'skipped', 'error' => __( 'The user account no longer exists.', 'wc-customer-club' ) ) );
				return;
			}

			$mobile = $this->resolve_mobile( $row->user_id );
			if ( '' === $mobile ) {
				$this->update_log( $log_id, array( 'status' => 'skipped', 'error' => __( 'No valid mobile number on the account.', 'wc-customer-club' ) ) );
				return;
			}

			$message = trim( (string) call_user_func( $builder, $user, $row ) );
			if ( '' === $message ) {
				$this->update_log( $log_id, array( 'status' => 'skipped', 'error' => __( 'The user does not want SMS notifications or the message is empty.', 'wc-customer-club' ) ) );
				return;
			}

			$result = $this->dispatch( $mobile, $message );
			$data   = array(
				'mobile'  => $mobile,
				'message' => $message,
			);
			if ( true === $result ) {
				$data['status']  = 'sent';
				$data['sent_at'] = current_time( 'mysql' );
			} else {
				$data['status'] = 'failed';
				$data['error']  = is_wp_error( $result ) ? $result->get_error_message() : __( 'Unknown error.', 'wc-customer-club' );
			}
			$this->update_log( $log_id, $data );
		}
	}
}
