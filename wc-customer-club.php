<?php
/**
 * Plugin Name:       Customer Club for WooCommerce (باشگاه مشتریان)
 * Description:       لایه بازاریابی برای فروشگاه ووکامرس فارسی: معرفی دوستان با پاداش کیف پول (TeraWallet)، پیامک رویدادهای کیف پول و پیامک مناسبت‌ها و تولد.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Customer Club
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wc-customer-club
 * Domain Path:       /languages
 *
 * «باشگاه مشتریان» افزونه‌ای سبک و امن است که به‌عنوان یک لایه بازاریابی روی
 * فروشگاه ووکامرس فارسی (واحد تومان) کار می‌کند. ساخت کیف پول، محاسبه کش‌بک
 * و ارسال پیامک کار افزونه‌های دیگر است؛ این افزونه فقط به آن‌ها وصل می‌شود:
 * TeraWallet برای کیف پول، «افزونه پیامک ووکامرس» برای ارسال پیامک،
 * «ووکامرس فارسی» برای تبدیل تاریخ شمسی و «پینوا» برای ورود کاربران.
 *
 * @package WCCC\CustomerClub
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/class-wccc-plugin.php';

WCCC_Plugin::boot( __FILE__ );
