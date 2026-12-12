<?php
/**
 * Settings (WordPress Settings API) and their validation.
 *
 * Three option groups, one per settings tab. Every value is validated with a
 * clear Persian error message; an invalid value never overwrites the previous one.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WCCC_Settings' ) ) {

	/**
	 * Settings registry.
	 */
	final class WCCC_Settings {

		const GROUP_REFERRALS = 'wccc_referrals';
		const GROUP_SMS       = 'wccc_sms';
		const GROUP_GENERAL   = 'wccc_general';

		/**
		 * Per-request cache of the merged option arrays.
		 *
		 * @var array<string, array>
		 */
		private static $cache = array();

		/**
		 * Wire the Settings API and keep the cache fresh after saves.
		 */
		public function __construct() {
			add_action( 'admin_init', array( $this, 'register' ) );
			add_action( 'update_option', array( __CLASS__, 'clear_cache' ) );
			add_action( 'add_option', array( __CLASS__, 'clear_cache' ) );
			add_action( 'update_option_' . WCCC_Plugin::OPTION_GENERAL, array( __CLASS__, 'reschedule_on_save' ), 10, 2 );
		}

		/**
		 * Drop the merged-values cache (called after any option write).
		 *
		 * @param string $option Option name.
		 */
		public static function clear_cache( $option = '' ) {
			if ( '' === $option || 0 === strpos( (string) $option, 'wccc_' ) ) {
				self::$cache = array();
			}
		}

		/**
		 * Re-arm the daily job every time the general settings are saved (the send hour
		 * may have changed, or the chain may have been lost).
		 *
		 * @param mixed $old Old value.
		 * @param mixed $new New value.
		 */
		public static function reschedule_on_save( $old, $new ) {
			WCCC_Plugin::ensure_schedule( true );
		}

		/**
		 * Name of the shop currency as WooCommerce shows it (for example "تومان").
		 *
		 * @return string
		 */
		public static function currency_name() {
			$code = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
			$all  = function_exists( 'get_woocommerce_currencies' ) ? get_woocommerce_currencies() : array();
			return ( '' !== $code && isset( $all[ $code ] ) ) ? (string) $all[ $code ] : (string) $code;
		}

		/**
		 * Labels of the four wallet texts.
		 *
		 * @return array<string, string>
		 */
		public static function template_labels() {
			return array(
				'tmpl_cashback'       => __( 'Cashback SMS', 'wc-customer-club' ),
				'tmpl_referrer'       => __( 'Referrer reward SMS', 'wc-customer-club' ),
				'tmpl_invitee'        => __( 'Invited friend gift SMS', 'wc-customer-club' ),
				'tmpl_manual'         => __( 'Manual credit SMS', 'wc-customer-club' ),
				'tmpl_first_purchase' => __( 'First purchase: your referral code', 'wc-customer-club' ),
			);
		}

		/**
		 * Option name of a group.
		 *
		 * @param string $group referrals|sms|general.
		 * @return string
		 */
		public static function option_name( $group ) {
			$map = array(
				'referrals' => WCCC_Plugin::OPTION_REFERRALS,
				'sms'       => WCCC_Plugin::OPTION_SMS,
				'general'   => WCCC_Plugin::OPTION_GENERAL,
			);
			return isset( $map[ $group ] ) ? $map[ $group ] : '';
		}

		/**
		 * Default values.
		 *
		 * @param string $group referrals|sms|general.
		 * @return array
		 */
		public static function defaults( $group ) {
			switch ( $group ) {
				case 'referrals':
					return array(
						'enabled'             => 0,
						'link_after_purchase' => 1,
						'reward_referrer'     => 50000.0,
						'reward_invitee'      => 50000.0,
						'min_order_amount'    => 100000.0,
						'reward_order_status' => 'wc-completed',
						'expire_days'         => 30,
						'cookie_days'         => 30,
						'daily_cap'           => 5,
						'total_cap'           => 1000000.0,
						'block_same_phone'    => 1,
						'check_same_address'  => 0,
						'clawback'            => 0,
					);
				case 'sms':
					return array(
						'wallet_sms_enabled'    => 1,
						'occasion_sms_enabled'  => 1,
						'occasion_optin_default' => 0,
						'unsubscribe_suffix'    => '',
						'tmpl_cashback'         => '{name} عزیز، {amount} بابت خرید شما به کیف پولتان اضافه شد. موجودی: {balance}',
						'tmpl_referrer'         => '{name} عزیز، دوستتان خرید کرد و {amount} به کیف پول شما اضافه شد.',
						'tmpl_invitee'          => '{name} عزیز، {amount} هدیه خوش‌آمدگویی به کیف پولتان اضافه شد.',
						'tmpl_manual'           => '{name} عزیز، {amount} توسط فروشگاه به کیف پولتان اضافه شد. موجودی: {balance}',
						'tmpl_first_purchase'  => '{name} عزیز، خرید شما ثبت شد. کد معرفی شما: {referral_code}. با آن دوستان را دعوت کنید؛ با اولین خرید هر دوست، {amount} کیف پول شما و {amount} کیف پول دوستتان شارژ می‌شود. لینک: {referral_link}',
						'first_purchase_sms_delay' => 60,
					);
				case 'general':
					return array(
						'occasion_hour'  => 9,
						'occasion_batch' => 200,
					);
			}
			return array();
		}

		/**
		 * All values of a group (stored values merged over the defaults).
		 *
		 * @param string $group referrals|sms|general.
		 * @return array
		 */
		public static function all( $group ) {
			if ( isset( self::$cache[ $group ] ) ) {
				return self::$cache[ $group ];
			}
			$stored = get_option( self::option_name( $group ), array() );
			if ( ! is_array( $stored ) ) {
				$stored = array();
			}
			self::$cache[ $group ] = wp_parse_args( $stored, self::defaults( $group ) );
			return self::$cache[ $group ];
		}

		/**
		 * Forget the cached values (after the upgrade routine rewrote a group).
		 */
		public static function flush() {
			self::$cache = array();
		}

		/**
		 * One setting value.
		 *
		 * @param string $group referrals|sms|general.
		 * @param string $key   Setting key.
		 * @return mixed
		 */
		public static function get( $group, $key ) {
			$all = self::all( $group );
			return array_key_exists( $key, $all ) ? $all[ $key ] : null;
		}

		/**
		 * Variables each template may use.
		 *
		 * @return array<string, string[]>
		 */
		public static function template_variables() {
			return array(
				'tmpl_cashback'       => array( 'name', 'amount', 'balance', 'site_name' ),
				'tmpl_referrer'       => array( 'name', 'amount', 'balance', 'site_name', 'referral_link' ),
				'tmpl_invitee'        => array( 'name', 'amount', 'balance', 'site_name', 'referral_link' ),
				'tmpl_manual'         => array( 'name', 'amount', 'balance', 'site_name' ),
				'tmpl_first_purchase' => array( 'name', 'amount', 'balance', 'site_name', 'referral_code', 'referral_link' ),
				'occasion'            => array( 'name', 'site_name', 'occasion' ),
			);
		}

		/**
		 * Register the three option groups and their fields.
		 */
		public function register() {
			register_setting(
				self::GROUP_REFERRALS,
				WCCC_Plugin::OPTION_REFERRALS,
				array(
					'type'              => 'array',
					'default'           => self::defaults( 'referrals' ),
					'sanitize_callback' => array( $this, 'sanitize_referrals' ),
					'show_in_rest'      => false,
				)
			);
			register_setting(
				self::GROUP_SMS,
				WCCC_Plugin::OPTION_SMS,
				array(
					'type'              => 'array',
					'default'           => self::defaults( 'sms' ),
					'sanitize_callback' => array( $this, 'sanitize_sms' ),
					'show_in_rest'      => false,
				)
			);
			register_setting(
				self::GROUP_GENERAL,
				WCCC_Plugin::OPTION_GENERAL,
				array(
					'type'              => 'array',
					'default'           => self::defaults( 'general' ),
					'sanitize_callback' => array( $this, 'sanitize_general' ),
					'show_in_rest'      => false,
				)
			);

			add_settings_section( 'wccc_referrals_main', '', '__return_false', 'wccc-referrals' );
			add_settings_section( 'wccc_sms_head', '', '__return_false', 'wccc-sms' );
			add_settings_section( 'wccc_sms_main', '', '__return_false', 'wccc-sms' );
			add_settings_section( 'wccc_sms_pattern_note', '', array( $this, 'render_pattern_note' ), 'wccc-sms' );
			add_settings_section( 'wccc_sms_occasions', '', '__return_false', 'wccc-sms' );
			add_settings_section( 'wccc_general_main', '', '__return_false', 'wccc-general' );

			$labels = self::template_labels();
			$unit   = self::currency_name();

			$referrals = array(
				'enabled'             => array( 'checkbox', __( 'Enable friend referrals', 'wc-customer-club' ), __( 'When off, referral links, cookies, manual entry and reward payments are all paused.', 'wc-customer-club' ) ),
				'link_after_purchase' => array( 'checkbox', __( 'Issue the invitation link only after the first purchase', 'wc-customer-club' ), __( 'When on (recommended), the invitation link and the referral code are issued only after one of the customer\'s orders is really completed ("Completed"), no matter at which status the reward is paid. Until then the customer sees a clear notice instead of the link; an order that is on hold or being processed does not hand out the code. The referrer form on the account page stays available until the first order. Protects against fake accounts that only collect rewards.', 'wc-customer-club' ) ),
				'reward_referrer'     => array( 'amount', sprintf( __( 'Referrer reward (%s)', 'wc-customer-club' ), $unit ), __( 'Amount added to the wallet of the person who sent the invitation, after the invited friend\'s first qualifying order.', 'wc-customer-club' ) ),
				'reward_invitee'      => array( 'amount', sprintf( __( 'Invited friend\'s gift (%s)', 'wc-customer-club' ), $unit ), __( 'Welcome gift added to the invited friend\'s wallet with the same order. Both amounts are paid only once.', 'wc-customer-club' ) ),
				'min_order_amount'    => array( 'amount', sprintf( __( 'Minimum order amount (%s)', 'wc-customer-club' ), $unit ), __( 'Orders below this total (after discounts and refunds) do not trigger any reward.', 'wc-customer-club' ) ),
				'reward_order_status' => array( 'order_status', __( 'Order status that pays the reward', 'wc-customer-club' ), __( 'The reward is paid when the invited friend\'s order reaches this status. This is only the payment rule of the reward: the invitation link and the referral-code SMS always wait for the really completed order ("Completed"), because an earlier status can still be cancelled.', 'wc-customer-club' ) ),
				'expire_days'         => array( 'int', __( 'Referral validity (days)', 'wc-customer-club' ), __( 'If the invited friend has no qualifying order within this period, the referral expires.', 'wc-customer-club' ), 1, 365 ),
				'cookie_days'         => array( 'int', __( 'Cookie lifetime (days)', 'wc-customer-club' ), __( 'How long a visitor keeps the referrer\'s identifier in the cookie after clicking the link.', 'wc-customer-club' ), 1, 365 ),
				'daily_cap'           => array( 'int', __( 'Daily referral limit', 'wc-customer-club' ), __( 'Maximum number of referrals recorded per referrer per day. 0 means unlimited.', 'wc-customer-club' ), 0, 100 ),
				'total_cap'           => array( 'amount', sprintf( __( 'Total reward cap per referrer (%s)', 'wc-customer-club' ), $unit ), __( 'Once a referrer has received this much, no further reward is paid to them (the invited friend still gets the gift). 0 means unlimited.', 'wc-customer-club' ), true ),
				'block_same_phone'    => array( 'checkbox', __( 'Block identical mobile numbers', 'wc-customer-club' ), __( 'A referral is rejected or cancelled when the referrer and the invited friend share a mobile number (billing phone and, with Pinova, the login mobile).', 'wc-customer-club' ) ),
				'check_same_address'  => array( 'checkbox', __( 'Block identical order addresses (optional)', 'wc-customer-club' ), __( 'Before paying, the billing address of the qualifying order is compared with the referrer\'s earlier orders; a match cancels the referral.', 'wc-customer-club' ) ),
				'clawback'            => array( 'checkbox', __( 'Take rewards back after a refund', 'wc-customer-club' ), __( 'When a paid referral\'s order is later fully refunded or cancelled, the rewards are debited from both wallets. Off by default.', 'wc-customer-club' ) ),
			);
			foreach ( $referrals as $key => $args ) {
				$cb     = array_shift( $args );
				$title  = array_shift( $args );
				$desc   = array_shift( $args );
				$params = array(
					'group'      => 'referrals',
					'key'        => $key,
					'type'       => $cb,
					'description' => $desc,
				);
				if ( $args ) {
					$params['extra'] = $args;
				}
				add_settings_field( 'wccc_ref_' . $key, $title, array( $this, 'render_field' ), 'wccc-referrals', 'wccc_referrals_main', $params );
			}

			$sms = array(
				'wallet_sms_enabled'     => array( 'checkbox', __( 'Wallet event SMS', 'wc-customer-club' ), __( 'One SMS for cashback, one for each referral reward and one for manual wallet credit by the store. Withdrawals and payments never send an SMS.', 'wc-customer-club' ) ),
				'tmpl_cashback'          => array( 'template', $labels['tmpl_cashback'], __( 'Sent after the cashback of a purchase is added to the wallet.', 'wc-customer-club' ) ),
				'tmpl_referrer'          => array( 'template', $labels['tmpl_referrer'], __( 'Sent to the referrer when their friend\'s first order pays the reward.', 'wc-customer-club' ) ),
				'tmpl_invitee'           => array( 'template', $labels['tmpl_invitee'], __( 'Sent to the invited friend with the same order.', 'wc-customer-club' ) ),
				'tmpl_manual'            => array( 'template', $labels['tmpl_manual'], __( 'Sent when the store adds credit to a customer\'s wallet by hand.', 'wc-customer-club' ) ),
				'tmpl_first_purchase'    => array( 'template', $labels['tmpl_first_purchase'], __( 'Sent once when the first order of a customer who has not bought before is really completed ("Completed"): their referral code plus both reward amounts, so they start inviting friends. Earlier statuses (processing, on-hold, …) do not send it, because the order may still run into a problem or be cancelled — even when the reward is already paid. Only sent while invitation links are issued after the first purchase.', 'wc-customer-club' ) ),
				'occasion_sms_enabled'   => array( 'checkbox', __( 'Occasion and birthday SMS', 'wc-customer-club' ), __( 'Daily job at the configured hour (Tehran time). Only customers who have not opted out receive these messages.', 'wc-customer-club' ) ),
				'occasion_optin_default' => array( 'checkbox', __( 'Occasion SMS on by default', 'wc-customer-club' ), __( 'Initial state for customers who never chose. When off, messages are only sent after the customer turns the option on in the account details form.', 'wc-customer-club' ) ),
				'unsubscribe_suffix'     => array( 'text', __( 'Unsubscribe line', 'wc-customer-club' ), __( 'Optional text appended to every occasion SMS, for example the opt-out line of your SMS panel such as "لغو 11".', 'wc-customer-club' ) ),
			);
			// Sent as its own row right after the first-purchase card: the delivery
			// delay belongs to that message, not to the occasion group.
			$sms['first_purchase_sms_delay'] = array( 'int', __( 'Send delay of the first-purchase SMS (minutes)', 'wc-customer-club' ), __( 'How long after the customer\'s first order is really completed ("Completed") the referral-code SMS is sent. The message is reserved at that moment and only its delivery waits. 0 sends it right away. Example: 60 sends it one hour after the purchase.', 'wc-customer-club' ), 0, 10080 );
			foreach ( $sms as $key => $args ) {
				$cb     = array_shift( $args );
				$title  = array_shift( $args );
				$desc   = array_shift( $args );
				// Head: the master checkbox. Main: the wallet text cards plus the
				// delay of the first-purchase message. Occasions: everything of the
				// occasion SMS group, below the pattern note.
				if ( 'wallet_sms_enabled' === $key ) {
					$section = 'wccc_sms_head';
				} elseif ( in_array( $key, array( 'tmpl_cashback', 'tmpl_referrer', 'tmpl_invitee', 'tmpl_manual', 'tmpl_first_purchase', 'first_purchase_sms_delay' ), true ) ) {
					$section = 'wccc_sms_main';
				} else {
					$section = 'wccc_sms_occasions';
				}
				// The delay row is a plain number field: it must stay outside the card
				// grid of the text templates, so pass its min/max like the general tab does.
				$field_args = array(
					'group'       => 'sms',
					'key'         => $key,
					'type'        => $cb,
					'description' => $desc,
				);
				if ( $args ) {
					$field_args['extra'] = $args;
				}
				add_settings_field(
				'wccc_sms_' . $key,
				$title,
				array( $this, 'render_field' ),
				'wccc-sms',
				$section,
				$field_args
				);
			}

			$general = array(
				'occasion_hour'  => array( 'int', __( 'Occasion SMS send hour', 'wc-customer-club' ), __( 'Hour of the day (0–23) in Tehran time at which the daily job runs.', 'wc-customer-club' ), 0, 23 ),
				'occasion_batch' => array( 'int', __( 'Maximum SMS per run', 'wc-customer-club' ), __( 'Each run sends at most this many occasion messages; the rest follow in an automatic next run.', 'wc-customer-club' ), 1, 1000 ),
			);
			foreach ( $general as $key => $args ) {
				$cb     = array_shift( $args );
				$title  = array_shift( $args );
				$desc   = array_shift( $args );
				add_settings_field(
				'wccc_gen_' . $key,
				$title,
				array( $this, 'render_field' ),
				'wccc-general',
				'wccc_general_main',
				array(
					'group'       => 'general',
					'key'         => $key,
					'type'        => $cb,
					'description' => $desc,
					'extra'       => $args,
				)
				);
			}
		}

		/**
		 * Render one settings field.
		 *
		 * @param array $args Field arguments.
		 */
		public function render_field( $args ) {
			$group = $args['group'];
			$key   = $args['key'];
			$type  = $args['type'];
			$value = self::get( $group, $key );
			$name  = self::option_name( $group ) . '[' . $key . ']';
			$extra = isset( $args['extra'] ) ? $args['extra'] : array();
			$desc  = '<p class="description">' . wp_kses_post( $args['description'] ) . '</p>';

			switch ( $type ) {
				case 'checkbox':
					printf(
						'<label><input type="checkbox" name="%1$s" value="1" %2$s /> %3$s</label>',
						esc_attr( $name ),
						checked( (int) $value, 1, false ),
						esc_html__( 'Enabled', 'wc-customer-club' )
					);
					break;
				case 'order_status':
					echo '<select name="' . esc_attr( $name ) . '">';
					foreach ( wc_get_order_statuses() as $status_key => $status_label ) {
						printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $status_key ), selected( (string) $value, $status_key, false ), esc_html( $status_label ) );
					}
					echo '</select>';
					break;
				case 'template':
					$allowed = self::template_variables();
					$allowed = isset( $allowed[ $key ] ) ? $allowed[ $key ] : array();
					printf( '<div class="wccc-template" data-max="%1$d">', 600 );
					printf( '<textarea class="large-text wccc-tmpl" rows="3" name="%1$s" data-key="%2$s">%3$s</textarea>', esc_attr( $name ), esc_attr( $key ), esc_textarea( $value ) );
					echo '<div class="wccc-tmpl-tools">';
					foreach ( $allowed as $variable ) {
						printf( '<button type="button" class="button wccc-var" data-var="%1$s">{%1$s}</button>', esc_attr( $variable ) );
					}
					echo '<span class="wccc-count"></span></div>';
					echo '<p><button type="button" class="button wccc-test" data-template="' . esc_attr( $key ) . '">' . esc_html__( 'Send a test message to my mobile', 'wc-customer-club' ) . '</button></p>';
					echo '<div class="wccc-preview-wrap"><strong>' . esc_html__( 'Preview:', 'wc-customer-club' ) . '</strong> <span class="wccc-preview"></span></div>';
					echo '</div>';
					break;
				case 'text':
					printf( '<input type="text" name="%1$s" value="%2$s" class="regular-text" maxlength="100" />', esc_attr( $name ), esc_attr( (string) $value ) );
					break;
				default:
					$is_amount = 'amount' === $type;
					$atts      = array(
						'type'  => $is_amount ? 'text' : 'number',
						'name'  => $name,
						'value' => $is_amount ? (string) $this->decimal_text( $value ) : (string) (int) $value,
						'class' => $is_amount ? 'regular-text wccc-amount' : 'small-text',
					);
					if ( ! $is_amount ) {
						$atts['min'] = isset( $extra[0] ) ? (int) $extra[0] : 0;
						$atts['max'] = isset( $extra[1] ) ? (int) $extra[1] : 999999;
					}
					echo '<input ' . $this->html_atts( $atts ) . ' />';
					break;
			}

			echo $desc; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from wp_kses_post above.
		}

		/**
		 * The note between the wallet text cards and the occasion rows: how to write
		 * a text that matches a Melipayamak "shared service number" pattern.
		 *
		 * Verified in the SMS plugin 7.3.3, src/Gateways/MeliPayamak.php: a line of
		 * the form @code@value;value##shared is sent through the BaseServiceNumber
		 * API with the values as the pattern parameters; links are refused there.
		 */
		public function render_pattern_note() {
			// A pattern line is typed exactly like this and is Latin only: the SMS
			// plugin reads it as code plus parameters, so nothing in it is translated.
			$pattern = '@patternid@{name};{amount};{balance}##shared';
			$short   = '@patternid@{name};{amount}##shared';
			echo '<div class="wccc-pattern-note">';
			echo '<p class="wccc-pattern-title">' . esc_html__( 'Using a Melipayamak pattern (shared service number)?', 'wc-customer-club' ) . '</p>';
			echo '<p>' . esc_html__( 'Melipayamak can send from its own shared service number when you do not have one. Write the pattern in the Melipayamak panel, then write the text of each message here in this form:', 'wc-customer-club' ) . '</p>';
			echo '<code class="wccc-pattern-code">' . esc_html( $pattern ) . '</code>';
			printf(
				/* translators: 1: patternid, 2: {name}, 3: {amount}, 4: {balance}, 5: short example, 6: ##shared, 7: {referral_link} */
				'<p class="description">' . esc_html__( 'Replace %1$s with the code of your pattern in the Melipayamak panel. %2$s, %3$s and %4$s are filled in by the club before the message leaves and are passed to Melipayamak as the parameters of your pattern, in this order. Use only as many parameters as your pattern has; a pattern with two parameters takes %5$s. The ending %6$s tells the SMS plugin that this is a pattern line. Melipayamak does not accept links inside a pattern, so leave %7$s out of a pattern text.', 'wc-customer-club' ) . '</p>',
				'<code>patternid</code>',
				'<code>{name}</code>',
				'<code>{amount}</code>',
				'<code>{balance}</code>',
				'<code>' . esc_html( $short ) . '</code>',
				'<code>##shared</code>',
				'<code>{referral_link}</code>'
			);
			echo '</div>';
		}

		/**
		 * Build an attribute string.
		 *
		 * @param array $atts Attributes.
		 * @return string
		 */
		private function html_atts( $atts ) {
			$out = '';
			foreach ( $atts as $name => $value ) {
				$out .= ' ' . sanitize_key( $name ) . '="' . esc_attr( $value ) . '"';
			}
			return ltrim( $out );
		}

		/**
		 * Render a float without useless decimals.
		 *
		 * @param float $value Value.
		 * @return string
		 */
		private function decimal_text( $value ) {
			$value = (float) $value;
			return ( floor( $value ) === $value ) ? (string) (int) $value : (string) $value;
		}

		/**
		 * Report one invalid field.
		 *
		 * @param string $key     Field key.
		 * @param string $message Persian error message.
		 */
		private function error( $key, $message ) {
			add_settings_error( 'wccc', 'wccc_' . $key, $message, 'error' );
		}

		/**
		 * Validate an integer.
		 *
		 * @param array  $out   Output array (previous values).
		 * @param array  $input Raw input.
		 * @param string $key   Key.
		 * @param int    $min   Minimum.
		 * @param int    $max   Maximum.
		 * @param string $label Human label for the error message.
		 */
		private function validate_int( &$out, $input, $key, $min, $max, $label ) {
			$raw = isset( $input[ $key ] ) ? WCCC_Format::latin_digits( wp_unslash( $input[ $key ] ) ) : '';
			if ( '' === $raw || ! preg_match( '/^\d+$/', $raw ) || (int) $raw < $min || (int) $raw > $max ) {
				$this->error(
					$key,
					sprintf(
						/* translators: 1: field label, 2: minimum, 3: maximum */
						__( '"%1$s" must be a whole number between %2$s and %3$s. The previous value was kept.', 'wc-customer-club' ),
						$label,
						number_format_i18n( $min ),
						number_format_i18n( $max )
					)
				);
				return;
			}
			$out[ $key ] = (int) $raw;
		}

		/**
		 * Validate a non-negative amount.
		 *
		 * @param array  $out   Output array (previous values).
		 * @param array  $input Raw input.
		 * @param string $key   Key.
		 * @param string $label Human label for the error message.
		 */
		private function validate_amount( &$out, $input, $key, $label ) {
			$raw = isset( $input[ $key ] ) ? WCCC_Format::parse_amount( wp_unslash( $input[ $key ] ) ) : null;
			if ( null === $raw ) {
				$this->error(
					$key,
					sprintf(
						/* translators: %s: field label */
						__( '"%s" must be a non-negative number. The previous value was kept.', 'wc-customer-club' ),
						$label
					)
				);
				return;
			}
			$out[ $key ] = round( (float) $raw, wc_get_price_decimals() );
		}

		/**
		 * Validate an SMS template: plain text, not empty, known variables only.
		 *
		 * @param array  $out   Output array (previous values).
		 * @param array  $input Raw input.
		 * @param string $key   Key.
		 * @param string $label Human label for the error message.
		 */
		private function validate_template( &$out, $input, $key, $label ) {
			$allowed = self::template_variables();
			$allowed = isset( $allowed[ $key ] ) ? $allowed[ $key ] : array();
			$text    = self::clean_template( isset( $input[ $key ] ) ? $input[ $key ] : '', $allowed, $error );
			if ( null === $text ) {
				$this->error(
					$key,
					sprintf(
						/* translators: 1: field label, 2: reason */
						__( '"%1$s": %2$s. The previous text was kept.', 'wc-customer-club' ),
						$label,
						$error
					)
				);
				return;
			}
			$out[ $key ] = $text;
		}

		/**
		 * Clean one SMS text: a single plain-text line with known variables only.
		 *
		 * @param mixed    $raw     Submitted text.
		 * @param string[] $allowed Allowed variable names.
		 * @param string   $error   Receives a message when the text is rejected.
		 * @return string|null The clean text, or null when it is rejected.
		 */
		public static function clean_template( $raw, array $allowed, &$error ) {
			$error = '';
			$text  = ( isset( $raw ) && is_scalar( $raw ) ) ? wp_strip_all_tags( (string) wp_unslash( $raw ) ) : '';
			$text  = trim( (string) preg_replace( '/[\r\n]+/', ' ', $text ) );

			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
			if ( '' === $text || $length > 600 ) {
				$error = __( 'The text cannot be empty or longer than 600 characters', 'wc-customer-club' );
				return null;
			}

			$allowed = array_map(
				function ( $name ) {
					return '{' . $name . '}';
				},
				$allowed
			);
			preg_match_all( '/\{[^{}]*\}/', $text, $matches );
			$unknown = array_diff( $matches[0], $allowed );
			if ( $unknown ) {
				$error = sprintf(
					/* translators: %s: list of unknown variables */
					__( 'It contains unknown variable(s): %s', 'wc-customer-club' ),
					implode( '، ', $unknown )
				);
				return null;
			}
			return $text;
		}

		/**
		 * Sanitize the referrals tab.
		 *
		 * @param mixed $input Raw input.
		 * @return array
		 */
		public function sanitize_referrals( $input ) {
			$input = is_array( $input ) ? $input : array();
			$out   = self::all( 'referrals' );

			$out['enabled']            = empty( $input['enabled'] ) ? 0 : 1;
			$out['link_after_purchase'] = empty( $input['link_after_purchase'] ) ? 0 : 1;
			$out['block_same_phone']   = empty( $input['block_same_phone'] ) ? 0 : 1;
			$out['check_same_address'] = empty( $input['check_same_address'] ) ? 0 : 1;
			$out['clawback']           = empty( $input['clawback'] ) ? 0 : 1;

			$this->validate_amount( $out, $input, 'reward_referrer', __( 'Referrer reward', 'wc-customer-club' ) );
			$this->validate_amount( $out, $input, 'reward_invitee', __( 'Invited friend\'s gift', 'wc-customer-club' ) );
			$this->validate_amount( $out, $input, 'min_order_amount', __( 'Minimum order amount', 'wc-customer-club' ) );
			$this->validate_amount( $out, $input, 'total_cap', __( 'Total reward cap', 'wc-customer-club' ) );
			$this->validate_int( $out, $input, 'expire_days', 1, 365, __( 'Referral validity', 'wc-customer-club' ) );
			$this->validate_int( $out, $input, 'cookie_days', 1, 365, __( 'Cookie lifetime', 'wc-customer-club' ) );
			$this->validate_int( $out, $input, 'daily_cap', 0, 100, __( 'Daily referral limit', 'wc-customer-club' ) );

			$statuses = wc_get_order_statuses();
			$status   = isset( $input['reward_order_status'] ) ? sanitize_text_field( wp_unslash( $input['reward_order_status'] ) ) : '';
			if ( isset( $statuses[ $status ] ) ) {
				$out['reward_order_status'] = $status;
			} else {
				$this->error( 'reward_order_status', __( 'The selected order status is not valid. The previous value was kept.', 'wc-customer-club' ) );
			}

			return $out;
		}

		/**
		 * Sanitize the SMS tab.
		 *
		 * @param mixed $input Raw input.
		 * @return array
		 */
		public function sanitize_sms( $input ) {
			$input = is_array( $input ) ? $input : array();
			$out   = self::all( 'sms' );

			$out['wallet_sms_enabled']     = empty( $input['wallet_sms_enabled'] ) ? 0 : 1;
			$out['occasion_sms_enabled']   = empty( $input['occasion_sms_enabled'] ) ? 0 : 1;
			$out['occasion_optin_default'] = empty( $input['occasion_optin_default'] ) ? 0 : 1;

			$suffix = isset( $input['unsubscribe_suffix'] ) ? wp_strip_all_tags( (string) wp_unslash( $input['unsubscribe_suffix'] ) ) : '';
			$suffix = trim( (string) preg_replace( '/[\r\n]+/', ' ', $suffix ) );
			$len    = function_exists( 'mb_strlen' ) ? mb_strlen( $suffix, 'UTF-8' ) : strlen( $suffix );
			if ( $len > 100 ) {
				$this->error( 'unsubscribe_suffix', __( 'The unsubscribe line cannot be longer than 100 characters. The previous text was kept.', 'wc-customer-club' ) );
			} else {
				$out['unsubscribe_suffix'] = $suffix;
			}

			$this->validate_template( $out, $input, 'tmpl_cashback', __( 'Cashback SMS', 'wc-customer-club' ) );
			$this->validate_template( $out, $input, 'tmpl_referrer', __( 'Referrer reward SMS', 'wc-customer-club' ) );
			$this->validate_template( $out, $input, 'tmpl_invitee', __( 'Invited friend gift SMS', 'wc-customer-club' ) );
			$this->validate_template( $out, $input, 'tmpl_manual', __( 'Manual credit SMS', 'wc-customer-club' ) );
			$this->validate_template( $out, $input, 'tmpl_first_purchase', __( 'First purchase: your referral code', 'wc-customer-club' ) );
			$this->validate_int( $out, $input, 'first_purchase_sms_delay', 0, 10080, __( 'Send delay of the first-purchase SMS (minutes)', 'wc-customer-club' ) );

			return $out;
		}

		/**
		 * Sanitize the general tab.
		 *
		 * @param mixed $input Raw input.
		 * @return array
		 */
		public function sanitize_general( $input ) {
			$input = is_array( $input ) ? $input : array();
			$out   = self::all( 'general' );

			$this->validate_int( $out, $input, 'occasion_hour', 0, 23, __( 'Occasion SMS send hour', 'wc-customer-club' ) );
			$this->validate_int( $out, $input, 'occasion_batch', 1, 1000, __( 'Maximum SMS per run', 'wc-customer-club' ) );

			return $out;
		}
	}
}
