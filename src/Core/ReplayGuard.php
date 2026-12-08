<?php
declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Accepts each Session JWT `jti` once (spec 5.2), and each client assertion `jti` once (spec 4.1),
 * and tells a replay apart from a database that can't record it. A replay is the agent's mistake;
 * a failed write is the site's, so it must not be reported as "already used".
 */
final class ReplayGuard {

	public function __construct( private Db $db ) {}

	/**
	 * @throws PapError `invalid_session` for a jti seen before, `server_error` when it can't be recorded.
	 */
	public function remember( string $client_id, string $jti, int $now, int $expires ): void {
		if ( ! $this->record( hash( 'sha256', $client_id . "\n" . $jti ), $now, $expires ) ) {
			throw PapError::invalidSession( 'This Session JWT was already used.' );
		}
	}

	/**
	 * @throws PapError `invalid_client` for a client assertion seen before, `server_error` when it can't be recorded.
	 */
	public function assertion( string $client_id, string $jti, int $now, int $expires ): void {
		if ( ! $this->record( hash( 'sha256', "client-assertion\n" . $client_id . "\n" . $jti ), $now, $expires ) ) {
			throw new PapError( 'invalid_client', 401, 'This client assertion was already used.' );
		}
	}

	/** True when the key is new and now recorded, false when it was seen before. */
	private function record( string $key, int $now, int $expires ): bool {
		$table = $this->db->prefix() . 'jtis';
		$this->db->run( "DELETE FROM {$table} WHERE expires < ?", array( $now ) );
		if ( $this->db->run( "INSERT INTO {$table} (jkey, expires) VALUES (?, ?)", array( $key, $expires ) ) ) {
			return true;
		}
		if ( $this->db->all( "SELECT jkey FROM {$table} WHERE jkey = ?", array( $key ) ) ) {
			return false;
		}
		throw PapError::serverError( 'The site could not record this request because a Doorman.ai database table needed repair. It has been repaired, so try again.' );
	}
}
