<?php
declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The Company's OAuth authorization server for Personal Agents (spec section 4): client assertions,
 * the token, revocation, and device authorization endpoints, the codes the sign-in pages hand out,
 * and access token checks for the resource endpoints.
 *
 * Access and refresh tokens are random strings, stored only as SHA-256 hashes. A refresh token
 * belongs to a grant: one Personal Agent's access to one account, with the scopes the User approved.
 * Revoking the grant ends its access tokens too.
 */
final class AuthServer {

	public const DEVICE_GRANT     = 'urn:ietf:params:oauth:grant-type:device_code';
	private const ASSERTION_TYPE  = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
	private const ACCESS_TTL      = 900;
	private const CODE_TTL        = 300;
	private const DEVICE_TTL      = 600;
	private const DEVICE_INTERVAL = 5;
	private const MAX_ASSERTION   = 300;
	private const SKEW            = 30;
	private const USER_CODE_CHARS = 'BCDFGHJKLMNPQRSTVWXZ';

	/**
	 * @param string              $issuer  `https://{organization.domain}`, which is also the resource its tokens are for.
	 * @param array<string,mixed> $options `enabled` (new sign-ins allowed), `allow` and `block` lists of client_id hosts.
	 */
	public function __construct(
		private Db $db,
		private AgentDirectory $agents,
		private Accounts $accounts,
		private string $issuer,
		private array $options = array()
	) {}

	public function issuer(): string {
		return $this->issuer;
	}

	/** Whether Personal Agents may start new sign-ins. Existing grants keep working either way (spec 3.2). */
	public function enabled(): bool {
		return (bool) ( $this->options['enabled'] ?? true );
	}

	/** @return array<string,array{description:string,changes:string,personal_data:bool}> */
	public function scopes(): array {
		return $this->accounts->scopes();
	}

	/**
	 * Parses a requested `scope` (spec 4.7): space-separated, at least one, each one offered here.
	 *
	 * @param mixed $scope
	 * @return array<int,string>
	 * @throws PapError `invalid_scope`.
	 */
	public function parseScopes( $scope ): array {
		if ( ! is_string( $scope ) || '' === trim( $scope ) ) {
			throw new PapError( 'invalid_scope', 400, 'Request at least one scope.' );
		}
		$list    = array_values( array_unique( preg_split( '/ +/', trim( $scope ) ) ?: array() ) );
		$unknown = array_diff( $list, array_keys( $this->scopes() ) );
		if ( $unknown ) {
			throw new PapError( 'invalid_scope', 400, 'This site does not offer the scope ' . implode( ', ', array_slice( $unknown, 0, 3 ) ) . '.' );
		}
		return $list;
	}

	// ---------------------------------------------------------------- token endpoint

	/**
	 * The token endpoint: refresh, authorization code (Direct Sign-In), and device code (Device Sign-In).
	 *
	 * @param array<string,mixed> $params The form parameters.
	 * @return array<string,mixed> The token response (spec 4.7).
	 * @throws PapError An OAuth error.
	 */
	public function token( array $params ): array {
		$client = $this->authenticate( $params );
		$grant  = $params['grant_type'] ?? null;
		if ( ! is_string( $grant ) || '' === $grant ) {
			throw PapError::invalidRequest( 'grant_type is missing.' );
		}
		switch ( $grant ) {
			case 'refresh_token':
				return $this->refresh( $client, $params );
			case 'authorization_code':
				return $this->exchangeCode( $client, $params );
			case self::DEVICE_GRANT:
				return $this->pollDevice( $client, $params );
		}
		throw new PapError( 'unsupported_grant_type', 400 );
	}

	/**
	 * The revocation endpoint (RFC 7009). Revoking a refresh token ends its grant and the access tokens
	 * issued under it. Unknown tokens, and tokens of another client, are answered the same way.
	 *
	 * @param array<string,mixed> $params
	 * @throws PapError `invalid_client` or `invalid_request`.
	 */
	public function revoke( array $params ): void {
		$client = $this->authenticate( $params );
		$token  = $params['token'] ?? null;
		if ( ! is_string( $token ) || '' === $token ) {
			throw PapError::invalidRequest( 'token is missing.' );
		}
		$hash = hash( 'sha256', $token );
		$rows = $this->db->all( 'SELECT id, client_id FROM ' . $this->t( 'grants' ) . ' WHERE refresh_hash = ?', array( $hash ) );
		if ( $rows && $rows[0]['client_id'] === $client['client_id'] ) {
			$this->revokeGrant( (string) $rows[0]['id'] );
			return;
		}
		$rows = $this->db->all(
			'SELECT g.client_id AS client_id FROM ' . $this->t( 'tokens' ) . ' t JOIN ' . $this->t( 'grants' ) . ' g ON g.id = t.grant_id WHERE t.thash = ?',
			array( $hash )
		);
		if ( $rows && $rows[0]['client_id'] === $client['client_id'] ) {
			$this->db->run( 'DELETE FROM ' . $this->t( 'tokens' ) . ' WHERE thash = ?', array( $hash ) );
		}
	}

	/**
	 * The device authorization endpoint (RFC 8628 section 3.1).
	 *
	 * @param array<string,mixed> $params
	 * @param string              $verification_uri The page where the User enters the code.
	 * @return array<string,mixed>
	 */
	public function deviceAuthorization( array $params, string $verification_uri ): array {
		$client = $this->authenticate( $params );
		if ( ! $this->enabled() ) {
			throw new PapError( 'unauthorized_client', 400, 'This site does not offer sign-in to Personal Agents right now.' );
		}
		$scopes = $this->parseScopes( $params['scope'] ?? null );
		$this->checkResource( $params );

		$device_code = 'ddc_' . self::random( 32 );
		$user_code   = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$user_code .= self::USER_CODE_CHARS[ random_int( 0, strlen( self::USER_CODE_CHARS ) - 1 ) ];
		}
		$now = time();
		$ok  = $this->db->run(
			'INSERT INTO ' . $this->t( 'codes' ) . ' (ckey, kind, user_key, client_id, client_name, scopes, granted, account, redirect_uri, challenge, status, grant_id, polled_at, poll_interval, expires, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?, ?, ?)',
			array( hash( 'sha256', $device_code ), 'device', self::userKey( $user_code ), $client['client_id'], $client['name'], implode( ' ', $scopes ), '', '', '', 'pending', '', self::DEVICE_INTERVAL, $now + self::DEVICE_TTL, $now )
		);
		if ( ! $ok ) {
			throw PapError::serverError( 'The site could not start the sign-in.' );
		}
		$shown = substr( $user_code, 0, 4 ) . '-' . substr( $user_code, 4 );
		return array(
			'device_code'               => $device_code,
			'user_code'                 => $shown,
			'verification_uri'          => $verification_uri,
			'verification_uri_complete' => $verification_uri . ( str_contains( $verification_uri, '?' ) ? '&' : '?' ) . 'user_code=' . $shown,
			'expires_in'                => self::DEVICE_TTL,
			'interval'                  => self::DEVICE_INTERVAL,
		);
	}

	// ---------------------------------------------------------------- sign-in pages

	/**
	 * The Personal Agent named by a `client_id`, for the sign-in pages.
	 *
	 * @return array{client_id:string,name:string,logo_uri:string,redirect_uris:array<int,string>,host:string}
	 * @throws PapError `invalid_client` when it can't be verified or isn't accepted here.
	 */
	public function client( string $client_id ): array {
		$host = AgentDirectory::httpsHost( $client_id );
		if ( null === $host || ! $this->accepted( $host ) ) {
			throw new PapError( 'invalid_client', 400, 'This Personal Agent is not accepted here.' );
		}
		try {
			$client = $this->agents->client( $client_id );
		} catch ( PapError $e ) {
			throw new PapError( 'invalid_client', 400, $e->getMessage() );
		}
		return array( 'client_id' => $client_id, 'host' => $host ) + $client;
	}

	/**
	 * Records a Direct Sign-In the User approved, and returns its one-time authorization code.
	 *
	 * @param array{client_id:string,name:string,redirect_uri:string,code_challenge:string,scopes:array<int,string>} $request
	 * @param array<int,string>                                                                                  $granted
	 */
	public function issueCode( array $request, int $account, array $granted ): string {
		$code = 'dac_' . self::random( 32 );
		$now  = time();
		$ok   = $this->db->run(
			'INSERT INTO ' . $this->t( 'codes' ) . ' (ckey, kind, user_key, client_id, client_name, scopes, granted, account, redirect_uri, challenge, status, grant_id, polled_at, poll_interval, expires, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?)',
			array( hash( 'sha256', $code ), 'auth', '', $request['client_id'], $request['name'], implode( ' ', $request['scopes'] ), implode( ' ', $granted ), $account, $request['redirect_uri'], $request['code_challenge'], 'approved', '', $now + self::CODE_TTL, $now )
		);
		if ( ! $ok ) {
			throw PapError::serverError( 'The site could not record the sign-in.' );
		}
		return $code;
	}

	/**
	 * The Device Sign-In waiting for the User to approve it, by the code they typed.
	 *
	 * @return array<string,mixed>|null `ckey`, `client_id`, `client_name`, `scopes` (a list), `expires`.
	 */
	public function pendingDevice( string $user_code ): ?array {
		$rows = $this->db->all(
			'SELECT ckey, client_id, client_name, scopes, expires FROM ' . $this->t( 'codes' ) . " WHERE user_key = ? AND kind = 'device' AND status = 'pending' AND expires >= ?",
			array( self::userKey( $user_code ), time() )
		);
		if ( ! $rows ) {
			return null;
		}
		$row           = $rows[0];
		$row['scopes'] = self::split( (string) $row['scopes'] );
		return $row;
	}

	/**
	 * Records the User's answer to a Device Sign-In. No scopes is a decline.
	 *
	 * @param array<int,string> $granted
	 */
	public function decideDevice( string $ckey, int $account, array $granted ): bool {
		return (bool) $this->db->run(
			'UPDATE ' . $this->t( 'codes' ) . " SET status = ?, account = ?, granted = ? WHERE ckey = ? AND kind = 'device' AND status = 'pending' AND expires >= ?",
			array( $granted ? 'approved' : 'denied', $account, implode( ' ', $granted ), $ckey, time() )
		);
	}

	// ---------------------------------------------------------------- connected agents

	/**
	 * The Personal Agents connected to an account, newest first.
	 *
	 * @return array<int,array<string,mixed>> `id`, `client_id`, `client_name`, `scopes` (a list), `created_at`, `used_at`.
	 */
	public function grants( int $account ): array {
		$rows = $this->db->all(
			'SELECT id, client_id, client_name, scopes, created_at, used_at FROM ' . $this->t( 'grants' ) . ' WHERE account = ? AND revoked = 0 ORDER BY created_at DESC LIMIT 100',
			array( $account )
		);
		foreach ( $rows as &$row ) {
			$row['scopes'] = self::split( (string) $row['scopes'] );
		}
		return $rows;
	}

	/** Ends a grant and its access tokens. With an account, only that account's grant. */
	public function revokeGrant( string $id, ?int $account = null ): bool {
		$sql    = 'UPDATE ' . $this->t( 'grants' ) . ' SET revoked = 1 WHERE id = ? AND revoked = 0';
		$params = array( $id );
		if ( null !== $account ) {
			$sql     .= ' AND account = ?';
			$params[] = $account;
		}
		$changed = (bool) $this->db->run( $sql, $params );
		$this->db->run( 'DELETE FROM ' . $this->t( 'tokens' ) . ' WHERE grant_id = ?', array( $id ) );
		return $changed;
	}

	/** Ends every grant of an account, such as when the account is deleted. */
	public function revokeAccount( int $account ): void {
		foreach ( $this->db->all( 'SELECT id FROM ' . $this->t( 'grants' ) . ' WHERE account = ? AND revoked = 0', array( $account ) ) as $row ) {
			$this->revokeGrant( (string) $row['id'] );
		}
	}

	// ---------------------------------------------------------------- resource endpoints

	/**
	 * The access a token gives, or null when it's unknown, expired, or revoked.
	 *
	 * @return array{client_id:string,account:int,scopes:array<int,string>}|null
	 */
	public function access( string $token ): ?array {
		$rows = $this->db->all(
			'SELECT t.scopes AS scopes, t.expires AS expires, g.client_id AS client_id, g.account AS account, g.revoked AS revoked FROM ' . $this->t( 'tokens' ) . ' t JOIN ' . $this->t( 'grants' ) . ' g ON g.id = t.grant_id WHERE t.thash = ?',
			array( hash( 'sha256', $token ) )
		);
		if ( ! $rows ) {
			return null;
		}
		$row = $rows[0];
		if ( (int) $row['expires'] < time() || (int) $row['revoked'] || ! $this->accounts->active( (int) $row['account'] ) ) {
			return null;
		}
		return array(
			'client_id' => (string) $row['client_id'],
			'account'   => (int) $row['account'],
			// A scope the site stopped offering, such as orders after WooCommerce is deactivated, no longer counts.
			'scopes'    => array_values( array_intersect( self::split( (string) $row['scopes'] ), array_keys( $this->scopes() ) ) ),
		);
	}

	/** Deletes expired access tokens and codes, and grants revoked over 30 days ago. */
	public function tidy(): void {
		$now = time();
		$this->db->run( 'DELETE FROM ' . $this->t( 'tokens' ) . ' WHERE expires < ?', array( $now ) );
		$this->db->run( 'DELETE FROM ' . $this->t( 'codes' ) . ' WHERE expires < ?', array( $now - 3600 ) );
		$this->db->run( 'DELETE FROM ' . $this->t( 'grants' ) . ' WHERE revoked = 1 AND used_at < ?', array( $now - 30 * 86400 ) );
	}

	// ---------------------------------------------------------------- grants

	/** @param array{client_id:string,name:string} $client */
	private function refresh( array $client, array $params ): array {
		$token = $params['refresh_token'] ?? null;
		if ( ! is_string( $token ) || '' === $token ) {
			throw PapError::invalidRequest( 'refresh_token is missing.' );
		}
		$rows = $this->db->all( 'SELECT * FROM ' . $this->t( 'grants' ) . ' WHERE refresh_hash = ? AND revoked = 0', array( hash( 'sha256', $token ) ) );
		if ( ! $rows || $rows[0]['client_id'] !== $client['client_id'] ) {
			throw new PapError( 'invalid_grant', 400, 'The refresh token is unknown, revoked, or was issued to another client.' );
		}
		$grant = $rows[0];
		if ( ! $this->accounts->active( (int) $grant['account'] ) ) {
			$this->revokeGrant( (string) $grant['id'] );
			throw new PapError( 'invalid_grant', 400, 'The account no longer exists.' );
		}
		$granted = array_values( array_intersect( self::split( (string) $grant['scopes'] ), array_keys( $this->scopes() ) ) );
		$scopes  = $granted;
		if ( isset( $params['scope'] ) ) {
			$scopes = $this->parseScopes( $params['scope'] );
			if ( array_diff( $scopes, $granted ) ) {
				throw new PapError( 'invalid_scope', 400, 'The refresh token does not cover every requested scope.' );
			}
		}
		if ( ! $scopes ) {
			throw new PapError( 'invalid_grant', 400, 'The site no longer offers any of the scopes this refresh token covers.' );
		}
		$this->checkResource( $params );
		$this->db->run( 'UPDATE ' . $this->t( 'grants' ) . ' SET used_at = ? WHERE id = ?', array( time(), (string) $grant['id'] ) );
		return $this->issue( (string) $grant['id'], $scopes );
	}

	/** @param array{client_id:string,name:string} $client */
	private function exchangeCode( array $client, array $params ): array {
		foreach ( array( 'code', 'redirect_uri', 'code_verifier' ) as $field ) {
			if ( ! is_string( $params[ $field ] ?? null ) || '' === $params[ $field ] ) {
				throw PapError::invalidRequest( "{$field} is missing." );
			}
		}
		$ckey = hash( 'sha256', $params['code'] );
		$rows = $this->db->all( 'SELECT * FROM ' . $this->t( 'codes' ) . " WHERE ckey = ? AND kind = 'auth'", array( $ckey ) );
		if ( ! $rows || $rows[0]['client_id'] !== $client['client_id'] ) {
			throw new PapError( 'invalid_grant', 400, 'The authorization code is unknown, or was issued to another client.' );
		}
		$code = $rows[0];
		if ( 'used' === $code['status'] ) {
			// A code used twice may have been stolen, so end what the first use got (RFC 6749 section 4.1.2).
			if ( '' !== $code['grant_id'] ) {
				$this->revokeGrant( (string) $code['grant_id'] );
			}
			throw new PapError( 'invalid_grant', 400, 'The authorization code was already used.' );
		}
		if ( 'approved' !== $code['status'] || (int) $code['expires'] < time() ) {
			throw new PapError( 'invalid_grant', 400, 'The authorization code has expired.' );
		}
		if ( $params['redirect_uri'] !== $code['redirect_uri'] ) {
			throw new PapError( 'invalid_grant', 400, 'redirect_uri does not match the authorization request.' );
		}
		$verifier = $params['code_verifier'];
		if ( ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier )
			|| ! hash_equals( (string) $code['challenge'], Jose::b64urlEncode( hash( 'sha256', $verifier, true ) ) ) ) {
			throw new PapError( 'invalid_grant', 400, 'code_verifier does not match the code_challenge.' );
		}
		$this->checkResource( $params );
		$scopes = array_values( array_intersect( self::split( (string) $code['granted'] ), array_keys( $this->scopes() ) ) );
		if ( ! $scopes || ! $this->accounts->active( (int) $code['account'] ) ) {
			throw new PapError( 'invalid_grant', 400, 'The sign-in can no longer be completed.' );
		}
		if ( ! $this->db->run( 'UPDATE ' . $this->t( 'codes' ) . " SET status = 'used' WHERE ckey = ? AND status = 'approved'", array( $ckey ) ) ) {
			throw new PapError( 'invalid_grant', 400, 'The authorization code was already used.' );
		}
		return $this->complete( $client, $ckey, (int) $code['account'], $scopes );
	}

	/** @param array{client_id:string,name:string} $client */
	private function pollDevice( array $client, array $params ): array {
		$device_code = $params['device_code'] ?? null;
		if ( ! is_string( $device_code ) || '' === $device_code ) {
			throw PapError::invalidRequest( 'device_code is missing.' );
		}
		$ckey = hash( 'sha256', $device_code );
		$rows = $this->db->all( 'SELECT * FROM ' . $this->t( 'codes' ) . " WHERE ckey = ? AND kind = 'device'", array( $ckey ) );
		if ( ! $rows || $rows[0]['client_id'] !== $client['client_id'] || 'used' === $rows[0]['status'] ) {
			throw new PapError( 'invalid_grant', 400, 'The device code is unknown, was already used, or was issued to another client.' );
		}
		$code = $rows[0];
		$now  = time();
		if ( (int) $code['expires'] < $now ) {
			throw new PapError( 'expired_token', 400, 'The sign-in expired before the User approved it.' );
		}
		if ( 'pending' === $code['status'] ) {
			$interval = (int) $code['poll_interval'];
			if ( $now - (int) $code['polled_at'] < $interval ) {
				$this->db->run( 'UPDATE ' . $this->t( 'codes' ) . ' SET polled_at = ?, poll_interval = ? WHERE ckey = ?', array( $now, $interval + 5, $ckey ) );
				throw new PapError( 'slow_down', 400, 'Poll every ' . ( $interval + 5 ) . ' seconds.' );
			}
			$this->db->run( 'UPDATE ' . $this->t( 'codes' ) . ' SET polled_at = ? WHERE ckey = ?', array( $now, $ckey ) );
			throw new PapError( 'authorization_pending', 400 );
		}
		if ( 'denied' === $code['status'] ) {
			$this->db->run( 'UPDATE ' . $this->t( 'codes' ) . " SET status = 'used' WHERE ckey = ?", array( $ckey ) );
			throw new PapError( 'access_denied', 400, 'The User declined the sign-in.' );
		}
		$scopes = array_values( array_intersect( self::split( (string) $code['granted'] ), array_keys( $this->scopes() ) ) );
		if ( ! $scopes || ! $this->accounts->active( (int) $code['account'] )
			|| ! $this->db->run( 'UPDATE ' . $this->t( 'codes' ) . " SET status = 'used' WHERE ckey = ? AND status = 'approved'", array( $ckey ) ) ) {
			throw new PapError( 'invalid_grant', 400, 'The sign-in can no longer be completed.' );
		}
		return $this->complete( $client, $ckey, (int) $code['account'], $scopes );
	}

	/**
	 * Creates the grant for a completed sign-in, and returns its first tokens.
	 *
	 * @param array{client_id:string,name:string} $client
	 * @param array<int,string>                   $scopes
	 */
	private function complete( array $client, string $ckey, int $account, array $scopes ): array {
		$refresh = 'drt_' . self::random( 32 );
		$id      = 'grt_' . self::random( 15 );
		$now     = time();
		$ok      = $this->db->run(
			'INSERT INTO ' . $this->t( 'grants' ) . ' (id, refresh_hash, client_id, client_name, account, scopes, revoked, created_at, used_at) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)',
			array( $id, hash( 'sha256', $refresh ), $client['client_id'], $client['name'], $account, implode( ' ', $scopes ), $now, $now )
		);
		if ( ! $ok ) {
			throw PapError::serverError( 'The site could not record the sign-in.' );
		}
		$this->db->run( 'UPDATE ' . $this->t( 'codes' ) . ' SET grant_id = ? WHERE ckey = ?', array( $id, $ckey ) );
		return $this->issue( $id, $scopes ) + array( 'refresh_token' => $refresh );
	}

	/**
	 * A new access token under a grant.
	 *
	 * @param array<int,string> $scopes
	 * @return array<string,mixed>
	 */
	private function issue( string $grant_id, array $scopes ): array {
		$token = 'dat_' . self::random( 32 );
		$ok    = $this->db->run(
			'INSERT INTO ' . $this->t( 'tokens' ) . ' (thash, grant_id, scopes, expires) VALUES (?, ?, ?, ?)',
			array( hash( 'sha256', $token ), $grant_id, implode( ' ', $scopes ), time() + self::ACCESS_TTL )
		);
		if ( ! $ok ) {
			throw PapError::serverError( 'The site could not issue an access token.' );
		}
		return array(
			'access_token' => $token,
			'token_type'   => 'Bearer',
			'expires_in'   => self::ACCESS_TTL,
			// Always sent, so the Personal Agent never has to work out what it was granted (spec 4.7).
			'scope'        => implode( ' ', $scopes ),
		);
	}

	/** A token for anything but this site's own resource isn't offered (spec 4.5, RFC 8707). */
	private function checkResource( array $params ): void {
		if ( array_key_exists( 'resource', $params ) && $params['resource'] !== $this->issuer ) {
			throw new PapError( 'invalid_target', 400, 'The only resource offered is ' . $this->issuer . '.' );
		}
	}

	// ---------------------------------------------------------------- client authentication

	/**
	 * Verifies the client assertion (spec 4.1, RFC 7523).
	 *
	 * @param array<string,mixed> $params
	 * @return array{client_id:string,name:string}
	 * @throws PapError `invalid_client`.
	 */
	private function authenticate( array $params ): array {
		$fail = static fn( string $why ) => new PapError( 'invalid_client', 401, $why );
		if ( self::ASSERTION_TYPE !== ( $params['client_assertion_type'] ?? null ) || ! is_string( $params['client_assertion'] ?? null ) ) {
			throw $fail( 'Authenticate with a client assertion (private_key_jwt).' );
		}
		$jwt = Jose::parse( $params['client_assertion'] );
		if ( null === $jwt ) {
			throw $fail( 'client_assertion is not a JWT.' );
		}
		$h = $jwt['header'];
		$p = $jwt['payload'];
		if ( ! in_array( $h['alg'] ?? null, array( 'ES256', 'PS384' ), true ) || ! is_string( $h['kid'] ?? null ) ) {
			throw $fail( 'The client assertion needs alg ES256 or PS384, and a kid.' );
		}
		$client_id = $p['iss'] ?? null;
		if ( ! is_string( $client_id ) || ( $p['sub'] ?? null ) !== $client_id
			|| ( isset( $params['client_id'] ) && $params['client_id'] !== $client_id ) ) {
			throw $fail( 'iss and sub must both be the client_id.' );
		}
		if ( ! is_string( $p['aud'] ?? null ) || $p['aud'] !== $this->issuer ) {
			throw $fail( 'aud must be the issuer, ' . $this->issuer . ', as a single string.' );
		}
		$now = time();
		if ( ! is_int( $p['exp'] ?? null ) || ! is_int( $p['iat'] ?? null ) || ! is_string( $p['jti'] ?? null )
			|| '' === $p['jti'] || strlen( $p['jti'] ) > 512 ) {
			throw $fail( 'The client assertion needs exp, iat, and jti.' );
		}
		if ( $p['exp'] <= $now - self::SKEW || $p['iat'] > $now + self::SKEW || $p['exp'] < $p['iat'] ) {
			throw $fail( 'The client assertion has expired.' );
		}
		if ( $p['exp'] - $p['iat'] > self::MAX_ASSERTION ) {
			throw $fail( 'The client assertion lasts longer than 5 minutes.' );
		}
		$host = AgentDirectory::httpsHost( $client_id );
		if ( null === $host || ! $this->accepted( $host ) ) {
			throw $fail( 'This Personal Agent is not accepted here.' );
		}
		try {
			$agent = $this->agents->keyFor( $client_id, $h['kid'] );
		} catch ( PapError $e ) {
			throw $fail( $e->getMessage() );
		}
		if ( ! Jose::verify( $h['alg'], $agent['key'], $jwt['signed'], $jwt['signature'] ) ) {
			throw $fail( 'The client assertion\'s signature does not verify.' );
		}
		( new ReplayGuard( $this->db ) )->assertion( $client_id, $p['jti'], $now, $p['exp'] + self::SKEW );
		return array(
			'client_id' => $client_id,
			'name'      => $agent['name'],
		);
	}

	private function accepted( string $host ): bool {
		$block = (array) ( $this->options['block'] ?? array() );
		$allow = (array) ( $this->options['allow'] ?? array() );
		if ( in_array( $host, $block, true ) ) {
			return false;
		}
		return ! $allow || in_array( $host, $allow, true );
	}

	// ---------------------------------------------------------------- helpers

	/** A user code typed by a person: letters only, any case, with or without the dash. */
	private static function userKey( string $user_code ): string {
		return hash( 'sha256', 'user-code' . "\n" . preg_replace( '/[^A-Z]/', '', strtoupper( $user_code ) ) );
	}

	/** @return array<int,string> */
	public static function split( string $scopes ): array {
		return array_values( array_filter( explode( ' ', $scopes ), 'strlen' ) );
	}

	private static function random( int $bytes ): string {
		return Jose::b64urlEncode( random_bytes( $bytes ) );
	}

	private function t( string $table ): string {
		return $this->db->prefix() . $table;
	}
}
