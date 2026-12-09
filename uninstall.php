<?php
/**
 * Uninstall: removes every trace of the plugin.
 *
 * WordPress runs this file only when the plugin is deleted on the "Plugins" page.
 * Switching the plugin off (deactivation) keeps all data.
 *
 * Removed: the plugin's settings, its two tables, the user and order meta it
 * created, its log rows and its scheduled jobs.
 * Wallet balances and wallet transactions belong to TeraWallet and are not touched.
 *
 * @package WCCC\CustomerClub
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once dirname( __FILE__ ) . '/includes/class-wccc-deps.php';
require_once dirname( __FILE__ ) . '/includes/class-wccc-install.php';

if ( is_multisite() ) {
	// The tables and settings are per site, so every site of the network is cleaned.
	$wccc_sites = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( (array) $wccc_sites as $wccc_site_id ) {
		switch_to_blog( (int) $wccc_site_id );
		WCCC_Install::delete_everything();
		restore_current_blog();
	}
} else {
	WCCC_Install::delete_everything();
}
