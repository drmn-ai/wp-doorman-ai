<?php
/**
 * Moves an Open Concierge install over to Doorman.ai, the plugin's new name.
 *
 * WordPress treats the renamed plugin as a new one, so on a site that ran Open Concierge this
 * copies its settings and renames its tables, once, after Open Concierge is deactivated. Open
 * Concierge's own settings stay where they were, and deleting Open Concierge later removes only those.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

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

	/**
	 * Runs the move once, when there is something to move and Open Concierge no longer runs.
	 *
	 * Several page loads can arrive here at the same moment right after Open Concierge is
	 * deactivated. Before 0.2.1 they each moved the tables, and one could drop the table another
	 * had just moved into place. A database lock now lets one load do the move while the others skip it.
	 */
	public static function maybeRun(): void {
		if ( get_option( self::DONE_OPTION ) || self::legacyActive() ) {
			return;
		}
		Tables::locked(
			static function (): void {
				global $wpdb;
				// The load that held the lock before this one may have finished the move.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::DONE_OPTION ) ) ) {
					return;
				}
				$legacy = get_option( self::LEGACY_OPTION, null );
				if ( is_array( $legacy ) && false === get_option( Plugin::OPTION, false ) ) {
					add_option( Plugin::OPTION, $legacy );
				}
				self::moveTables();
				if ( false !== get_option( self::LEGACY_DB_OPTION, false ) ) {
					delete_option( self::LEGACY_DB_OPTION ); // Its tables are gone, so Open Concierge rebuilds them if it is ever turned back on.
				}
				update_option( self::DONE_OPTION, DOORMAN_AI_VERSION, false );
				delete_option( Plugin::DB_VERSION_OPTION ); // Check the moved tables on this load.
			}
		);
	}

	/**
	 * Moves each Open Concierge table into Doorman.ai's name, unless Doorman.ai already has data there.
	 * Also called by repair, to adopt an Open Concierge table left behind next to a missing one.
	 * Callers hold the tables lock.
	 */
	public static function moveTables(): void {
		global $wpdb;
		if ( self::legacyActive() ) {
			return;
		}
		foreach ( Schema::TABLES as $table ) {
			$old = $wpdb->prefix . self::LEGACY_TABLES . $table;
			$new = $wpdb->prefix . 'doormanai_' . $table;
			if ( ! Tables::exists( $old ) ) {
				continue;
			}
			if ( Tables::exists( $new ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new}`" ) > 0 ) {
					continue; // Doorman.ai already has its own data here, so leave both tables alone.
				}
				// Swap in one statement, so there is never a moment with no table under the new name.
				$spare = substr( $new . '_empty_' . gmdate( 'YmdHis' ), 0, 64 );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				if ( false !== $wpdb->query( "RENAME TABLE `{$new}` TO `{$spare}`, `{$old}` TO `{$new}`" ) ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
					$wpdb->query( "DROP TABLE IF EXISTS `{$spare}`" );
				}
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
		}
	}

	/** Asks the admin to deactivate Open Concierge, which Doorman.ai replaces. */
	public static function notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Doorman.ai is the new name of Open Concierge. Deactivate Open Concierge to finish the switch: Doorman.ai then takes over its settings and conversation log, and starts answering visitors and agents.', 'doorman-ai' ) . '</p></div>';
	}
}
