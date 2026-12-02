<?php
/**
 * Checks and repairs DooRMaN.ai's database tables.
 *
 * A table can go missing or keep an old layout, for example when two page loads moved Open
 * Concierge's tables at the same moment (fixed in 0.2.1). Repair creates what is missing, drops a
 * broken table that holds only short-lived records, and sets any other broken table aside under a
 * new name, so its data is kept, before creating a fresh one.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

use DoormanAi\Core\Schema;

final class Tables {

	/** What the last repair did, for the settings page. */
	public const REPORT_OPTION = 'doorman_ai_table_repairs';

	/**
	 * @return array<string,array<int,string>|null> Table => missing columns, or null when the table is missing.
	 */
	public static function problems(): array {
		global $wpdb;
		$prefix = $wpdb->prefix . 'doormanai_';
		$found  = array();
		foreach ( Schema::TABLES as $table ) {
			$found[ $table ] = self::exists( $prefix . $table ) ? self::columns( $prefix . $table ) : null;
		}
		return Schema::problems( $found );
	}

	/**
	 * Brings every table to the current layout.
	 *
	 * @return bool True when every table is in place afterwards.
	 */
	public static function repair(): bool {
		global $wpdb;
		$prefix = $wpdb->prefix . 'doormanai_';
		$notes  = array();
		$before = self::problems();
		foreach ( $before as $table => $missing ) {
			if ( null === $missing ) {
				continue; // Created below.
			}
			$name = $prefix . $table;
			if ( in_array( $table, Schema::EPHEMERAL, true ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				$wpdb->query( "DROP TABLE `{$name}`" );
				$notes[] = sprintf( 'Rebuilt %s, which was missing %s.', $name, implode( ', ', $missing ) );
				continue;
			}
			$aside = substr( $name . '_old_' . gmdate( 'YmdHis' ), 0, 64 );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$name}` RENAME TO `{$aside}`" );
			$notes[] = sprintf( 'Set %1$s aside as %2$s, because it was missing %3$s, and started a new one.', $name, $aside, implode( ', ', $missing ) );
		}
		foreach ( Schema::statements( $prefix, $wpdb->get_charset_collate() ) as $statement ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $statement );
		}
		$left = self::problems();
		foreach ( array_keys( array_filter( $before, 'is_null' ) ) as $table ) {
			if ( ! array_key_exists( $table, $left ) ) {
				$notes[] = sprintf( 'Created %s, which was missing.', $prefix . $table );
			}
		}
		if ( $notes ) {
			update_option( self::REPORT_OPTION, array( 'time' => time(), 'notes' => $notes ), false );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'DooRMaN.ai: ' . implode( ' ', $notes ) );
		}
		if ( $left ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'DooRMaN.ai: could not repair tables ' . implode( ', ', array_keys( $left ) ) . ': ' . $wpdb->last_error );
		}
		return ! $left;
	}

	/**
	 * Runs $job while holding the database lock that table moves and repairs share, so only one
	 * page load changes the tables at a time. Returns false, without running $job, when another holds it.
	 */
	public static function locked( callable $job ): bool {
		global $wpdb;
		$lock = $wpdb->prefix . 'doormanai_tables';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return false;
		}
		try {
			$job();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		return true;
	}

	public static function exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$name = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return is_string( $name ) && 0 === strcasecmp( $name, $table );
	}

	/** @return array<int,string> */
	private static function columns( string $table ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_map( 'strval', (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ) );
	}
}
