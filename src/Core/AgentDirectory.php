<?php
declare(strict_types=1);

namespace OpenConcierge\Core;

/**
 * Fetches and caches a Personal Agent's client metadata document and key set (spec 4.1).
 */
final class AgentDirectory {

	private const METADATA_TTL = 600;
	private const FAILURE_TTL  = 30;
	private const REFETCH_GAP  = 60;

	public function __construct( private Http $http, private Cache $cache ) {}

	/**
	 * Returns the Personal Agent's name and the key named by `kid`.
	 *
	 * @return array{name:string,key:array<string,mixed>}
	 * @throws PapError `invalid_session` when the agent can't be verified.
	 */
	public function keyFor( string $client_id, string $kid ): array {
		$agent = $this->load( $client_id, false );
		$key   = self::find( $agent['keys'], $kid );
		if ( null === $key && time() - $agent['fetched'] >= self::REFETCH_GAP ) {
			// The agent may have rotated its keys since we cached them.
			$agent = $this->load( $client_id, true );
			$key   = self::find( $agent['keys'], $kid );
		}
		if ( null === $key ) {
			throw PapError::invalidSession( 'The delegation names a key that is not in the Personal Agent\'s jwks_uri.' );
		}
		return array(
			'name' => $agent['name'],
			'key'  => $key,
		);
	}

	/**
	 * @return array{name:string,keys:array<int,array<string,mixed>>,fetched:int}
	 */
	private function load( string $client_id, bool $fresh ): array {
		$cache_key = 'agent_' . hash( 'sha256', $client_id );
		if ( ! $fresh ) {
			$cached = $this->cache->get( $cache_key );
			if ( is_array( $cached ) ) {
				if ( isset( $cached['failed'] ) ) {
					throw PapError::invalidSession( (string) $cached['failed'] );
				}
				return $cached;
			}
		}
		try {
			$agent = $this->fetch( $client_id );
		} catch ( PapError $e ) {
			$this->cache->set( $cache_key, array( 'failed' => $e->getMessage() ), self::FAILURE_TTL );
			throw $e;
		}
		$this->cache->set( $cache_key, $agent, self::METADATA_TTL );
		return $agent;
	}

	/**
	 * @return array{name:string,keys:array<int,array<string,mixed>>,fetched:int}
	 */
	private function fetch( string $client_id ): array {
		$host = self::httpsHost( $client_id );
		if ( null === $host ) {
			throw PapError::invalidSession( 'The Personal Agent\'s client_id is not an HTTPS URL.' );
		}
		$doc = $this->getJson( $client_id );
		if ( null === $doc || ( $doc['client_id'] ?? null ) !== $client_id ) {
			throw PapError::invalidSession( 'The client metadata document could not be fetched, or its client_id is not its URL.' );
		}
		$jwks_uri = $doc['jwks_uri'] ?? null;
		if ( ! is_string( $jwks_uri ) || self::httpsHost( $jwks_uri ) !== $host ) {
			throw PapError::invalidSession( 'jwks_uri must be an HTTPS URL on the same domain as client_id.' );
		}
		$jwks = $this->getJson( $jwks_uri );
		if ( null === $jwks || ! is_array( $jwks['keys'] ?? null ) ) {
			throw PapError::invalidSession( 'The Personal Agent\'s key set could not be fetched.' );
		}
		$keys = array();
		foreach ( array_slice( $jwks['keys'], 0, 50 ) as $jwk ) {
			if ( is_array( $jwk ) && is_string( $jwk['kid'] ?? null ) && ! Jose::hasPrivateMembers( $jwk ) ) {
				$keys[] = $jwk;
			}
		}
		$name = is_string( $doc['client_name'] ?? null ) ? $doc['client_name'] : $host;
		return array(
			'name'    => mb_substr( $name, 0, 120 ),
			'keys'    => $keys,
			'fetched' => time(),
		);
	}

	/** @return array<string,mixed>|null */
	private function getJson( string $url ): ?array {
		$response = $this->http->safeGet( $url );
		if ( null === $response || 200 !== $response['status'] ) {
			return null;
		}
		$value = json_decode( $response['body'], true );
		return is_array( $value ) ? $value : null;
	}

	/**
	 * @param array<int,array<string,mixed>> $keys
	 * @return array<string,mixed>|null
	 */
	private static function find( array $keys, string $kid ): ?array {
		foreach ( $keys as $key ) {
			if ( $key['kid'] === $kid ) {
				return $key;
			}
		}
		return null;
	}

	/** The lowercase host (with port) of an HTTPS URL without credentials or a fragment, or null. */
	public static function httpsHost( string $url ): ?string {
		if ( strlen( $url ) > 2048 || preg_match( '/[\s\x00-\x1f]/', $url ) ) {
			return null;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] );
		return isset( $parts['port'] ) && 443 !== $parts['port'] ? $host . ':' . $parts['port'] : $host;
	}
}
