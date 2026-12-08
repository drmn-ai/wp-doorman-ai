<?php
/**
 * Removes Doorman.ai's tables and settings when the plugin is deleted.
 *
 * @package DoormanAi
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'sessions', 'jtis', 'conversations', 'events', 'requests', 'grants', 'codes', 'tokens', 'bindings' ) as $doorman_ai_table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}doormanai_{$doorman_ai_table}" );
}
delete_option( 'doorman_ai_settings' );
delete_option( 'doorman_ai_db_version' );
delete_option( 'doorman_ai_migrated' );
delete_option( 'doorman_ai_visitor_requests' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%dai\\_signin\\_%' OR option_name LIKE '\\_transient\\_timeout\\_dai\\_signin\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
