<?php
declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps `poppy.json` on one host.
 *
 * A `poppy.json` speaks for the host that serves it after any redirects, and `organization.domain`
 * MUST be that host (spec 3 and 3.1). A site reachable on two hosts, such as `example.com` and
 * `www.example.com`, serves the document on its canonical host and redirects the others there.
 */
final class CanonicalHost {

	/** Lowercases a Host header and drops a trailing dot and the default HTTPS port. Null when malformed. */
	public static function normalize( string $host ): ?string {
		$host = strtolower( trim( $host ) );
		if ( '' === $host || strlen( $host ) > 255 || ! preg_match( '/^(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(:[0-9]{1,5})?$/', $host, $m ) ) {
			return null;
		}
		$name = rtrim( $m[1], '.' );
		$port = isset( $m[2] ) ? substr( $m[2], 1 ) : '';
		if ( '' === $name ) {
			return null;
		}
		return '' === $port || '443' === $port ? $name : $name . ':' . $port;
	}

	/**
	 * The URL to redirect a request for `$path` to, or null when the request already came to the
	 * canonical host. `$canonical` is `organization.domain`: a lowercase host, with a port when it isn't 443.
	 */
	public static function redirect( string $request_host, string $canonical, string $path ): ?string {
		if ( self::normalize( $request_host ) === $canonical ) {
			return null;
		}
		return 'https://' . $canonical . $path;
	}
}
