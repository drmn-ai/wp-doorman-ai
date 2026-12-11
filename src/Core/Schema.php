<?php
declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/** The tables the core needs. Written in MySQL's dialect, which WordPress and most PHP platforms use. */
final class Schema {

	public const TABLES = array( 'sessions', 'jtis', 'conversations', 'events', 'requests', 'grants', 'codes', 'tokens', 'bindings', 'leads' );

	/** The columns each table must have. A table missing any of them is rebuilt (see the platform's repair). */
	public const COLUMNS = array(
		'sessions'      => array( 'id', 'skey', 'client_id', 'sub', 'agent_id', 'ended', 'created_at' ),
		'jtis'          => array( 'jkey', 'expires' ),
		'conversations' => array( 'id', 'owner_key', 'client_id', 'client_name', 'version', 'parent_id', 'working', 'handoff', 'responder', 'closed', 'context', 'lock_until', 'created_at', 'updated_at' ),
		'events'        => array( 'seq', 'conversation_id', 'event_id', 'type', 'body', 'created_at' ),
		'requests'      => array( 'seq', 'rkey', 'conversation_id', 'path', 'body_hash', 'kind', 'status', 'acted' ),
		'grants'        => array( 'id', 'refresh_hash', 'client_id', 'client_name', 'account', 'scopes', 'revoked', 'created_at', 'used_at' ),
		'codes'         => array( 'ckey', 'kind', 'user_key', 'client_id', 'client_name', 'scopes', 'granted', 'account', 'redirect_uri', 'challenge', 'status', 'grant_id', 'polled_at', 'poll_interval', 'expires', 'created_at' ),
		'tokens'        => array( 'thash', 'grant_id', 'scopes', 'expires' ),
		'bindings'      => array( 'conversation_id', 'account', 'scopes', 'created_at' ),
		'leads'         => array( 'id', 'name', 'email', 'summary', 'page', 'channel', 'mailed', 'created_at' ),
	);

	/**
	 * Tables that hold only short-lived records, so a broken one can be dropped and recreated empty.
	 * Losing `tokens` only makes Personal Agents refresh their access tokens; losing `codes` ends sign-ins in progress.
	 */
	public const EPHEMERAL = array( 'jtis', 'codes', 'tokens' );

	/**
	 * What is wrong with the tables, given the columns each one has (null when the table is missing).
	 *
	 * @param array<string,array<int,string>|null> $found Table name without prefix => its column names.
	 * @return array<string,array<int,string>|null> Table => missing columns, or null when the whole table is missing.
	 */
	public static function problems( array $found ): array {
		$problems = array();
		foreach ( self::COLUMNS as $table => $columns ) {
			$have = $found[ $table ] ?? null;
			if ( null === $have ) {
				$problems[ $table ] = null;
				continue;
			}
			$missing = array_values( array_diff( $columns, array_map( 'strtolower', $have ) ) );
			if ( $missing ) {
				$problems[ $table ] = $missing;
			}
		}
		return $problems;
	}

	/** @return array<int,string> */
	public static function statements( string $prefix, string $suffix = '' ): array {
		return array(
			"CREATE TABLE IF NOT EXISTS {$prefix}sessions (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				skey CHAR(64) NOT NULL,
				client_id TEXT NOT NULL,
				sub TEXT NOT NULL,
				agent_id TEXT NOT NULL,
				ended TINYINT NOT NULL DEFAULT 0,
				created_at BIGINT NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY skey (skey)
			) {$suffix}",
			"CREATE TABLE IF NOT EXISTS {$prefix}jtis (
				jkey CHAR(64) NOT NULL,
				expires BIGINT NOT NULL,
				PRIMARY KEY (jkey)
			) {$suffix}",
			"CREATE TABLE IF NOT EXISTS {$prefix}conversations (
				id VARCHAR(64) NOT NULL,
				owner_key CHAR(64) NOT NULL,
				client_id TEXT NOT NULL,
				client_name TEXT NOT NULL,
				version VARCHAR(8) NOT NULL,
				parent_id VARCHAR(64) NOT NULL DEFAULT '',
				working TINYINT NOT NULL DEFAULT 0,
				handoff VARCHAR(16) NOT NULL DEFAULT 'none',
				responder VARCHAR(16) NOT NULL DEFAULT 'agent',
				closed TINYINT NOT NULL DEFAULT 0,
				context LONGTEXT NOT NULL,
				lock_until BIGINT NOT NULL DEFAULT 0,
				created_at BIGINT NOT NULL,
				updated_at BIGINT NOT NULL,
				PRIMARY KEY (id),
				KEY owner_key (owner_key),
				KEY parent_id (parent_id)
			) {$suffix}",
			"CREATE TABLE IF NOT EXISTS {$prefix}events (
				seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				conversation_id VARCHAR(64) NOT NULL,
				event_id VARCHAR(64) NOT NULL,
				type VARCHAR(32) NOT NULL,
				body LONGTEXT NOT NULL,
				created_at BIGINT NOT NULL,
				PRIMARY KEY (seq),
				UNIQUE KEY event_id (event_id),
				KEY conversation_id (conversation_id)
			) {$suffix}",
			"CREATE TABLE IF NOT EXISTS {$prefix}requests (
				seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				rkey CHAR(64) NOT NULL,
				conversation_id VARCHAR(64) NOT NULL,
				path VARCHAR(191) NOT NULL,
				body_hash CHAR(64) NOT NULL,
				kind VARCHAR(16) NOT NULL,
				status SMALLINT NOT NULL,
				acted TINYINT NOT NULL DEFAULT 0,
				PRIMARY KEY (seq),
				UNIQUE KEY rkey (rkey),
				KEY conversation_id (conversation_id)
			) {$suffix}",
			// A Personal Agent's access to one account: what the User approved, and its refresh token's hash.
			"CREATE TABLE IF NOT EXISTS {$prefix}grants (
				id VARCHAR(64) NOT NULL,
				refresh_hash CHAR(64) NOT NULL,
				client_id TEXT NOT NULL,
				client_name TEXT NOT NULL,
				account BIGINT UNSIGNED NOT NULL,
				scopes VARCHAR(500) NOT NULL,
				revoked TINYINT NOT NULL DEFAULT 0,
				created_at BIGINT NOT NULL,
				used_at BIGINT NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY refresh_hash (refresh_hash),
				KEY account (account)
			) {$suffix}",
			// Sign-ins in progress: authorization codes (Direct Sign-In) and device codes (Device Sign-In).
			"CREATE TABLE IF NOT EXISTS {$prefix}codes (
				ckey CHAR(64) NOT NULL,
				kind VARCHAR(8) NOT NULL,
				user_key CHAR(64) NOT NULL DEFAULT '',
				client_id TEXT NOT NULL,
				client_name TEXT NOT NULL,
				scopes VARCHAR(500) NOT NULL,
				granted VARCHAR(500) NOT NULL DEFAULT '',
				account BIGINT UNSIGNED NOT NULL DEFAULT 0,
				redirect_uri TEXT NOT NULL,
				challenge VARCHAR(128) NOT NULL DEFAULT '',
				status VARCHAR(16) NOT NULL,
				grant_id VARCHAR(64) NOT NULL DEFAULT '',
				polled_at BIGINT NOT NULL DEFAULT 0,
				poll_interval INT NOT NULL DEFAULT 5,
				expires BIGINT NOT NULL,
				created_at BIGINT NOT NULL,
				PRIMARY KEY (ckey),
				KEY user_key (user_key)
			) {$suffix}",
			// Access tokens, by the hash of the token.
			"CREATE TABLE IF NOT EXISTS {$prefix}tokens (
				thash CHAR(64) NOT NULL,
				grant_id VARCHAR(64) NOT NULL,
				scopes VARCHAR(500) NOT NULL,
				expires BIGINT NOT NULL,
				PRIMARY KEY (thash),
				KEY grant_id (grant_id)
			) {$suffix}",
			// The account a conversation uses, once a signed-in request has continued it (spec 8.2).
			"CREATE TABLE IF NOT EXISTS {$prefix}bindings (
				conversation_id VARCHAR(64) NOT NULL,
				account BIGINT UNSIGNED NOT NULL,
				scopes VARCHAR(500) NOT NULL,
				created_at BIGINT NOT NULL,
				PRIMARY KEY (conversation_id)
			) {$suffix}",
			// Leads the assistant passes to the site owner (name, email, summary). Kept until the plugin is deleted.
			"CREATE TABLE IF NOT EXISTS {$prefix}leads (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(100) NOT NULL,
				email VARCHAR(200) NOT NULL,
				summary TEXT NOT NULL,
				page VARCHAR(500) NOT NULL DEFAULT '',
				channel VARCHAR(16) NOT NULL DEFAULT 'web',
				mailed TINYINT NOT NULL DEFAULT 0,
				created_at BIGINT NOT NULL,
				PRIMARY KEY (id),
				KEY created_at (created_at)
			) {$suffix}",
		);
	}
}
