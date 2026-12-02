<?php
declare(strict_types=1);

namespace OpenConcierge\Core;

/**
 * Verifies the `Poppy-Session` header (spec 5.2 and 5.3) for a Company with no OAuth issuer:
 * every Session is signed out, and the Company's identifier is `https://{organization.domain}`.
 */
final class SessionVerifier {

	public const VERSION = '1.0';

	/**
	 * @param string             $identifier `https://{organization.domain}`, lowercase host, no trailing slash.
	 * @param array<string,mixed> $options    `window` and `skew` in seconds, `allow` and `block` lists of client_id hosts,
	 *                                        `rate` requests per minute for each Personal Agent.
	 */
	public function __construct(
		private Db $db,
		private Cache $cache,
		private AgentDirectory $agents,
		private string $identifier,
		private array $options = array()
	) {}

	/**
	 * @param array{session:?string,version:?string,authorization:?string} $headers
	 * @param string                                                        $method  The request method.
	 * @param string                                                        $url     The public URL of the request, from configuration.
	 * @return array{client_id:string,client_name:string,sub:string,agent_id:?string,owner_key:string,version:string}
	 * @throws PapError
	 */
	public function verify( array $headers, string $method, string $url ): array {
		$now    = time();
		$window = (int) ( $this->options['window'] ?? 60 );
		$skew   = (int) ( $this->options['skew'] ?? 30 );

		if ( null !== $headers['authorization'] && '' !== trim( $headers['authorization'] ) ) {
			// This site has no issuer, so it never issued the token.
			throw new PapError( 'invalid_token', 401, 'This site does not offer sign-in.', array(), array( 'WWW-Authenticate' => 'Bearer error="invalid_token"' ) );
		}
		if ( null === $headers['session'] || '' === $headers['session'] ) {
			throw PapError::invalidSession( 'The Poppy-Session header is missing.' );
		}
		$jwt = Jose::parse( $headers['session'] );
		if ( null === $jwt ) {
			throw PapError::invalidSession( 'The Poppy-Session header is not a JWT.' );
		}
		$h = $jwt['header'];
		$p = $jwt['payload'];

		if ( 'poppy-session+jwt' !== ( $h['typ'] ?? null ) || 'ES256' !== ( $h['alg'] ?? null )
			|| ! is_string( $h['kid'] ?? null ) || ! is_string( $h['poppy_dlg'] ?? null ) ) {
			throw PapError::invalidSession( 'The Session JWT needs typ poppy-session+jwt, alg ES256, a kid, and a delegation in poppy_dlg.' );
		}
		foreach ( array( 'iss', 'aud', 'sid', 'sub', 'htm', 'htu', 'jti' ) as $claim ) {
			if ( ! is_string( $p[ $claim ] ?? null ) || '' === $p[ $claim ] ) {
				throw PapError::invalidSession( "The Session JWT is missing the {$claim} claim." );
			}
		}
		if ( ! is_int( $p['iat'] ?? null ) || ! preg_match( '/^[A-Za-z0-9_-]{22,256}$/', $p['sid'] )
			|| strlen( $p['sub'] ) > 512 || strlen( $p['jti'] ) > 512
			|| ( isset( $p['agent_id'] ) && ( ! is_string( $p['agent_id'] ) || '' === $p['agent_id'] || strlen( $p['agent_id'] ) > 512 ) ) ) {
			throw PapError::invalidSession( 'A Session JWT claim has the wrong form.' );
		}
		$client_id = $p['iss'];
		$host      = AgentDirectory::httpsHost( $client_id );
		if ( null === $host || ! $this->accepted( $host ) ) {
			throw PapError::invalidSession( 'This Personal Agent is not accepted here.' );
		}

		// 1. The delegation, signed by a key from the agent's jwks_uri.
		$delegation = $this->delegation( $h['poppy_dlg'], $client_id, $now, $skew );

		// 2. The Session JWT, signed by the delegated key.
		$jwk = $delegation['jwk'];
		if ( ! hash_equals( Jose::thumbprint( $jwk ), $h['kid'] )
			|| ! Jose::verify( 'ES256', $jwk, $jwt['signed'], $jwt['signature'] ) ) {
			throw PapError::invalidSession( 'The Session JWT is not signed by the delegated key.' );
		}

		// 3. Claims.
		if ( $p['aud'] !== $this->identifier ) {
			throw PapError::invalidSession( 'aud must be ' . $this->identifier . '.' );
		}
		if ( $p['htm'] !== strtoupper( $method ) || self::normalizeUrl( $p['htu'] ) !== self::normalizeUrl( $url ) ) {
			throw PapError::invalidSession( 'htm and htu must match the request.' );
		}
		if ( $p['iat'] < $now - $window - $skew || $p['iat'] > $now + $skew ) {
			throw PapError::invalidSession( 'iat is outside the acceptance window.' );
		}
		if ( array_key_exists( 'ath', $p ) ) {
			throw PapError::invalidSession( 'ath must be absent on a request without an access token.' );
		}

		// 4. Replays: each jti is accepted once within the window.
		$this->db->run( 'DELETE FROM ' . $this->db->prefix() . 'jtis WHERE expires < ?', array( $now ) );
		$fresh = $this->db->run(
			'INSERT INTO ' . $this->db->prefix() . 'jtis (jkey, expires) VALUES (?, ?)',
			array( hash( 'sha256', $client_id . "\n" . $p['jti'] ), $now + $window + 2 * $skew )
		);
		if ( ! $fresh ) {
			throw PapError::invalidSession( 'This Session JWT was already used.' );
		}

		// 5. Rate limit for each Personal Agent.
		$rate = (int) ( $this->options['rate'] ?? 300 );
		if ( $rate > 0 ) {
			$bucket = 'rate_' . hash( 'sha256', $client_id ) . '_' . intdiv( $now, 60 );
			$count  = (int) $this->cache->get( $bucket ) + 1;
			$this->cache->set( $bucket, $count, 120 );
			if ( $count > $rate ) {
				throw new PapError( 'rate_limited', 429, 'Too many requests.', array(), array( 'Retry-After' => (string) ( 60 - $now % 60 ) ) );
			}
		}

		// 6. The Session record.
		$agent_id = $p['agent_id'] ?? null;
		$this->session( $client_id, $p['sid'], $p['sub'], $agent_id, $now );

		// 7. The protocol version.
		$version = $headers['version'];
		if ( null === $version || ! preg_match( '/^([0-9]+)\.([0-9]+)$/', trim( $version ), $m ) || 1 !== (int) $m[1] ) {
			throw new PapError( 'version_unsupported', 400 );
		}

		return array(
			'client_id'   => $client_id,
			'client_name' => $delegation['name'],
			'sub'         => $p['sub'],
			'agent_id'    => $agent_id,
			'owner_key'   => hash( 'sha256', $client_id . "\n" . $p['sub'] ),
			'version'     => self::VERSION,
		);
	}

	/**
	 * @return array{jwk:array<string,mixed>,name:string}
	 */
	private function delegation( string $compact, string $client_id, int $now, int $skew ): array {
		// A verified delegation is cached by its whole content, never by its jti.
		$cache_key = 'dlg_' . hash( 'sha256', $compact );
		$cached    = $this->cache->get( $cache_key );
		if ( is_array( $cached ) && $cached['iss'] === $client_id && $cached['exp'] > $now ) {
			return array(
				'jwk'  => $cached['jwk'],
				'name' => $cached['name'],
			);
		}

		$dlg = Jose::parse( $compact );
		if ( null === $dlg ) {
			throw PapError::invalidSession( 'poppy_dlg is not a JWT.' );
		}
		$h = $dlg['header'];
		$p = $dlg['payload'];
		if ( 'poppy-delegation+jwt' !== ( $h['typ'] ?? null ) || ! in_array( $h['alg'] ?? null, array( 'ES256', 'PS384' ), true )
			|| ! is_string( $h['kid'] ?? null ) ) {
			throw PapError::invalidSession( 'The delegation needs typ poppy-delegation+jwt, alg ES256 or PS384, and a kid.' );
		}
		if ( ( $p['iss'] ?? null ) !== $client_id ) {
			throw PapError::invalidSession( 'The delegation\'s iss must be the Session JWT\'s iss.' );
		}
		if ( ! is_int( $p['iat'] ?? null ) || ! is_int( $p['exp'] ?? null ) || $p['exp'] <= $now
			|| $p['exp'] - $p['iat'] > 86400 || $p['exp'] < $p['iat'] || $p['iat'] > $now + $skew ) {
			throw PapError::invalidSession( 'The delegation has expired, or lasts longer than 24 hours.' );
		}
		$jwk = $p['cnf']['jwk'] ?? null;
		if ( ! is_array( $jwk ) || Jose::hasPrivateMembers( $jwk ) || ! Jose::isP256( $jwk ) ) {
			throw PapError::invalidSession( 'The delegation\'s cnf.jwk must be a public P-256 key.' );
		}

		$agent = $this->agents->keyFor( $client_id, $h['kid'] );
		if ( ! Jose::verify( $h['alg'], $agent['key'], $dlg['signed'], $dlg['signature'] ) ) {
			throw PapError::invalidSession( 'The delegation\'s signature does not verify.' );
		}

		$jwk = array(
			'kty' => 'EC',
			'crv' => 'P-256',
			'x'   => $jwk['x'],
			'y'   => $jwk['y'],
		);
		$this->cache->set(
			$cache_key,
			array(
				'iss'  => $client_id,
				'exp'  => $p['exp'],
				'jwk'  => $jwk,
				'name' => $agent['name'],
			),
			max( 1, min( 3600, $p['exp'] - $now ) )
		);
		return array(
			'jwk'  => $jwk,
			'name' => $agent['name'],
		);
	}

	/** Finds or starts the Session named by client_id, sid, and User ID. */
	private function session( string $client_id, string $sid, string $sub, ?string $agent_id, int $now ): void {
		$table = $this->db->prefix() . 'sessions';
		$skey  = hash( 'sha256', $client_id . "\n" . $sid );
		$rows  = $this->db->all( "SELECT sub, agent_id, ended FROM {$table} WHERE skey = ?", array( $skey ) );
		if ( ! $rows ) {
			$this->db->run(
				"INSERT INTO {$table} (skey, client_id, sub, agent_id, ended, created_at) VALUES (?, ?, ?, ?, 0, ?)",
				array( $skey, $client_id, $sub, (string) $agent_id, $now )
			);
			$rows = $this->db->all( "SELECT sub, agent_id, ended FROM {$table} WHERE skey = ?", array( $skey ) );
			if ( ! $rows ) {
				throw PapError::invalidSession( 'The Session could not be started.' );
			}
		}
		$row = $rows[0];
		if ( ! hash_equals( (string) $row['sub'], $sub ) || ! hash_equals( (string) $row['agent_id'], (string) $agent_id ) ) {
			throw PapError::invalidSession( 'This Session belongs to another User ID or Agent ID.' );
		}
		if ( (int) $row['ended'] ) {
			throw new PapError( 'session_ended', 400 );
		}
	}

	private function accepted( string $host ): bool {
		$block = (array) ( $this->options['block'] ?? array() );
		$allow = (array) ( $this->options['allow'] ?? array() );
		if ( in_array( $host, $block, true ) ) {
			return false;
		}
		return ! $allow || in_array( $host, $allow, true );
	}

	/** Scheme and host in lowercase, default port removed, query and fragment dropped (RFC 9449 section 4.3). */
	public static function normalizeUrl( string $url ): string {
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$port   = $parts['port'] ?? null;
		if ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) {
			$port = null;
		}
		return $scheme . '://' . strtolower( $parts['host'] ) . ( $port ? ':' . $port : '' ) . ( $parts['path'] ?? '/' );
	}
}
