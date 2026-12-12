<?php
/**
 * Referral rewards: the state machine and the "paid exactly once" guarantee.
 *
 * A referral row moves  pending -> paid  (or pending -> expired / cancelled),
 * and paid -> reversed when a reward is taken back. Three independent guards keep
 * a reward from being paid twice:
 *   1. the row status plus one "paid" flag per side (referrer / invited friend),
 *   2. a flag stored on the qualifying order,
 *   3. a MySQL named lock (GET_LOCK) held while status is re-read and paid.
 *
 * Wallet writes go only through WCCC_Wallet_Bridge (i.e. through TeraWallet).
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Rewards' ) ) {

	/**
	 * Reward engine.
	 */
	final class WCCC_Rewards {

		const ORDER_FLAG_META = '_wccc_referral_rewarded';
		const ORDER_ID_META   = '_wccc_referral_id';
		const RETRY_HOOK      = 'wccc_retry_reward';
		const FIRST_HOOK      = 'wccc_send_first_purchase_sms';
		const MAX_ATTEMPTS    = 5;

		/**
		 * Wire hooks.
		 */
		public function __construct() {
			add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_status_changed' ), 10, 4 );
			add_action( self::RETRY_HOOK, array( $this, 'run_retry' ) );
			add_action( self::FIRST_HOOK, array( $this, 'send_first_purchase_sms' ) );
		}

		/**
		 * Wallet bridge.
		 *
		 * @return WCCC_Wallet_Bridge
		 */
		private function wallet() {
			$wallet = WCCC_Plugin::instance()->module( 'wallet' );
			return $wallet ? $wallet : new WCCC_Wallet_Bridge();
		}

		/**
		 * Order status that pays the reward, without the "wc-" prefix. This is a
		 * payment rule only. The invitation link, the referral code and the
		 * first-purchase SMS wait for a really completed order (wc-completed)
		 * instead, because a paid order can still be cancelled later.
		 *
		 * @return string
		 */
		private function target_status() {
			return WCCC_Referrals::reward_status();
		}

		/**
		 * Does this order count as a really completed purchase? Only the final
		 * "completed" status does: an order that merely reached the reward
		 * status (which the shop may set to "processing") is still on its way and
		 * can be cancelled later, so it must not issue the referral code.
		 *
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		private function is_completed( $order ) {
			return $order->has_status( 'completed' );
		}

		/**
		 * Fetch one referral row.
		 *
		 * @param int $id Row id.
		 * @return object|null
		 */
		public function get( $id ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . WCCC_Install::referrals_table() . ' WHERE id = %d LIMIT 1', absint( $id ) ) );
			return $row ? $row : null;
		}

		/**
		 * Update a referral row.
		 *
		 * @param int   $id   Row id.
		 * @param array $data Columns.
		 * @return bool
		 */
		private function update( $id, array $data ) {
			global $wpdb;
			$format = array();
			foreach ( $data as $column => $value ) {
				$format[] = in_array( $column, array( 'id', 'referrer_id', 'invitee_id', 'order_id', 'referrer_paid', 'invitee_paid', 'pay_attempts' ), true ) ? '%d' : ( in_array( $column, array( 'referrer_amount', 'invitee_amount' ), true ) ? '%f' : '%s' );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			return false !== $wpdb->update( WCCC_Install::referrals_table(), $data, array( 'id' => absint( $id ) ), $format, array( '%d' ) );
		}

		/**
		 * WooCommerce order by id.
		 *
		 * @param int $order_id Order id.
		 * @return WC_Order|null
		 */
		private function get_order( $order_id ) {
			$order = wc_get_order( $order_id );
			return ( $order && 'shop_order' === $order->get_type() ) ? $order : null;
		}

		/**
		 * React to order status changes.
		 *
		 * @param int       $order_id Order id.
		 * @param string    $from     Previous status (without prefix).
		 * @param string    $to       New status (without prefix).
		 * @param WC_Order $order    Order object.
		 */
		public function on_order_status_changed( $order_id, $from, $to, $order ) {
			$order = ( $order instanceof WC_Order ) ? $order : $this->get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			if ( WCCC_Deps::wallet() && $this->referrals_enabled() ) {
				if ( $to === $this->target_status() ) {
					$this->maybe_pay( $order );
				}
				if ( in_array( $to, array( 'refunded', 'cancelled' ), true ) ) {
					$this->maybe_clawback( $order );
				}
			}

			// The first-purchase SMS does not need the wallet plugin: it only
			// announces the referral code, no wallet write is involved.
			$this->maybe_first_purchase_sms( $order, $to );
		}

		/**
		 * When an order is really completed ("wc-completed"), reserve the
		 * "your referral code" SMS for a customer who had no completed order
		 * before. Earlier statuses (processing, on-hold, …) say the order is on
		 * its way but not final yet: it can still run into a problem or be
		 * cancelled, so nothing is reserved before that point — not even when
		 * the reward is already paid, because a paid order can still be
		 * cancelled later. The unique dedupe key "first:{user id}" makes it a
		 * once-in-a-lifetime message per customer, no matter how many orders
		 * follow.
		 *
		 * @param WC_Order $order Order.
		 * @param string   $to    New status (without prefix).
		 */
		public function maybe_first_purchase_sms( $order, $to = '' ) {
			$user_id = (int) $order->get_user_id();
			if ( ! $user_id || 'completed' !== $to || ! $this->is_completed( $order ) ) {
				return;
			}

			$plugin    = WCCC_Plugin::instance();
			$sms       = $plugin ? $plugin->module( 'sms' ) : null;
			$referrals = $plugin ? $plugin->module( 'referrals' ) : null;
			if ( ! $sms || ! $referrals || ! $referrals->is_enabled() ) {
				return;
			}
			if ( ! WCCC_Settings::get( 'sms', 'wallet_sms_enabled' ) || ! WCCC_Settings::get( 'referrals', 'link_after_purchase' ) ) {
				return;
			}
			// No reward amounts, no message worth sending.
			if ( (float) WCCC_Settings::get( 'referrals', 'reward_referrer' ) <= 0 ) {
				return;
			}
			if ( '' === $sms->resolve_mobile( $user_id ) || ! WCCC_Wallet_Sms::allows( $user_id ) ) {
				return;
			}

			$log_id = $sms->reserve(
				array(
					'dedupe_key' => 'first:' . $user_id,
					'context'    => 'first_purchase',
					'ref_id'     => (int) $order->get_id(),
					'user_id'    => $user_id,
					'template'   => 'tmpl_first_purchase',
					'amount'     => (float) WCCC_Settings::get( 'referrals', 'reward_referrer' ),
					'currency'   => (string) ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ),
				)
			);
			if ( $log_id ) {
				// The reservation above only succeeds for the very first completed order;
				// any later order finds the key already taken. Close it quietly when
				// an older order exists after all (a race with a parallel checkout).
				$this->recheck_first_purchase( $sms, $log_id, $user_id );
				// Delayed delivery, like the shop owner set on the SMS tab. The row is
				// already reserved now (the "exactly once" guarantee), only the send
				// itself waits. 0 minutes sends it right away.
				$minutes = max( 0, (int) WCCC_Settings::get( 'sms', 'first_purchase_sms_delay' ) );
				if ( $minutes > 0 ) {
					WCCC_Plugin::schedule_single( time() + $minutes * MINUTE_IN_SECONDS, self::FIRST_HOOK, array( $log_id ) );
				} else {
					WCCC_Plugin::schedule_async( self::FIRST_HOOK, array( $log_id ) );
				}
			}
		}

		/**
		 * A reserved "first purchase" row is only delivered when the order really
		 * was the customer's first completed order. If an earlier completed order
		 * exists, the row is closed silently (the customer knew about referrals
		 * long ago).
		 *
		 * @param WCCC_Sms_Adapter $sms     SMS module.
		 * @param int              $log_id  Reserved row.
		 * @param int              $user_id Customer.
		 */
		private function recheck_first_purchase( $sms, $log_id, $user_id ) {
			$orders = wc_get_orders(
				array(
					'customer_id' => $user_id,
					'limit'       => 2,
					'return'      => 'ids',
					'status'      => array( 'wc-completed' ),
					'type'        => 'shop_order',
					'orderby'     => 'date',
					'order'       => 'ASC',
				)
			);
			if ( count( (array) $orders ) > 1 ) {
				// Not the first completed order (or a race with a parallel order):
				// skip quietly.
				$sms->update_log(
					$log_id,
					array(
						'status' => 'skipped',
						'error'  => __( 'Not the first order of this customer; the referral-code SMS was not sent.', 'wc-customer-club' ),
					)
				);
			}
		}

		/**
		 * Background job: deliver the reserved "first purchase" SMS.
		 *
		 * The row itself was reserved at the moment of the first order; this job
		 * only decides when it leaves. The created_at of the row plus the delay
		 * setting is the earliest moment — a queue runner that fires the action
		 * early (a missed schedule replay, a manual "run now") waits instead of
		 * breaking the shop owner's timing.
		 *
		 * @param int $log_id Log row id.
		 */
		public function send_first_purchase_sms( $log_id ) {
			$plugin = WCCC_Plugin::instance();
			$sms    = $plugin ? $plugin->module( 'sms' ) : null;
			if ( ! $sms ) {
				return;
			}

			$minutes = max( 0, (int) WCCC_Settings::get( 'sms', 'first_purchase_sms_delay' ) );
			if ( $minutes > 0 ) {
				$row = $sms->get_log( $log_id );
				if ( ! $row || 'queued' !== $row->status ) {
					return; // Already delivered, skipped or taken back — nothing to do.
				}
				$earliest = strtotime( (string) $row->created_at ) + $minutes * MINUTE_IN_SECONDS;
				if ( time() < $earliest ) {
					// Too early: push the job back to the earliest allowed moment and
					// drop the old booking, so exactly one job stays in the queue.
					WCCC_Plugin::unschedule( self::FIRST_HOOK, array( $log_id ) );
					WCCC_Plugin::schedule_single( $earliest, self::FIRST_HOOK, array( $log_id ) );
					return;
				}
			}

			$sms->deliver(
				$log_id,
				function ( $user, $row ) {
					return $this->first_purchase_message( $user, $row );
				}
			);
		}

		/**
		 * The final text of the "first purchase" SMS.
		 *
		 * @param \WP_User $user Recipient.
		 * @param object   $row  Reserved log row (amount = referrer reward).
		 * @return string
		 */
		private function first_purchase_message( $user, $row ) {
			$template = (string) WCCC_Settings::get( 'sms', 'tmpl_first_purchase' );
			if ( '' === $template ) {
				return '';
			}
			$plugin    = WCCC_Plugin::instance();
			$referrals = $plugin ? $plugin->module( 'referrals' ) : null;
			$wallet    = $plugin ? $plugin->module( 'wallet' ) : null;

			return WCCC_Format::render_template(
				$template,
				array(
					'name'          => WCCC_Format::greeting( $user ),
					'amount'        => WCCC_Format::price( (float) $row->amount, (string) $row->currency ),
					'balance'       => WCCC_Format::price( $wallet ? $wallet->get_balance( $user->ID ) : 0 ),
					'referral_code' => $referrals ? WCCC_Referrals::get_code( $user->ID ) : '',
					'referral_link' => $referrals ? $referrals->get_referral_link( $user->ID, true ) : '',
					'site_name'     => get_bloginfo( 'name' ),
				)
			);
		}

		/**
		 * Is the referral module on?
		 *
		 * @return bool
		 */
		private function referrals_enabled() {
			$referrals = WCCC_Plugin::instance()->module( 'referrals' );
			return $referrals ? $referrals->is_enabled() : false;
		}

		/**
		 * Decide whether an order pays its customer's referral.
		 *
		 * @param WC_Order $order Order.
		 */
		public function maybe_pay( $order ) {
			if ( ! $this->referrals_enabled() || ! WCCC_Deps::wallet() ) {
				return;
			}
			$invitee_id = (int) $order->get_user_id();
			if ( ! $invitee_id || $order->get_meta( self::ORDER_FLAG_META ) ) {
				return;
			}
			$referral = WCCC_Referrals::get_referral_by_invitee( $invitee_id );
			if ( ! $referral || WCCC_Referrals::STATUS_PENDING !== $referral->status ) {
				return;
			}

			$total = (float) $order->get_total() - (float) $order->get_total_refunded();
			if ( $total < (float) WCCC_Settings::get( 'referrals', 'min_order_amount' ) ) {
				return;
			}

			if ( $this->is_expired( $referral ) ) {
				$this->update( $referral->id, array( 'status' => WCCC_Referrals::STATUS_EXPIRED ) );
				return;
			}

			$this->pay( $order, $referral );
		}

		/**
		 * Is the referral past its validity period?
		 *
		 * @param object $referral Row.
		 * @return bool
		 */
		private function is_expired( $referral ) {
			return isset( $referral->expires_at ) && $referral->expires_at < current_time( 'mysql' );
		}

		/**
		 * Normalised address used by the optional "same address" rule.
		 *
		 * @param string $value Address line, city and postcode.
		 * @return string
		 */
		private function address_key( $value ) {
			$value = trim( (string) preg_replace( '/\s+/u', ' ', (string) $value ) );
			$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
			return (string) preg_replace( '/[^\p{L}\p{N}]/u', '', $lower );
		}

		/**
		 * Does the order share a billing address with one of the referrer's orders?
		 *
		 * @param WC_Order $order       Qualifying order of the invited friend.
		 * @param int      $referrer_id Referrer.
		 * @return bool
		 */
		private function same_address( $order, $referrer_id ) {
			$needle = $this->address_key( $order->get_billing_address_1() . ' ' . $order->get_billing_city() . ' ' . $order->get_billing_postcode() );
			if ( '' === $needle ) {
				return false;
			}
			$orders = wc_get_orders(
				array(
					'customer_id' => $referrer_id,
					'limit'       => 100,
					'type'        => 'shop_order',
					'status'      => 'any',
				)
			);
			foreach ( (array) $orders as $other ) {
				if ( $other instanceof WC_Order ) {
					$haystack = $this->address_key( $other->get_billing_address_1() . ' ' . $other->get_billing_city() . ' ' . $other->get_billing_postcode() );
					if ( '' !== $haystack && $needle === $haystack ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * Note a failed attempt and decide whether to schedule another try.
		 *
		 * @param object $referral Row (already re-read).
		 */
		private function failed_attempt( $referral ) {
			$attempts = ( (int) $referral->pay_attempts ) + 1;
			$this->update( $referral->id, array( 'pay_attempts' => $attempts ) );
			if ( $attempts < self::MAX_ATTEMPTS && WCCC_Deps::action_scheduler() ) {
				as_schedule_single_action( time() + 10 * MINUTE_IN_SECONDS, self::RETRY_HOOK, array( (int) $referral->id ), WCCC_Plugin::AS_GROUP );
			}
			WCCC_Referrals::log( sprintf( 'Referral reward #%1$d could not be paid (attempt %2$d).', (int) $referral->id, $attempts ) );
		}

		/**
		 * Scheduled retry after a failed attempt.
		 *
		 * @param int $referral_id Row id.
		 */
		public function run_retry( $referral_id ) {
			if ( ! $this->referrals_enabled() ) {
				return;
			}
			$referral = $this->get( $referral_id );
			if ( ! $referral || WCCC_Referrals::STATUS_PENDING !== $referral->status ) {
				return;
			}
			$orders = wc_get_orders(
				array(
					'customer_id' => (int) $referral->invitee_id,
					'limit'       => 5,
					'type'        => 'shop_order',
					'status'      => array( $this->target_status() ),
					'orderby'     => 'date',
					'order'       => 'ASC',
				)
			);
			foreach ( (array) $orders as $order ) {
				if ( $order instanceof WC_Order && ! $order->get_meta( self::ORDER_FLAG_META ) ) {
					$this->maybe_pay( $order );
					break;
				}
			}
		}

		/**
		 * Pay both rewards for a referral, exactly once.
		 *
		 * @param WC_Order $order    Qualifying order.
		 * @param object   $referral Row read before the lock (re-read inside it).
		 */
		private function pay( $order, $referral ) {
			global $wpdb;

			$invitee_id = (int) $referral->invitee_id;
			$lock_name  = 'wccc_reward_' . $invitee_id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery -- named lock.
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
			if ( in_array( $got, array( 0, '0' ), true ) ) {
				WCCC_Referrals::log( sprintf( 'Referral reward for user #%1$d: the database lock is busy, retrying later.', $invitee_id ) );
				if ( WCCC_Deps::action_scheduler() ) {
					as_schedule_single_action( time() + 10 * MINUTE_IN_SECONDS, self::RETRY_HOOK, array( (int) $referral->id ), WCCC_Plugin::AS_GROUP );
				}
				return;
			}
			// GET_LOCK returned 1: we hold the lock. NULL means the server has no named locks;
			// the status flags below still keep the payment unique, so it is safe to continue.

			try {
				$referral = $this->get( $referral->id );
				$fresh    = $this->get_order( $order->get_id() );
				if ( ! $referral || WCCC_Referrals::STATUS_PENDING !== $referral->status || ! $fresh || $fresh->get_meta( self::ORDER_FLAG_META ) ) {
					return;
				}
				if ( $fresh->get_status() !== $this->target_status() ) {
					return;
				}
				$total = (float) $fresh->get_total() - (float) $fresh->get_total_refunded();
				if ( $total < (float) WCCC_Settings::get( 'referrals', 'min_order_amount' ) ) {
					return;
				}
				if ( $this->is_expired( $referral ) ) {
					$this->update( $referral->id, array( 'status' => WCCC_Referrals::STATUS_EXPIRED ) );
					return;
				}

				$settings = WCCC_Settings::all( 'referrals' );
				$referrer = WCCC_Referrals::get_referrer_id( $invitee_id );

				// Anti-fraud rules are evaluated again right before the money moves.
				$invitee_phones = WCCC_Referrals::phones( $invitee_id );
				$order_phone    = WCCC_Format::normalize_mobile( $fresh->get_billing_phone() );
				if ( '' !== $order_phone ) {
					$invitee_phones[] = $order_phone;
				}
				$block_phone = ! empty( $settings['block_same_phone'] ) && $referrer && array_intersect( $invitee_phones, WCCC_Referrals::phones( $referrer ) );
				$same_addr   = ! empty( $settings['check_same_address'] ) && $referrer && $this->same_address( $fresh, $referrer );
				if ( $block_phone ) {
					$this->update( $referral->id, array( 'status' => WCCC_Referrals::STATUS_CANCELLED, 'notes' => __( 'Cancelled: same mobile number as the referrer.', 'wc-customer-club' ) ) );
					return;
				}
				if ( $same_addr ) {
					$this->update( $referral->id, array( 'status' => WCCC_Referrals::STATUS_CANCELLED, 'notes' => __( 'Cancelled: same order address as the referrer.', 'wc-customer-club' ) ) );
					return;
				}

				$wallet          = $this->wallet();
				$decimals        = (int) wc_get_price_decimals();
				$referrer_amount = round( (float) $settings['reward_referrer'], $decimals );
				$invitee_amount  = round( (float) $settings['reward_invitee'], $decimals );

				// Total reward cap of the referrer. The invited friend's gift is not affected.
				$pay_referrer = $referrer_amount > 0 && ! (int) $referral->referrer_paid;
				$note         = (string) $referral->notes;
				$cap          = (float) $settings['total_cap'];
				if ( $pay_referrer && $cap > 0 ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
					$paid_so_far = (float) $wpdb->get_var(
						$wpdb->prepare(
							'SELECT COALESCE(SUM(referrer_amount), 0) FROM ' . WCCC_Install::referrals_table() . ' WHERE referrer_id = %d AND status = %s AND referrer_paid = %d',
							(int) $referral->referrer_id,
							WCCC_Referrals::STATUS_PAID,
							1
						)
					);
					if ( ( $paid_so_far + $referrer_amount ) > $cap ) {
						$pay_referrer = false;
						$note         = __( 'Referrer reward skipped: total reward cap reached.', 'wc-customer-club' );
					}
				}

				$failed = false;

				// 1) The referrer's reward. Each side is noted in this plugin's table the
				// moment its credit succeeds, and the wallet transaction carries a unique
				// marker, so an interrupted attempt can never pay the same side twice.
				if ( $pay_referrer ) {
					$marker = self::marker( $referral->id, 'ref' );
					$found  = $wallet->find_credit_marker( (int) $referral->referrer_id, $marker );
					if ( $found ) {
						$this->update( $referral->id, array( 'referrer_paid' => 1, 'referrer_amount' => self::credited_amount( $found, $referrer_amount ) ) );
					} else {
						$transaction = $wallet->credit(
							(int) $referral->referrer_id,
							$referrer_amount,
							sprintf(
								/* translators: %s: order number */
								__( 'Referral reward: your friend\'s first order #%s.', 'wc-customer-club' ),
								$fresh->get_order_number()
							),
							WCCC_Wallet_Bridge::CAT_REFERRER,
							$marker
						);
						if ( $transaction ) {
							$this->update( $referral->id, array( 'referrer_paid' => 1, 'referrer_amount' => $referrer_amount ) );
						} else {
							$failed = true;
						}
					}
				} else {
					$this->update( $referral->id, array( 'referrer_amount' => $referrer_amount ) );
				}

				// 2) The invited friend's gift.
				if ( $invitee_amount > 0 && ! (int) $referral->invitee_paid ) {
					$marker = self::marker( $referral->id, 'inv' );
					$found  = $wallet->find_credit_marker( $invitee_id, $marker );
					if ( $found ) {
						$this->update( $referral->id, array( 'invitee_paid' => 1, 'invitee_amount' => self::credited_amount( $found, $invitee_amount ) ) );
					} else {
						$transaction = $wallet->credit(
							$invitee_id,
							$invitee_amount,
							sprintf(
								/* translators: %s: order number */
								__( 'Welcome gift for your first order #%s (friend invitation).', 'wc-customer-club' ),
								$fresh->get_order_number()
							),
							WCCC_Wallet_Bridge::CAT_INVITEE,
							$marker
						);
						if ( $transaction ) {
							$this->update( $referral->id, array( 'invitee_paid' => 1, 'invitee_amount' => $invitee_amount ) );
						} else {
							$failed = true;
						}
					}
				} else {
					$this->update( $referral->id, array( 'invitee_amount' => $invitee_amount ) );
				}

				if ( $failed ) {
					$this->failed_attempt( $referral );
					return;
				}

				// 3) Close the referral and flag the order, so no later status change can pay again.
				$this->update(
					$referral->id,
					array(
						'status'       => WCCC_Referrals::STATUS_PAID,
						'order_id'     => $fresh->get_id(),
						'paid_at'      => current_time( 'mysql' ),
						'notes'        => $note,
					)
				);
				$fresh->update_meta_data( self::ORDER_FLAG_META, 1 );
				$fresh->update_meta_data( self::ORDER_ID_META, (int) $referral->id );
				$fresh->save();
			} finally {
				if ( '1' === (string) $got ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery -- named lock.
					$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
				}
			}
		}

		/**
		 * Take paid rewards back when the qualifying order is fully refunded or cancelled.
		 *
		 * @param WC_Order $order Order.
		 */
		private function maybe_clawback( $order ) {
			if ( empty( WCCC_Settings::get( 'referrals', 'clawback' ) ) ) {
				return;
			}
			$referral_id = (int) $order->get_meta( self::ORDER_ID_META );
			if ( ! $referral_id || ! $order->get_meta( self::ORDER_FLAG_META ) ) {
				return;
			}
			$referral = $this->get( $referral_id );
			if ( ! $referral || WCCC_Referrals::STATUS_PAID !== $referral->status ) {
				return;
			}
			$this->reverse(
				$referral,
				sprintf(
					/* translators: %s: order number */
					__( 'Reward taken back: order #%s was refunded or cancelled.', 'wc-customer-club' ),
					$order->get_order_number()
				)
			);
		}

		/**
		 * Debit paid rewards from both wallets (through TeraWallet) and mark the referral reversed.
		 *
		 * @param object $referral       Row.
		 * @param string $wallet_note    Note stored in the customers' wallet history.
		 * @param string $referral_note  Note stored on the referral row.
		 */
		/**
		 * Unique marker of one side of a referral reward, stored on the wallet transaction.
		 *
		 * @param int    $referral_id Row id.
		 * @param string $side        ref (referrer) or inv (invited friend).
		 * @return string
		 */
		private static function marker( $referral_id, $side ) {
			return 'wccc_r' . (int) $referral_id . '_' . $side;
		}

		/**
		 * Amount of a wallet transaction that was found by its marker.
		 *
		 * @param object $transaction Wallet transaction row.
		 * @param float  $fallback   Amount to use when the row has no original amount.
		 * @return float
		 */
		private static function credited_amount( $transaction, $fallback ) {
			return ( isset( $transaction->original_amount ) && '' !== $transaction->original_amount ) ? (float) $transaction->original_amount : (float) $fallback;
		}

		/**
		 * Take the database lock of one invited friend.
		 *
		 * @param string $name Lock name.
		 * @return string|null "1" when held, "0" when busy, null when the server has no named locks.
		 */
		private function acquire_lock( $name ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- named lock.
			return $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) );
		}

		/**
		 * Release a lock taken with acquire_lock().
		 *
		 * @param string      $name Lock name.
		 * @param string|null $got  Answer of acquire_lock().
		 */
		private function release_lock( $name, $got ) {
			global $wpdb;
			if ( '1' === (string) $got ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- named lock.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		}

		/**
		 * Take paid rewards back from both wallets (through TeraWallet) and mark the referral reversed.
		 *
		 * Runs under the same lock as pay(), and the row is read again inside it, so two
		 * requests can never take the same reward back twice.
		 *
		 * @param object $referral       Row.
		 * @param string $wallet_note    Note stored in the customers' wallet history.
		 * @param string $referral_note  Note stored on the referral row.
		 */
		public function reverse( $referral, $wallet_note, $referral_note = '' ) {
			if ( ! WCCC_Deps::wallet() ) {
				return;
			}

			$lock_name = 'wccc_reward_' . (int) $referral->invitee_id;
			$got       = $this->acquire_lock( $lock_name );
			if ( in_array( $got, array( 0, '0' ), true ) ) {
				WCCC_Referrals::log( sprintf( 'Referral #%1$d: the database lock is busy, the reward was not taken back.', (int) $referral->id ) );
				return;
			}

			try {
				// Read again inside the lock: another request may have taken the rewards back already.
				$referral = $this->get( (int) $referral->id );
				if ( ! $referral || WCCC_Referrals::STATUS_PAID !== $referral->status ) {
					return;
				}

				$wallet  = $this->wallet();
				$changes = array( 'status' => WCCC_Referrals::STATUS_REVERSED );
				$missing = array();

				if ( (int) $referral->referrer_paid && (float) $referral->referrer_amount > 0 ) {
					if ( $wallet->debit( (int) $referral->referrer_id, (float) $referral->referrer_amount, $wallet_note ) ) {
						$changes['referrer_paid'] = 0;
					} else {
						$missing[] = __( 'referrer (wallet balance too low)', 'wc-customer-club' );
					}
				}
				if ( (int) $referral->invitee_paid && (float) $referral->invitee_amount > 0 ) {
					if ( $wallet->debit( (int) $referral->invitee_id, (float) $referral->invitee_amount, $wallet_note ) ) {
						$changes['invitee_paid'] = 0;
					} else {
						$missing[] = __( 'invited friend (wallet balance too low)', 'wc-customer-club' );
					}
				}

				$note = ( '' !== $referral_note ) ? $referral_note : (string) $referral->notes;
				if ( $missing ) {
					$note = trim( $note . ' ' . sprintf( __( 'Not taken back: %s.', 'wc-customer-club' ), implode( '، ', $missing ) ) );
					WCCC_Referrals::log( sprintf( 'Referral #%1$d: rewards not taken back: %2$s', (int) $referral->id, implode( ', ', $missing ) ) );
				}
				if ( 255 < strlen( $note ) ) {
					$note = substr( $note, 0, 255 );
				}
				$changes['notes'] = $note;
				$this->update( (int) $referral->id, $changes );
			} finally {
				$this->release_lock( $lock_name, $got );
			}
		}

		/**
		 * Cancel a referral from the admin reports page.
		 *
		 * @param int $referral_id Row id.
		 * @return true|WP_Error
		 */
		public function admin_cancel( $referral_id ) {
			$referral = $this->get( $referral_id );
			if ( ! $referral ) {
				return new WP_Error( 'wccc_not_found', __( 'The referral was not found.', 'wc-customer-club' ) );
			}
			if ( in_array( $referral->status, array( WCCC_Referrals::STATUS_CANCELLED, WCCC_Referrals::STATUS_REVERSED ), true ) ) {
				return new WP_Error( 'wccc_done', __( 'This referral was already cancelled or reversed.', 'wc-customer-club' ) );
			}
			if ( WCCC_Referrals::STATUS_PAID === $referral->status ) {
				$this->reverse(
					$referral,
					__( 'Referral reward taken back by the store.', 'wc-customer-club' ),
					__( 'Cancelled by the store; rewards taken back.', 'wc-customer-club' )
				);
				return true;
			}
			$this->update(
				$referral->id,
				array(
					'status' => WCCC_Referrals::STATUS_CANCELLED,
					'notes'  => __( 'Cancelled by the store.', 'wc-customer-club' ),
				)
			);
			return true;
		}

		/**
		 * Daily housekeeping: expire overdue referrals and retry the ones that failed earlier.
		 */
		public function daily_housekeeping() {
			global $wpdb;

			if ( ! WCCC_Deps::wallet() ) {
				return;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE ' . WCCC_Install::referrals_table() . ' SET status = %s WHERE status = %s AND expires_at < %s',
					WCCC_Referrals::STATUS_EXPIRED,
					WCCC_Referrals::STATUS_PENDING,
					current_time( 'mysql' )
				)
			);

			if ( ! $this->referrals_enabled() ) {
				return;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectDatabaseQuery
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT id FROM ' . WCCC_Install::referrals_table() . ' WHERE status = %s AND pay_attempts > %d AND pay_attempts < %d ORDER BY id ASC LIMIT %d',
					WCCC_Referrals::STATUS_PENDING,
					0,
					self::MAX_ATTEMPTS,
					200
				)
			);
			foreach ( (array) $ids as $id ) {
				$this->run_retry( (int) $id );
			}
		}
	}
}
