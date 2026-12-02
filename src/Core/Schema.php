<?php
declare(strict_types=1);

namespace OpenConcierge\Core;

/** The tables the core needs. Written in MySQL's dialect, which WordPress and most PHP platforms use. */
final class Schema {

	public const TABLES = array( 'sessions', 'jtis', 'conversations', 'events', 'requests' );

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
