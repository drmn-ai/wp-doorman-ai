<?php
/**
 * The interfaces a host platform (WordPress, or any other CMS) implements for the core.
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/** A SQL database. Statements use `?` placeholders only. */
interface Db {
	/** Table name prefix, such as `wp_doormanai_`. */
	public function prefix(): string;

	/**
	 * Runs a write statement.
	 *
	 * @param array<int,string|int|null> $params
	 * @return int|false Affected rows, or false when the statement failed (for example a unique key conflict).
	 */
	public function run( string $sql, array $params = array() );

	/**
	 * @param array<int,string|int|null> $params
	 * @return array<int,array<string,mixed>>
	 */
	public function all( string $sql, array $params = array() ): array;
}

/** A small key-value cache with expiry. */
interface Cache {
	/** @return mixed|null */
	public function get( string $key );

	/** @param mixed $value */
	public function set( string $key, $value, int $ttl ): void;
}

/** Outbound HTTP. Implementations must refuse loopback, private, and link-local addresses for `safeGet`. */
interface Http {
	/**
	 * GET a URL another party supplied, without following redirects.
	 *
	 * @return array{status:int,body:string}|null Null when the request failed or was refused.
	 */
	public function safeGet( string $url, int $max_bytes = 262144 ): ?array;

	/**
	 * POST JSON to a URL the site owner configured.
	 *
	 * @param array<string,string> $headers
	 * @param array<string,mixed>  $json
	 * @return array{status:int,body:string}|null
	 */
	public function postJson( string $url, array $headers, array $json, int $timeout = 40 ): ?array;
}

/** Site content the agent can draw on. */
interface Knowledge {
	/** A short description of the site: name, tagline, and main pages. */
	public function overview(): string;

	/**
	 * @return array<int,array{title:string,url:string,excerpt:string}>
	 */
	public function search( string $query, int $limit = 4 ): array;
}

/** The agent that writes replies. */
interface Brain {
	/**
	 * @param array<int,array{role:string,content:string}> $messages Oldest first; roles are `user` and `assistant`.
	 * @param array<string,mixed>                           $context  `channel` (`agent`, `web`), `human`, `context`.
	 */
	public function reply( array $messages, array $context ): string;
}

/** The site's accounts, as Personal Agents that sign in see them (spec 4.7). */
interface Accounts {
	/**
	 * The scopes the site offers Personal Agents now, keyed by name.
	 *
	 * @return array<string,array{description:string,changes:string,personal_data:bool}>
	 */
	public function scopes(): array;

	/** Whether the account still exists and may be used by Personal Agents. */
	public function active( int $account ): bool;

	/**
	 * What the Company Agent may tell about the account, within the scopes, for the latest message.
	 *
	 * @param array<int,string> $scopes
	 */
	public function facts( int $account, array $scopes, string $question ): string;
}
