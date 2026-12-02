<?php
/**
 * Clean removal: drop the table, options and scheduled task. On a network, for every site.
 *
 * @package Trailbook
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-db.php';

/** Everything TrailBook stored on the current site. */
function trailbook_uninstall_site(): void {
	Trailbook\DB::drop_table();

	delete_option( 'trailbook_settings' );
	delete_option( 'trailbook_db_version' );
	wp_clear_scheduled_hook( 'trailbook_daily' );

	// Our place and name in the admin menu. The option is shared by all Quiet Plugins,
	// so only our own entry goes (and the option once it's empty).
	$menu = get_option( 'quiet_plugins_menu' );
	if ( is_array( $menu ) && isset( $menu['trailbook'] ) ) {
		unset( $menu['trailbook'] );
		if ( $menu ) {
			update_option( 'quiet_plugins_menu', $menu );
		} else {
			delete_option( 'quiet_plugins_menu' );
		}
	}
}

if ( is_multisite() ) {
	$trailbook_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $trailbook_sites as $trailbook_site_id ) {
		switch_to_blog( (int) $trailbook_site_id );
		trailbook_uninstall_site();
		restore_current_blog();
	}
} else {
	trailbook_uninstall_site();
}
