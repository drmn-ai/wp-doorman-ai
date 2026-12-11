<?php
/**
 * Integration tests for the move from Open Concierge, the table repair, the provider check on activation and the alert emails, against a real
 * WordPress and MySQL or MariaDB: php tests/wordpress/run.php /path/to/wordpress
 *
 * Use a throwaway WordPress with Doorman.ai active and Open Concierge inactive. The tests drop and
 * recreate Doorman.ai's and Open Concierge's tables there.
 */

declare(strict_types=1);

use DoormanAi\Core\ProviderError;
use DoormanAi\Core\Schema;
use DoormanAi\WordPress\Plugin;
use DoormanAi\WordPress\ProviderHealth;
use DoormanAi\WordPress\Tables;

$wp_dir = $argv[1] ?? '';
if ( ! is_file( $wp_dir . '/wp-load.php' ) ) {
	fwrite( STDERR, "Usage: php tests/wordpress/run.php /path/to/wordpress\n" );
	exit( 2 );
}
require $wp_dir . '/wp-load.php';
if ( ! class_exists( Tables::class ) || defined( 'OPEN_CONCIERGE_VERSION' ) ) {
	fwrite( STDERR, "Activate Doorman.ai and deactivate Open Concierge in that WordPress first.\n" );
	exit( 2 );
}

$failures = 0;
$count    = 0;
function check( bool $ok, string $name ): void {
	global $failures, $count;
	++$count;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
	if ( ! $ok ) {
		++$failures;
	}
}

/** Runs $n page loads at the same moment, each in its own PHP process. */
function page_loads( int $n ): void {
	global $wp_dir;
	$procs = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$procs[] = proc_open( array( PHP_BINARY, __DIR__ . "/load.php", $wp_dir ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	}
	foreach ( $procs as $proc ) {
		proc_close( $proc );
	}
}

function q( string $sql ) {
	global $wpdb;
	return $wpdb->get_var( $sql ); // phpcs:ignore
}

function option( string $name ): ?string {
	global $wpdb;
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	return null === $value ? null : (string) $value;
}

function set_option( string $name, ?string $value ): void {
	global $wpdb;
	$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
	if ( null !== $value ) {
		$wpdb->insert( $wpdb->options, array( 'option_name' => $name, 'option_value' => $value, 'autoload' => 'off' ) );
	}
	wp_cache_flush();
}

function drop_all(): void {
	global $wpdb;
	foreach ( (array) $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}doormanai\\_%'" ) as $t ) {
		$wpdb->query( "DROP TABLE `{$t}`" );
	}
	foreach ( (array) $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}openconcierge\\_%'" ) as $t ) {
		$wpdb->query( "DROP TABLE `{$t}`" );
	}
}

function create( string $prefix ): void {
	global $wpdb;
	foreach ( Schema::statements( $prefix, $wpdb->get_charset_collate() ) as $sql ) {
		$wpdb->query( $sql );
	}
}

/** What an Open Concierge 0.1 site holds before the switch: rows in every table. */
function seed_legacy( string $prefix ): array {
	global $wpdb;
	$now = time();
	for ( $i = 1; $i <= 3; $i++ ) {
		$wpdb->insert( $prefix . 'sessions', array( 'skey' => hash( 'sha256', "s{$i}" ), 'client_id' => 'https://agent.example/agent.json', 'sub' => "u{$i}", 'agent_id' => '', 'ended' => 0, 'created_at' => $now ) );
		$wpdb->insert( $prefix . 'jtis', array( 'jkey' => hash( 'sha256', "j{$i}" ), 'expires' => $now + 600 ) );
		$wpdb->insert( $prefix . 'conversations', array( 'id' => "cnv_{$i}", 'owner_key' => hash( 'sha256', "o{$i}" ), 'client_id' => 'https://agent.example/agent.json', 'client_name' => 'Agent', 'version' => '1.0', 'context' => '{}', 'created_at' => $now, 'updated_at' => $now ) );
		$wpdb->insert( $prefix . 'events', array( 'conversation_id' => "cnv_{$i}", 'event_id' => "evt_{$i}", 'type' => 'message', 'body' => '{}', 'created_at' => $now ) );
		$wpdb->insert( $prefix . 'requests', array( 'rkey' => hash( 'sha256', "r{$i}" ), 'conversation_id' => "cnv_{$i}", 'path' => '/x', 'body_hash' => str_repeat( 'a', 64 ), 'kind' => 'message', 'status' => 202 ) );
	}
	return array_fill_keys( array( 'sessions', 'jtis', 'conversations', 'events', 'requests' ), 3 );
}

function healthy(): bool {
	wp_cache_flush();
	return array() === Tables::problems();
}

global $wpdb;
$new    = $wpdb->prefix . 'doormanai_';
$legacy = $wpdb->prefix . 'openconcierge_';

// 1. Many page loads at once right after Open Concierge is deactivated. 0.2.0 dropped tables here.
for ( $round = 1; $round <= 5; $round++ ) {
	drop_all();
	create( $legacy );
	$rows = seed_legacy( $legacy );
	create( $new ); // Doorman.ai's activation created empty tables while Open Concierge was still active.
	set_option( 'doorman_ai_migrated', null );
	set_option( 'doorman_ai_db_version', '1' );
	page_loads( 16 );
	page_loads( 1 ); // The next visit, once the move is done.
	$kept = true;
	foreach ( $rows as $table => $n ) {
		$kept = $kept && (int) q( "SELECT COUNT(*) FROM `{$new}{$table}`" ) === $n;
	}
	check( healthy(), "round {$round}: 16 simultaneous page loads leave all five tables in place" );
	check( $kept, "round {$round}: every Open Concierge row was moved" );
	check( '0' === q( "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE '{$wpdb->prefix}openconcierge\\_%'" ), "round {$round}: no Open Concierge table is left behind" );
	check( null !== option( 'doorman_ai_migrated' ), "round {$round}: the move is recorded as done" );
}

// 2. Moved, version 1 recorded, and the jtis table gone.
drop_all();
create( $new );
seed_legacy( $new );
$wpdb->query( "DROP TABLE `{$new}jtis`" );
set_option( 'doorman_ai_migrated', '0.2.0' );
set_option( 'doorman_ai_db_version', '1' );
page_loads( 1 );
check( healthy(), 'a site upgraded from 0.2.0 with its jtis table missing gets it back on the next page load' );
check( '5' === option( 'doorman_ai_db_version' ), 'the table version is recorded as 5 once every table is in place' );
check( 3 === (int) q( "SELECT COUNT(*) FROM `{$new}conversations`" ), 'its conversations are kept' );

// 3. A table in an old layout: jtis is rebuilt, a table with conversation data is set aside, not dropped.
drop_all();
create( $new );
seed_legacy( $new );
$wpdb->query( "DROP TABLE `{$new}jtis`" );
$wpdb->query( "CREATE TABLE `{$new}jtis` (jti VARCHAR(255) NOT NULL, PRIMARY KEY (jti))" );
$wpdb->query( "ALTER TABLE `{$new}events` DROP INDEX event_id, DROP COLUMN event_id" );
set_option( 'doorman_ai_db_version', '1' );
page_loads( 4 );
page_loads( 1 );
$aside = (array) $wpdb->get_col( "SHOW TABLES LIKE '{$new}events\\_old\\_%'" );
check( healthy(), 'tables in an old layout are rebuilt' );
check( 1 === count( $aside ) && 3 === (int) q( "SELECT COUNT(*) FROM `{$aside[0]}`" ), 'the old events table is kept, with its rows, under a new name' );
check( is_array( get_option( Tables::REPORT_OPTION ) ), 'the repair is reported for the settings page' );
foreach ( $aside as $t ) {
	$wpdb->query( "DROP TABLE `{$t}`" );
}

// 4. An Open Concierge table left behind next to a missing one is adopted, not recreated empty.
drop_all();
create( $new );
$wpdb->query( "DROP TABLE `{$new}conversations`" );
create( $legacy );
seed_legacy( $legacy );
foreach ( array( 'sessions', 'jtis', 'events', 'requests' ) as $t ) {
	$wpdb->query( "DROP TABLE `{$legacy}{$t}`" );
}
set_option( 'doorman_ai_migrated', '0.2.0' );
set_option( 'doorman_ai_db_version', '1' );
page_loads( 1 );
check( healthy() && 3 === (int) q( "SELECT COUNT(*) FROM `{$new}conversations`" ), 'a leftover Open Concierge conversations table is moved into place' );

// 5. After 0.2.1: all five tables gone, version 2 recorded, and a lock
// row left by a page load that died mid-repair. The repair must not wait on GET_LOCK or on that row.
drop_all();
set_option( 'doorman_ai_migrated', '0.2.0' );
set_option( 'doorman_ai_db_version', '2' );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('doorman_ai_tables_lock', %s, 'no')", (string) ( time() - 600 ) ) );
page_loads( 8 );
page_loads( 1 );
check( healthy(), 'a site with all five tables missing gets them back, even with a stale lock row' );
check( null === option( 'doorman_ai_tables_lock' ), 'the lock row is cleared once the repair is done' );
check( null === option( Tables::ERROR_OPTION ), 'no database error is recorded when the repair works' );

// 6. A 0.2.2 site: the five tables in place, version 3 recorded. 0.3.0 adds the sign-in tables.
drop_all();
create( $new );
seed_legacy( $new );
foreach ( array( 'grants', 'codes', 'tokens', 'bindings' ) as $t ) {
	$wpdb->query( "DROP TABLE `{$new}{$t}`" );
}
set_option( 'doorman_ai_migrated', '0.2.0' );
set_option( 'doorman_ai_db_version', '3' );
page_loads( 4 );
page_loads( 1 );
check( healthy() && '5' === option( 'doorman_ai_db_version' ), 'a 0.2.2 site gets the sign-in tables and the leads table on the next page load' );
check( 3 === (int) q( "SELECT COUNT(*) FROM `{$new}conversations`" ) && 3 === (int) q( "SELECT COUNT(*) FROM `{$new}events`" ), 'its conversations are kept' );
check( array() === (array) $wpdb->get_col( "SHOW TABLES LIKE '{$new}%\\_old\\_%'" ), 'no table is set aside' );

// One outage sends one down email, even when a recovery came between its failures; a new outage
// of a lasting kind after a real recovery is emailed at once.
$saved_health = get_option( ProviderHealth::OPTION, null );
$saved_log    = get_option( ProviderHealth::LOG_OPTION, null );
$saved_set    = get_option( Plugin::OPTION, array() );
q( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'doorman\\_ai\\_alert\\_mail\\_%'" );
wp_cache_flush();
delete_option( ProviderHealth::OPTION );
update_option( Plugin::OPTION, array_merge( (array) $saved_set, array( 'alerts_enabled' => 1, 'alerts_email' => 'alerts@example.test', 'alerts_all_admins' => 0 ) ) );
$sent  = array();
$catch = function ( $null, $atts ) use ( &$sent ) {
	$sent[] = (string) $atts['subject'];
	return true;
};
add_filter( 'pre_wp_mail', $catch, 10, 2 );
$health = Plugin::instance()->health();
$credit = fn() => new ProviderError( 402, 'Your team has run out of credits', 'api.x.ai' );
$health->failed( $credit(), 'web' );                // Visitor A: the outage opens and its email goes out.
$in_flight = get_option( ProviderHealth::OPTION );  // Visitor B's request read the state here...
$health->succeeded( 'web' );                        // ...then someone else got an answer...
update_option( ProviderHealth::OPTION, $in_flight ); // ...and B's failure is recorded on what it read.
$health->failed( $credit(), 'web' );
check( 2 === count( $sent ), 'a failure recorded on an outage that already emailed sends no second down email, even after a recovery came between' );
$health->succeeded( 'web' );
$health->failed( $credit(), 'web' );
check( 3 === count( $sent ) && $health->broken(), 'a new credit outage after a recovery is emailed at once' );
$health->failed( $credit(), 'web' );
check( 3 === count( $sent ), 'and only once' );

// A failure that read the outage before a success ended it, and loses its write to that success,
// belongs to the old outage: it opens no new one and sends no second down email.
update_option( ProviderHealth::OPTION, array( 'broken' => false ), true );
q( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'doorman\\_ai\\_alert\\_mail\\_%'" );
wp_cache_flush();
$sent = array();
$health->failed( $credit(), 'web' );
$ended = false;
$heal  = function ( $sql ) use ( &$heal, &$ended, $health ) {
	if ( ! $ended && str_starts_with( ltrim( $sql ), 'UPDATE' ) && str_contains( $sql, "'" . ProviderHealth::OPTION . "'" ) ) {
		$ended = true;
		remove_filter( 'query', $heal );
		$health->succeeded( 'web' ); // Someone gets an answer while this failure is writing.
	}
	return $sql;
};
add_filter( 'query', $heal );
$health->failed( $credit(), 'web' );
remove_filter( 'query', $heal );
check( $ended && ! $health->broken() && 2 === count( $sent ) && str_contains( $sent[1], 'again' ), 'a failure that began before a recovery opens no new outage and sends no second down email' );
$sent = array();

// Two failures that open the outage at the same moment share it, and its one email.
update_option( ProviderHealth::OPTION, array( 'broken' => false ), true );
q( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'doorman\\_ai\\_alert\\_mail\\_%'" );
wp_cache_flush();
$sent   = array();
$opened = false;
$twin   = function ( $sql ) use ( &$twin, &$opened, $health, $credit ) {
	if ( ! $opened && str_starts_with( ltrim( $sql ), 'UPDATE' ) && str_contains( $sql, "'" . ProviderHealth::OPTION . "'" ) ) {
		$opened = true;
		remove_filter( 'query', $twin );
		$health->failed( $credit(), 'web' ); // Opens the outage while the other failure is writing.
	}
	return $sql;
};
add_filter( 'query', $twin );
$health->failed( $credit(), 'web' );
remove_filter( 'query', $twin );
check( $opened && 1 === count( $sent ) && $health->broken(), 'two failures opening the outage at the same moment send one down email' );
$health->succeeded( 'web' );
$sent = array();

// A chat failure and a voice failure at the same moment both count: the chat one is recorded
// while the voice one is writing, and the voice one then writes on top of it, not over it.
update_option( ProviderHealth::OPTION, array( 'broken' => false ), true );
$model = fn() => new ProviderError( 404, 'The model does not exist', 'api.x.ai' );
$fired = false;
$cut   = function ( $sql ) use ( &$cut, &$fired, $health, $model ) {
	if ( ! $fired && str_starts_with( ltrim( $sql ), 'UPDATE' ) && str_contains( $sql, "'" . ProviderHealth::OPTION . "'" ) ) {
		$fired = true;
		remove_filter( 'query', $cut );
		$health->failed( $model(), 'web' );
	}
	return $sql;
};
add_filter( 'query', $cut );
$health->failed( $model(), 'voice' );
remove_filter( 'query', $cut );
$caps = $health->state()['caps'];
sort( $caps );
check( $fired && array( 'text', 'voice' ) === $caps, 'chat and voice failing at the same moment both stay open' );
$health->succeeded( 'web' );
check( $health->broken(), 'chat answering again does not end the outage while voice still fails' );
$health->succeeded( 'voice' );
check( ! $health->broken(), 'it ends once voice answers too' );

// A failure whose outage a success ends while it is writing: dropped if that success covers it,
// counted if it is another capability's problem.
$ended = function ( string $channel ) use ( $health, $model ): bool {
	update_option( ProviderHealth::OPTION, array( 'since' => $health->state()['since'] ), true );
	$health->failed( $model(), 'web' );                // Chat's model is missing: an outage for chat.
	$fired = false;
	$heal  = function ( $sql ) use ( &$heal, &$fired, $health ) {
		if ( ! $fired && str_starts_with( ltrim( $sql ), 'UPDATE' ) && str_contains( $sql, "'" . ProviderHealth::OPTION . "'" ) ) {
			$fired = true;
			remove_filter( 'query', $heal );
			$health->succeeded( 'web' );               // Chat answers while this failure writes.
		}
		return $sql;
	};
	add_filter( 'query', $heal );
	$health->failed( $model(), $channel );
	remove_filter( 'query', $heal );
	return $fired;
};
check( $ended( 'web' ) && ! $health->broken(), 'a chat failure from before chat answered again opens no new outage' );
check( $ended( 'voice' ) && $health->broken() && array( 'voice' ) === $health->state()['caps'], 'a voice failure while chat recovers still opens an outage for voice' );
$health->succeeded( 'voice' );

// Ten writes in a row lost to other requests: the change is read and tried again, never forced
// over what they wrote. The last of them opens voice; it must still be open afterwards.
update_option( ProviderHealth::OPTION, array( 'broken' => true, 'kind' => 'model', 'channel' => 'web', 'since' => time(), 'last' => time(), 'streak' => 1, 'caps' => array() ), true );
$writes = 0;
$busy   = false;
$race   = function ( $sql ) use ( &$writes, &$busy, $wpdb ) {
	if ( $busy || $writes >= 60 || ! str_starts_with( ltrim( $sql ), 'UPDATE' ) || ! str_contains( $sql, "'" . ProviderHealth::OPTION . "'" ) ) {
		return $sql;
	}
	++$writes;
	$busy  = true;
	$other = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", ProviderHealth::OPTION ) ) );
	$other['last'] = (int) $other['last'] + 1;
	if ( 60 === $writes ) {
		$other['caps'] = array_values( array_unique( array_merge( (array) $other['caps'], array( 'voice' ) ) ) );
	}
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", maybe_serialize( $other ), ProviderHealth::OPTION ) );
	$busy = false;
	return $sql;
};
add_filter( 'query', $race );
$health->failed( $model(), 'web' );
remove_filter( 'query', $race );
wp_cache_flush();
$caps = $health->state()['caps'];
sort( $caps );
check( 60 === $writes && array( 'text', 'voice' ) === $caps, 'a change that loses sixty writes in a row still lands, and keeps what the other requests wrote' );
$health->succeeded( 'web' );
check( $health->broken(), 'so chat answering again still leaves voice open' );
// A recovery leaves the hourly check in place, so an outage that opens right after still has it.
update_option( ProviderHealth::OPTION, array( 'since' => $health->state()['since'] ) ); // Healthy, and the next outage still gets its own id.
wp_clear_scheduled_hook( ProviderHealth::PROBE_HOOK );
$health->failed( $credit(), 'web' );
$health->succeeded( 'web' );
check( ! $health->broken() && 1 === probe_events(), 'a recovery leaves the hourly check scheduled, for an outage that may open meanwhile' );
$health->failed( $credit(), 'web' );
check( $health->broken() && 1 === probe_events(), 'an outage that opens just after a recovery has one hourly check' );
$health->succeeded( 'web' );
wp_clear_scheduled_hook( ProviderHealth::PROBE_HOOK );

// A refused voice request keeps counting while chat answers, and the other way round.
update_option( ProviderHealth::OPTION, array( 'since' => $health->state()['since'] ) );
$refused = fn() => new ProviderError( 400, 'Invalid voice parameter', 'api.x.ai' );
for ( $i = 1; $i < ProviderHealth::STREAK; $i++ ) {
	$health->failed( $refused(), 'voice' );
	$health->succeeded( 'web' );
}
check( ! $health->broken(), 'voice refused twice, with chat answering between, is not yet an outage' );
$health->failed( $refused(), 'voice' );
check( $health->broken() && array( 'voice' ) === $health->state()['caps'], 'the third voice refusal opens an outage for voice, though chat answered in between' );
$health->succeeded( 'voice' );
check( ! $health->broken(), 'voice answering again ends it' );

// Once voice is switched off, voice's own outage no longer keeps the assistant down.
$saved_key = (array) get_option( Plugin::OPTION, array() );
update_option( Plugin::OPTION, array_merge( $saved_key, array( 'api_key' => 'test-key', 'voice_enabled' => 0 ) ) );
$answer = function ( $pre, $args, $url ) {
	return str_contains( (string) $url, 'chat/completions' )
		? array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array(), 'body' => wp_json_encode( array( 'choices' => array( array( 'message' => array( 'role' => 'assistant', 'content' => 'ready' ), 'finish_reason' => 'stop' ) ) ) ), 'cookies' => array() )
		: new WP_Error( 'blocked', 'No other request expected in the test' );
};
add_filter( 'pre_http_request', $answer, 10, 3 );
$before = count( $sent );
$health->failed( new ProviderError( 404, 'model grok-voice-x not found', 'api.x.ai' ), 'voice' );
check( $health->broken() && array( 'voice' ) === $health->state()['caps'], 'a missing voice model opens an outage for voice alone' );
$since  = (string) $health->state()['since'];
$result = $health->check( 'test' );
check( $result[0] && ! $health->broken(), 'Check again ends that outage once voice is switched off and chat answers' );
check( count( $sent ) === $before + 2 && str_contains( end( $sent ), 'again' ), 'and says so by email' );
$ups = array_values( array_filter( (array) get_option( ProviderHealth::LOG_OPTION, array() ), fn( $e ) => 'up' === ( $e['type'] ?? '' ) && $since === (string) ( $e['since'] ?? '' ) ) );
check( 1 === count( $ups ) && '1' === $ups[0]['mailed'], 'its recovery is logged once, with its email marked sent' );
remove_filter( 'pre_http_request', $answer, 10 );
update_option( Plugin::OPTION, $saved_key );

// "Check again" shows what that check found, even when another check ran in between.
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) ( $admins[0] ?? 1 ) );
$press = function () use ( $health ): string {
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'doorman_ai_recheck' );
	$stop                 = function ( $location ) {
		throw new RuntimeException( (string) $location );
	};
	add_filter( 'wp_redirect', $stop );
	try {
		$health->recheck();
	} catch ( RuntimeException $e ) {
		parse_str( (string) wp_parse_url( $e->getMessage(), PHP_URL_QUERY ), $query );
		return (string) ( $query['doorman_ai_checked'] ?? '' );
	} finally {
		remove_filter( 'wp_redirect', $stop );
		unset( $_REQUEST['_wpnonce'] );
	}
	return '';
};
$shown = function ( string $token ) use ( $health ): string {
	$_GET['doorman_ai_checked'] = $token;
	ob_start();
	$health->notice();
	unset( $_GET['doorman_ai_checked'] );
	return (string) ob_get_clean();
};
update_option( Plugin::OPTION, array_merge( $saved_key, array( 'api_key' => '' ) ) );
$no_key = $press();
update_option( Plugin::OPTION, array_merge( $saved_key, array( 'api_key' => 'test-key', 'voice_enabled' => 0 ) ) );
add_filter( 'pre_http_request', $answer, 10, 3 );
$health->check( 'probe' );                          // Another check answers before the page loads.
$works = $press();
remove_filter( 'pre_http_request', $answer, 10 );
set_transient( 'doorman_ai_provider_check', array( false, 'Something else failed.' ), 10 * MINUTE_IN_SECONDS );
$page = $shown( $no_key );
check( '' !== $no_key && str_contains( $page, 'notice-warning' ) && str_contains( $page, 'No API key' ) && ! str_contains( $page, 'notice-success' ), 'Check again with no API key says so, though a later check answered' );
$page = $shown( $works );
check( '' !== $works && str_contains( $page, 'notice-success' ) && ! str_contains( $page, 'Something else' ), 'Check again that answered says so, though a later check failed' );
check( '' === $shown( '0' ) && '' === $shown( '1' ), 'a link without a check of its own shows nothing' );

// Dismissing hides the outage the notice showed, never a newer one.
$dismiss = function ( int $since ) use ( $health ): void {
	$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'doorman_ai_dismiss_alert' );
	$_POST['since']          = (string) $since;
	$out                     = fn() => function () {
		throw new RuntimeException( 'done' );
	};
	add_filter( 'wp_die_handler', $out );
	add_filter( 'wp_die_ajax_handler', $out );
	try {
		$health->dismiss();
	} catch ( RuntimeException $e ) {
		unset( $e );
	} finally {
		remove_filter( 'wp_die_handler', $out );
		remove_filter( 'wp_die_ajax_handler', $out );
		unset( $_REQUEST['_ajax_nonce'], $_POST['since'] );
	}
};
delete_user_meta( get_current_user_id(), ProviderHealth::DISMISSED );
$health->failed( $credit(), 'web' );
$old = $health->state()['since'];
$health->succeeded( 'web' );
$health->failed( $credit(), 'web' );
$dismiss( $old );
check( '' === get_user_meta( get_current_user_id(), ProviderHealth::DISMISSED, true ), 'dismissing an older outage\'s notice leaves the newer one showing' );
$dismiss( $health->state()['since'] );
check( (int) get_user_meta( get_current_user_id(), ProviderHealth::DISMISSED, true ) === $health->state()['since'], 'dismissing the current notice hides it' );
$health->succeeded( 'web' );
delete_user_meta( get_current_user_id(), ProviderHealth::DISMISSED );
wp_set_current_user( 0 );
update_option( Plugin::OPTION, $saved_key );

// Opening an outage keeps the email notes of every outage a request may still be finishing: one
// whose next outage began less than an hour ago, however many outages came since. Older ones go.
$since   = (int) $since;
$notes   = fn( int $at ) => ProviderHealth::NOTED . $at;
$seed    = function ( int $at ) use ( $wpdb, $notes ) {
	q( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')", $notes( $at ) ) );
};
$ancient = $since - 3 * HOUR_IN_SECONDS;
$settled = $since - 2 * HOUR_IN_SECONDS;
$seed( $ancient );
$seed( $settled );
$seed( $since + 100 );
check( null !== option( $notes( $since ) ), 'the voice outage that just ended has its email note' );
$health->failed( $credit(), 'web' );                 // Outage B opens just after A (the voice outage)...
$health->succeeded( 'web' );                         // ...and ends...
$health->failed( $credit(), 'web' );                 // ...and C opens, while A's recovery may still be running.
check( null !== option( $notes( $since ) ), 'an outage two outages back keeps its note while its recovery may still be running' );
check( null !== option( $notes( $since + 100 ) ), 'a newer outage keeps its notes' );
check( null !== option( $notes( $settled ) ), 'the last outage before one that began over an hour ago keeps its note' );
check( null === option( $notes( $ancient ) ), 'older outages lose theirs' );
foreach ( array( $settled, $since + 100 ) as $at ) {
	delete_option( $notes( $at ) );
}
$health->succeeded( 'web' );

// Two requests adding to the alert list at the same moment both keep their entry.
$log    = new ReflectionMethod( ProviderHealth::class, 'log' );
$busy   = false;
$nested = function ( $sql ) use ( &$busy ) {
	global $wpdb;
	if ( ! $busy && str_starts_with( ltrim( $sql ), 'UPDATE' ) && str_contains( $sql, "'" . ProviderHealth::LOG_OPTION . "'" ) ) {
		$busy = true;
		$raw  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", ProviderHealth::LOG_OPTION ) );
		$all  = (array) maybe_unserialize( (string) $raw );
		array_unshift( $all, array( 'at' => '1', 'type' => 'down', 'kind' => 'rate', 'status' => '429', 'channel' => 'web', 'detail' => 'other request', 'host' => 'api.x.ai', 'since' => '1', 'mailed' => '' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", maybe_serialize( $all ), ProviderHealth::LOG_OPTION ) );
	}
	return $sql;
};
add_filter( 'query', $nested );
$log->invoke( $health, array( 'at' => '2', 'type' => 'down', 'kind' => 'credit', 'status' => '402', 'channel' => 'web', 'detail' => 'this request', 'host' => 'api.x.ai', 'since' => '2', 'mailed' => '' ) );
remove_filter( 'query', $nested );
wp_cache_flush();
$details = array_column( (array) get_option( ProviderHealth::LOG_OPTION, array() ), 'detail' );
check( $busy && in_array( 'other request', $details, true ) && in_array( 'this request', $details, true ), 'two alerts logged at the same moment are both kept' );

remove_filter( 'pre_wp_mail', $catch, 10 );
update_option( Plugin::OPTION, $saved_set );
foreach ( array( ProviderHealth::OPTION => $saved_health, ProviderHealth::LOG_OPTION => $saved_log ) as $name => $value ) {
	null === $value ? delete_option( $name ) : update_option( $name, $value );
}
q( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'doorman\\_ai\\_alert\\_mail\\_%'" );
wp_clear_scheduled_hook( ProviderHealth::PROBE_HOOK );
wp_cache_flush();

// Reactivating during an outage puts the hourly provider check back, once.
function probe_events(): int {
	$n = 0;
	foreach ( (array) _get_cron_array() as $hooks ) {
		$n += isset( $hooks[ ProviderHealth::PROBE_HOOK ] ) ? count( $hooks[ ProviderHealth::PROBE_HOOK ] ) : 0;
	}
	return $n;
}
$saved_health = get_option( ProviderHealth::OPTION, null );
update_option( ProviderHealth::OPTION, array( 'broken' => true, 'kind' => 'credit', 'status' => 402, 'channel' => 'chat', 'since' => time(), 'last' => time(), 'streak' => 3, 'caps' => array() ), true );
Plugin::deactivate();
check( 0 === probe_events(), 'deactivating clears the hourly provider check' );
Plugin::activate();
check( 1 === probe_events(), 'reactivating during an outage schedules the hourly provider check again' );
Plugin::activate();
check( 1 === probe_events(), 'activating again does not add a second provider check' );
update_option( ProviderHealth::OPTION, array( 'broken' => false ), true );
Plugin::deactivate();
Plugin::activate();
check( 0 === probe_events(), 'reactivating with the provider answering schedules no provider check' );
if ( null === $saved_health ) {
	delete_option( ProviderHealth::OPTION );
} else {
	update_option( ProviderHealth::OPTION, $saved_health, true );
}
delete_transient( 'doorman_ai_activated' );

// Leave a clean install behind.
drop_all();
set_option( 'doorman_ai_db_version', null );
set_option( Tables::REPORT_OPTION, null );
page_loads( 1 );
check( healthy(), 'a fresh install creates every table' );

echo "{$count} checks, {$failures} failed\n";
exit( $failures ? 1 : 0 );
