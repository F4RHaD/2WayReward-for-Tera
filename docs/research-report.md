# Research notes — verified names from real plugin sources

All names below were read in the source of the CURRENT official versions (downloaded 2026-12-07).
Rule from the spec: never guess a hook/function name; only use what was seen in source.

Downloaded copies live under /home/z/my-project/research/src-* (read-only reference, never executed).

| Plugin | Version | Source |
|---|---|---|
| TeraWallet (Wallet for WooCommerce) | 1.7.5 | https://downloads.wordpress.org/plugin/woo-wallet.1.7.5.zip |
| ووکامرس فارسی (Persian WooCommerce) | 10.0.7 | https://woocommerce.ir/wp-content/uploads/persian-woocommerce10.0.7.zip |
| افزونه پیامک ووکامرس (Persian WooCommerce SMS) | 7.3.3 | https://woocommerce.ir/wp-content/uploads/persian-woocommerce-sms7.3.3.zip |
| پینوا (Pinova) | 1.3.0 | https://woocommerce.ir/wp-content/uploads/pinova.1.3.0.zip |
| WooCommerce | 11.4.0-beta.1 (zip from wp.org) | https://downloads.wordpress.org/plugin/woocommerce.zip |

Note: persian-woocommerce, persian-woocommerce-sms and pinova are "temporarily closed" on wordpress.org
since 2026-11-28 pending review (api.wordpress.org/plugins/info), official zips are hosted on woocommerce.ir.

## TeraWallet 1.7.5  (woo-wallet/includes/class-woo-wallet-wallet.php = "wallet.php")

- Main accessor: `woo_wallet()` (woo-wallet.php:65).
- Credit: `woo_wallet()->wallet->credit( $user_id, $amount, $details, $args = null )` (wallet.php:680).
  Debit:  `woo_wallet()->wallet->debit( $user_id, $amount, $details, $args = null )` (wallet.php:694).
  Returns transaction id (int) or false. IMPORTANT: 4th param is an ARRAY (legacy positional action_type is gone).
  `$args` keys seen in source: 'currency', 'for' (stored as transaction meta `_type`), 'category' (column),
  'order_id', 'blog_id', 'date', 'created_by'. Amount is in the currency given by $args['currency'] (or active currency).
- Debit is refused (false) when balance is insufficient, wallet locked (`is_wallet_account_locked($user_id)`), lock timeout.
- Balance: `woo_wallet()->wallet->get_wallet_balance( $user_id, 'edit' )` raw float; `'view'` returns wc_price HTML (wallet.php:120).
- Transaction hook (wallet.php:2686, inside the per-user DB lock!):
  `do_action( 'woo_wallet_transaction_recorded', $transaction_id, $user_id, $stored_amount, $type )`
  4 args; `$type` is 'credit'|'debit'; `$stored_amount` = stored (base currency) amount.
  Also fired by transfer() (wallet.php:2345/2347) and import (helper/woo-wallet-util.php:1922).
- Transaction row: `get_wallet_transaction( $transaction_id )` (helper/woo-wallet-util.php:1381) -> object with
  `category`, `type`, `amount`, `currency`, `details`, `deleted`, `created_by` ... (SELECT *).
- Transaction meta: `get_wallet_transaction_meta( $transaction_id, $meta_key, $default = false )` (util:558).
- Category resolution (wallet.php:2376): category = $args['category'] if set, else $args['for'], else 'other'.
- Cashback (order cashback): `'for' => 'cashback'` -> category 'cashback' (wallet.php:1195 and 1250).
  Fires only when order reaches the statuses configured in TeraWallet (hook `woocommerce_order_status_{status}` priority 12).
- Admin manual credit: `category => 'adjustment'` (class-woo-wallet-admin.php:914 and
  admin/class-woo-wallet-balance-details.php:492), followed by `do_action( 'woo_wallet_admin_adjust_balance', $transaction_id )`.
- Category registry filter: `woo_wallet_transaction_types` (helper/woo-wallet-transaction-types.php:112) — a plugin can
  register its own category label (slug <= 32 chars).
- TeraWallet has its OWN referral action (includes/actions/class-woo-wallet-action-referrals.php): query var `wwref`
  (filter `woo_wallet_referral_handel`), cookie `woo_wallet_referral_browser`, enabled flag = option
  `_wallet_settings_actions` -> key `referrals__enabled` == 'yes'. It rewards only the referrer. Must not be enabled together.
- User deletion: TeraWallet hooks `deleted_user`.

## Persian WooCommerce SMS 7.3.3 (persian-woocommerce-sms/src/Helper.php)

- Accessor: `PWSMS()` (also `PWooSMS()`) returns `PW\PWSMS\Helper` (WoocommerceIR_SMS.php:71 / :83).
- Send: `PWSMS()->send_sms( array $data )` (Helper.php:1520). Keys: 'message' (string), 'mobile' (string|array),
  optional 'post_id', 'type'. Returns `true` on success, otherwise a string error message (plugin core checks `=== true`).
  `SendSMS()` is deprecated (Helper.php:1514). Message goes through `esc_textarea()`.
- Validates numbers: `PWSMS()->validate_mobile( string $mobile ): bool` (Helper.php:1356) — accepts 09xxxxxxxxx / +989xxxxxxxxx.
- `PWSMS()->modify_mobile( $mobile )` (Helper.php:1397). NOTE: '989121234567' (no +, no leading 0) becomes '0989...'
  so we must normalise to 09xxxxxxxxx ourselves before calling.
- If no gateway is configured, send_sms returns the error string 'ابتدا وبسرویس ارسال پیامک را ...' (Helper.php:1592).
- Gateway "pwsms.log" (src/Gateways/Logger.php) only writes a log file and returns true — useful for staging.
- The plugin keeps its own archive of every sent SMS (Archive::insert_record).

## Persian WooCommerce 10.0.7 (persian-woocommerce)

- Accessor: `PW()` -> `Persian_Woocommerce_Core` (woocommerce-persian.php:39).
- It does NOT define its own global Jalali functions. Its date tool (include/tools/class-date.php) uses the library it
  ships and autoloads (vendor/autoload.php is required in the plugin main file):
  `Morilog\Jalali\CalendarUtils` v3.5.0 (vendor/morilog/jalali/src/CalendarUtils.php):
    `CalendarUtils::toJalali($gy,$gm,$gd)` -> [jy, jm, jd]        (line 51)
    `CalendarUtils::toGregorian($jy,$jm,$jd)` -> [gy, gm, gd]      (line 68)
    `CalendarUtils::isValidateJalaliDate($jy,$jm,$jd)` -> bool     (line 102)
    `CalendarUtils::jalaliMonthLength($jy,$jm)`                    (line 141)
- No birthday field exists in this plugin (searched "birth|تولد|birthday|dob" in all non-vendor files).
- Jalali date picker (include/tools/class-datepicker.php) is ADMIN ONLY: enqueued on product/order/coupon/report
  screens via admin_enqueue_scripts. Not available for front-end forms -> use three dropdowns (spec fallback).
- Currencies (include/class-currencies.php): adds IRT (تومان), IRHT, IRR (ریال), IRHR with symbols; x10 conversion
  is applied only to schema/structured data. Prices are stored in the shop currency unit as-is.
  `wc_price` output digits are converted to Persian digits by the plugin (include/tools/class-price.php:17,67).

## Pinova 1.3.0 (pinova/src)

- Creates users with `wp_insert_user()` in `Pinova\Services\UserService::create()` (src/Services/UserService.php:225),
  with `user_login` = sanitised mobile and meta `created_by = 'pinova'`; so WordPress `user_register` fires normally.
  Afterwards fires its own action `pinova/user_registered` (UserService.php:236).
- `pinova_mobile` is a VIRTUAL meta key: served by filter `get_user_metadata`
  (src/Integrations/Wordpress/Load.php:35,62) -> `UserService::get_mobile( $user_id )`. It is not in the usermeta table.
- `Pinova\Services\UserService::get_mobile( int $user_id ): ?string` (UserService.php:100) — reads user_login if it is a
  valid mobile, else the keys of option `advanced.mobile_possible_meta_keys` (default digits_phone, digits_phone_no).
- WooCommerce integration (src/Integrations/Woocommerce/Customer.php:17): on `pinova/user_registered` writes
  `billing_phone` = mobile with '+98' replaced by '0'.
- Adds its own mobile field to the Edit Account form (src/Integrations/Woocommerce/Account.php).
- Requires PHP 8.1 (its own header).

## WooCommerce + Action Scheduler (bundled in woocommerce/packages/action-scheduler/functions.php)

- `as_schedule_recurring_action( $timestamp, $interval_in_seconds, $hook, $args = array(), $group_id = '' )` (line 122)
- `as_next_scheduled_action( $hook, $args = null, $group = '' )` (line 346)
- `as_unschedule_action( $hook, $args = array(), $group = '' )` (line 267)
- `as_unschedule_all_actions( $hook = '', $args = array(), $group = '' )` (line 312) — empty hook + group cancels the group.
- `as_enqueue_async_action( $hook, $args = array(), $group = '' )` (line 19)
- Account endpoint: `woocommerce_account_{key}_endpoint` (includes/wc-template-functions.php:3893);
  `woocommerce_get_query_vars` (class-wc-query.php:242); `woocommerce_account_menu_items` (wc-account-functions.php:138).
- Edit-account form: `woocommerce_edit_account_form_start` (templates/myaccount/form-edit-account.php:31),
  `woocommerce_edit_account_form` (line 88).
- Save: `woocommerce_save_account_details_errors` (ref array &$errors, &$user) (class-wc-form-handler.php:733),
  `woocommerce_save_account_details( $user_id )` (line 782).
- `woocommerce_created_customer( $customer_id, $new_customer_data, $password_generated )` (wc-user-functions.php:198).
- Orders: `woocommerce_order_status_changed( $order_id, $from, $to, $order )` (class-wc-order.php:509);
  dynamic `woocommerce_order_status_{to}` and `woocommerce_order_status_{from}_to_{to}` (lines 488, 508);
  `woocommerce_order_refunded( $order_id, $refund_id )` (wc-order-functions.php:777).
- HPOS: `Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( $feature_id, $plugin_file, $positive_compatibility = true )`
  (src/Internal/Features/FeaturesController.php:1021), declared on `before_woocommerce_init` (class-woocommerce.php:1058).
- `wc_get_account_endpoint_url( $endpoint )` (wc-account-functions.php:192); `wc_get_order_statuses()` (wc-order-functions.php:105).
