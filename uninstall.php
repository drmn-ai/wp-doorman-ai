<?php
/**
 * Removes Doorman.ai's tables and settings when the plugin is deleted, on every site of a network.
 *
 * @package DoormanAi
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/** Removes one site's tables, settings, visitor requests, alerts and sign-in transients. */
function doorman_ai_uninstall_site(): void {
	global $wpdb;
	foreach ( array( 'sessions', 'jtis', 'conversations', 'events', 'requests', 'grants', 'codes', 'tokens', 'bindings', 'leads' ) as $doorman_ai_table ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}doormanai_{$doorman_ai_table}" );
	}
	delete_option( 'doorman_ai_settings' );
	delete_option( 'doorman_ai_db_version' );
	delete_option( 'doorman_ai_migrated' );
	delete_option( 'doorman_ai_visitor_requests' );
	delete_option( 'doorman_ai_provider_health' );
	delete_option( 'doorman_ai_provider_alerts' );
	delete_option( 'doorman_ai_usage' );
	wp_clear_scheduled_hook( 'doorman_ai_provider_probe' );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'doorman\\_ai\\_alert\\_mail\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%dai\\_signin\\_%' OR option_name LIKE '\\_transient\\_timeout\\_dai\\_signin\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $doorman_ai_site ) {
		switch_to_blog( (int) $doorman_ai_site );
		doorman_ai_uninstall_site();
		restore_current_blog();
	}
} else {
	doorman_ai_uninstall_site();
}
// User meta is shared by the whole network.
delete_metadata( 'user', 0, 'doorman_ai_alert_dismissed', '', true );
// Site transients are network-wide. Leave a new generation in place so a lookup that
// started with no generation cannot write the release cache back after this cleanup.
set_site_transient( 'doorman_ai_github_release_gen', 'g' . bin2hex( random_bytes( 8 ) ), 30 * DAY_IN_SECONDS );
delete_site_transient( 'doorman_ai_github_release' );
