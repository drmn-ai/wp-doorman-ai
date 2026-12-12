<?php
/**
 * A lead the assistant passes to the site owner: a name, an email, and a short summary.
 *
 * The model writes it as a last line, [[lead: {"name":"","email":"","summary":""}]],
 * after the visitor confirms, or calls the capture_lead tool with the same fields.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

final class Lead {

	public const PER_VISITOR = 5;
	public const PER_SITE    = 50;

	private const NAME_MAX    = 100;
	private const EMAIL_MAX   = 200;
	private const SUMMARY_MAX = 1000;
	private const PAGE_MAX    = 500;

	/**
	 * Splits a reply into the text for the visitor and the lead, if it holds a valid one.
	 * Any lead line is removed, valid or not. `marker` says whether there was one.
	 *
	 * @return array{text:string,lead:?array<string,string>,marker:bool}
	 */
	public static function extract( string $reply ): array {
		$lead   = null;
		$marker = false;
		$text   = preg_replace_callback(
			'/\[\[\s*lead\s*:(.*?)\]\]/is',
			static function ( array $m ) use ( &$lead, &$marker ): string {
				$marker = true;
				if ( null === $lead ) {
					$lead = self::clean( json_decode( trim( $m[1] ), true ) );
				}
				return '';
			},
			$reply
		);
		$text = preg_replace_callback(
			'/\[\[\s*lead\s*:.*$/is',
			static function () use ( &$marker ): string {
				$marker = true;
				return '';
			},
			(string) $text
		);
		return array(
			'text'   => trim( (string) $text ),
			'lead'   => $lead,
			'marker' => $marker,
		);
	}

	/**
	 * Keeps the known fields, trimmed and capped. Requires a name, a real email address, and a summary.
	 *
	 * @param mixed $data
	 * @return array{name:string,email:string,summary:string,page:string,channel:string}|null
	 */
	public static function clean( $data ): ?array {
		if ( ! is_array( $data ) ) {
			return null;
		}
		$name    = self::text( $data['name'] ?? '', self::NAME_MAX );
		$email   = self::text( $data['email'] ?? '', self::EMAIL_MAX );
		$summary = self::text( $data['summary'] ?? '', self::SUMMARY_MAX );
		$page    = self::page( is_scalar( $data['page'] ?? null ) ? (string) $data['page'] : '' );
		$channel = is_scalar( $data['channel'] ?? null ) ? (string) $data['channel'] : 'web';
		if ( '' === $name || '' === $summary || ! self::email( $email ) ) {
			return null;
		}
		if ( ! in_array( $channel, array( 'web', 'voice', 'agent' ), true ) ) {
			$channel = 'web';
		}
		return array(
			'name'    => $name,
			'email'   => $email,
			'summary' => $summary,
			'page'    => $page,
			'channel' => $channel,
		);
	}

	public static function email( string $email ): bool {
		$email = trim( $email );
		if ( strlen( $email ) > self::EMAIL_MAX || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return false;
		}
		return 1 === preg_match( '/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $email );
	}

	/** True when a visitor message contains this exact address (any letter case). Stops the model inventing one. */
	public static function emailWasGiven( string $email, string $userText ): bool {
		$email = strtolower( trim( $email ) );
		return '' !== $email && str_contains( strtolower( $userText ), $email );
	}

	/**
	 * An http(s) address for a product link. The query is kept, so a plain permalink such as
	 * `/?product=shirt` still points at the product. The fragment and any user info are dropped.
	 */
	public static function link( string $url ): string {
		$built = self::address( $url, true );
		return null === $built ? '' : $built;
	}

	/**
	 * Scheme, host, and path only. The query and fragment are dropped: an order confirmation
	 * page puts the order key in the query, and that must not be stored or emailed.
	 */
	public static function page( string $url ): string {
		$built = self::address( $url, false );
		return null === $built ? '' : $built;
	}

	private static function address( string $url, bool $query ): ?string {
		$url = trim( $url );
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return null;
		}
		$url   = str_replace( array( "\r", "\n", "\0" ), '', $url );
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! is_string( $parts['host'] ) ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}
		$path  = isset( $parts['path'] ) && is_string( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		$clean = $scheme . '://' . $parts['host'];
		if ( isset( $parts['port'] ) && is_numeric( $parts['port'] ) ) {
			$clean .= ':' . (int) $parts['port'];
		}
		$clean .= $path;
		if ( $query && isset( $parts['query'] ) && is_string( $parts['query'] ) && '' !== $parts['query'] ) {
			$clean .= '?' . str_replace( array( "\r", "\n", "\0" ), '', $parts['query'] );
		}
		return mb_substr( $clean, 0, self::PAGE_MAX );
	}

	/**
	 * Rate-limit buckets for one visitor and for the whole site, for the UTC day `$day` (`Ymd`).
	 *
	 * @return array<int,array{0:string,1:int}>
	 */
	public static function buckets( string $visitor, string $day ): array {
		return array(
			array( 'lead_' . $day . '_' . $visitor, self::PER_VISITOR ),
			array( 'lead_' . $day, self::PER_SITE ),
		);
	}

	/** @param mixed $value */
	private static function text( $value, int $max ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value ) );
		return mb_substr( $value, 0, $max );
	}
}
