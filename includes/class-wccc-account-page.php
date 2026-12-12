<?php
/**
 * The customer's "Introduce friends" page inside "My account".
 *
 * A normal WooCommerce account endpoint: WooCommerce owns login and layout,
 * this class only adds the menu item, the query variable and the content.
 * The page shows the personal referral link (copy / share), three numbers and,
 * for a customer who may still name a referrer, the entry form.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Account_Page' ) ) {

	/**
	 * Account endpoint "Introduce friends".
	 */
	final class WCCC_Account_Page {

		/**
		 * Wire hooks.
		 */
		public function __construct() {
			add_filter( 'woocommerce_get_query_vars', array( $this, 'query_var' ) );
			add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_items' ) );
			add_action( 'woocommerce_account_' . WCCC_Plugin::ACCOUNT_ENDPOINT . '_endpoint', array( $this, 'render' ) );
			add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		}

		/**
		 * Register the endpoint slug as a WooCommerce query variable.
		 *
		 * @param array $vars Query variables.
		 * @return array
		 */
		public function query_var( $vars ) {
			$vars[ WCCC_Plugin::ACCOUNT_ENDPOINT ] = WCCC_Plugin::ACCOUNT_ENDPOINT;
			return $vars;
		}

		/**
		 * Add "Introduce friends" to the "My account" menu, just before "Logout".
		 *
		 * @param array $items Menu items.
		 * @return array
		 */
		public function menu_items( $items ) {
			if ( ! is_array( $items ) ) {
				return $items;
			}
			$label = __( 'Introduce friends', 'wc-customer-club' );
			$logout = '';
			if ( isset( $items['customer-logout'] ) ) {
				$logout = $items['customer-logout'];
				unset( $items['customer-logout'] );
			}
			$items[ WCCC_Plugin::ACCOUNT_ENDPOINT ] = $label;
			if ( '' !== $logout ) {
				$items['customer-logout'] = $logout;
			}
			return $items;
		}

		/**
		 * Styles and script only on this one page.
		 */
		public function assets() {
			if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( WCCC_Plugin::ACCOUNT_ENDPOINT ) ) {
				return;
			}
			$url = WCCC_PLUGIN_URL . 'assets/';
			wp_enqueue_style( 'wccc-account', $url . 'css/wccc-account.css', array(), WCCC_Plugin::VERSION );
			wp_enqueue_script( 'wccc-account', $url . 'js/wccc-account.js', array(), WCCC_Plugin::VERSION, true );

			wp_localize_script(
				'wccc-account',
				'wcccAccount',
				array(
					'copied' => __( 'Copied!', 'wc-customer-club' ),
					'failed' => __( 'Could not copy. Please select the link and copy it yourself.', 'wc-customer-club' ),
					'title'  => __( 'My invitation link', 'wc-customer-club' ),
					'text'   => __( 'Shop with this link and get a welcome gift:', 'wc-customer-club' ),
				)
			);
		}

		/**
		 * Page content.
		 */
		public function render() {
			$user_id = get_current_user_id();
			if ( ! $user_id ) {
				return;
			}

			$plugin     = WCCC_Plugin::instance();
			$referrals  = $plugin->module( 'referrals' );
			$availability = $referrals ? $referrals->availability() : new WP_Error( 'wccc_off', __( 'Friend referrals are turned off at the moment.', 'wc-customer-club' ) );
			$enabled      = ( true === $availability );

			wc_print_notices();

			$args = array(
				'enabled'      => $enabled,
				'message'      => is_wp_error( $availability ) ? $availability->get_error_message() : '',
				'link'         => ( $enabled && $referrals ) ? $referrals->get_referral_link( $user_id ) : '',
				'link_gated'   => false,
				'stats'        => WCCC_Referrals::stats_for( $user_id ),
				'rows'         => WCCC_Referrals::list_for( $user_id, 10 ),
				'statuses'     => WCCC_Referrals::statuses(),
				'show_form'    => false,
				'form_message' => '',
				'rewards'      => array(
					'referrer'    => WCCC_Format::price( WCCC_Settings::get( 'referrals', 'reward_referrer' ) ),
					'invitee'     => WCCC_Format::price( WCCC_Settings::get( 'referrals', 'reward_invitee' ) ),
					'minimum'     => WCCC_Format::price( WCCC_Settings::get( 'referrals', 'min_order_amount' ) ),
					'days'        => (int) WCCC_Settings::get( 'referrals', 'expire_days' ),
					'status'      => $this->status_label(),
					'gate_status' => $this->completed_status_label(),
				),
			);

			// An empty link must never be a bare box: when the first-purchase gate is
			// active and no order is really completed yet, say so plainly instead
			// of leaving the customer puzzled. The same rule as the link itself.
			if ( $enabled && $referrals && '' === $args['link'] ) {
				$args['link_gated'] = (bool) WCCC_Settings::get( 'referrals', 'link_after_purchase' ) && ! WCCC_Referrals::has_completed_order( $user_id );
			}

			if ( $enabled && $referrals ) {
				$eligibility          = $referrals->manual_eligibility( $user_id );
				$args['show_form']    = ( true === $eligibility );
				$args['form_message'] = ( is_wp_error( $eligibility ) && 'wccc_has_referrer' === $eligibility->get_error_code() )
					? __( 'The person who introduced you is already recorded.', 'wc-customer-club' )
					: '';
			}

			// The template reads these as plain local variables, so materialise
			// every key of $args before the include.
			unset( $enabled, $message, $link, $link_gated, $stats, $rows, $statuses, $show_form, $form_message, $rewards );
			$enabled      = $args['enabled'];
			$message      = $args['message'];
			$link         = $args['link'];
			$link_gated   = $args['link_gated'];
			$stats        = $args['stats'];
			$rows         = $args['rows'];
			$statuses     = $args['statuses'];
			$show_form    = $args['show_form'];
			$form_message = $args['form_message'];
			$rewards      = $args['rewards'];

			include WCCC_PLUGIN_DIR . 'templates/account-club.php';
		}

		/**
		 * Label of the order status that pays the reward. The invitation link and
		 * the referral code still wait for the really completed status; this
		 * label only explains when the friend's reward is paid.
		 *
		 * @return string
		 */
		private function status_label() {
			$status  = (string) WCCC_Settings::get( 'referrals', 'reward_order_status' );
			$statuses = wc_get_order_statuses();
			return isset( $statuses[ $status ] ) ? $statuses[ $status ] : __( 'Completed', 'wc-customer-club' );
		}

		/**
		 * Label of the really completed order status, the one that issues the
		 * invitation link and the referral code.
		 *
		 * @return string
		 */
		private function completed_status_label() {
			$statuses = wc_get_order_statuses();
			return isset( $statuses['wc-completed'] ) ? $statuses['wc-completed'] : __( 'Completed', 'wc-customer-club' );
		}
	}
}
