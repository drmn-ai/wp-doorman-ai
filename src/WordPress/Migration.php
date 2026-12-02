<?php
/**
 * Moves an Open Concierge install over to DooRMaN.ai, the plugin's new name.
 *
 * WordPress treats the renamed plugin as a new one, so on a site that ran Open Concierge this
 * copies its settings and renames its tables, once, after Open Concierge is deactivated. Open
 * Concierge's own settings stay where they were, and deleting Open Concierge later removes only those.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

use DoormanAi\Core\Schema;

final class Migration {

	public const DONE_OPTION       = 'doorman_ai_migrated';
	private const LEGACY_OPTION    = 'open_concierge_settings';
	private const LEGACY_TABLES    = 'openconcierge_';
	private const LEGACY_DB_OPTION = 'open_concierge_db_version';

	/** True while Open Concierge is still active, which defines this constant when it loads. */
	public static function legacyActive(): bool {
		return defined( 'OPEN_CONCIERGE_VERSION' );
	}

	/** Runs the move once, when there is something to move and Open Concierge no longer runs. */
	public static function maybeRun(): void {
		if ( get_option( self::DONE_OPTION ) || self::legacyActive() ) {
			return;
		}
		global $wpdb;
		$legacy = get_option( self::LEGACY_OPTION, null );
		if ( is_array( $legacy ) && false === get_option( Plugin::OPTION, false ) ) {
			add_option( Plugin::OPTION, $legacy );
		}
		foreach ( Schema::TABLES as $table ) {
			$old = $wpdb->prefix . self::LEGACY_TABLES . $table;
			$new = $wpdb->prefix . 'doormanai_' . $table;
			if ( ! self::tableExists( $old ) ) {
				continue;
			}
			if ( self::tableExists( $new ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new}`" ) > 0 ) {
					continue; // DooRMaN.ai already has its own data here, so leave both tables alone.
				}
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				$wpdb->query( "DROP TABLE `{$new}`" );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$old}` RENAME TO `{$new}`" );
		}
		if ( false !== get_option( self::LEGACY_DB_OPTION, false ) ) {
			delete_option( self::LEGACY_DB_OPTION ); // Its tables are gone, so Open Concierge rebuilds them if it is ever turned back on.
		}
		update_option( self::DONE_OPTION, DOORMAN_AI_VERSION, false );
	}

	/** Asks the admin to deactivate Open Concierge, which DooRMaN.ai replaces. */
	public static function notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'DooRMaN.ai is the new name of Open Concierge. Deactivate Open Concierge to finish the switch: DooRMaN.ai then takes over its settings and conversation log, and starts answering visitors and agents.', 'doorman-ai' ) . '</p></div>';
	}

	private static function tableExists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
