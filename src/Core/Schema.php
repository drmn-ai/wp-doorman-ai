<?php
declare(strict_types=1);

namespace DoormanAi\Core;

/** The tables the core needs. Written in MySQL's dialect, which WordPress and most PHP platforms use. */
final class Schema {

	public const TABLES = array( 'sessions', 'jtis', 'conversations', 'events', 'requests' );

	/** The columns each table must have. A table missing any of them is rebuilt (see the platform's repair). */
	public const COLUMNS = array(
		'sessions'      => array( 'id', 'skey', 'client_id', 'sub', 'agent_id', 'ended', 'created_at' ),
		'jtis'          => array( 'jkey', 'expires' ),
		'conversations' => array( 'id', 'owner_key', 'client_id', 'client_name', 'version', 'parent_id', 'working', 'handoff', 'responder', 'closed', 'context', 'lock_until', 'created_at', 'updated_at' ),
		'events'        => array( 'seq', 'conversation_id', 'event_id', 'type', 'body', 'created_at' ),
		'requests'      => array( 'seq', 'rkey', 'conversation_id', 'path', 'body_hash', 'kind', 'status', 'acted' ),
	);

	/** Tables that hold only short-lived records, so a broken one can be dropped and recreated empty. */
	public const EPHEMERAL = array( 'jtis' );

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
		);
	}
}
