<?php
/**
 * Removes Open Concierge's tables and settings when the plugin is deleted.
 *
 * @package OpenConcierge
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'sessions', 'jtis', 'conversations', 'events', 'requests' ) as $open_concierge_table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}openconcierge_{$open_concierge_table}" );
}
delete_option( 'open_concierge_settings' );
delete_option( 'open_concierge_db_version' );
