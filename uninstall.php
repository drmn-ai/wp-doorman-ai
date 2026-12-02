<?php
/**
 * Removes DooRMaN.ai's tables and settings when the plugin is deleted.
 *
 * @package DoormanAi
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'sessions', 'jtis', 'conversations', 'events', 'requests' ) as $doorman_ai_table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}doormanai_{$doorman_ai_table}" );
}
delete_option( 'doorman_ai_settings' );
delete_option( 'doorman_ai_db_version' );
delete_option( 'doorman_ai_migrated' );
