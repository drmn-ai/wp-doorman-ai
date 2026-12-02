<?php
declare(strict_types=1);

namespace DoormanAi\Core;

/**
 * Accepts each Session JWT `jti` once (spec 5.2), and tells a replay apart from a database that
 * can't record it. A replay is the agent's mistake; a failed write is the site's, so it must not
 * be reported as "already used".
 */
final class ReplayGuard {

	public function __construct( private Db $db ) {}

	/**
	 * @throws PapError `invalid_session` for a jti seen before, `server_error` when it can't be recorded.
	 */
	public function remember( string $client_id, string $jti, int $now, int $expires ): void {
		$table = $this->db->prefix() . 'jtis';
		$key   = hash( 'sha256', $client_id . "\n" . $jti );
		$this->db->run( "DELETE FROM {$table} WHERE expires < ?", array( $now ) );
		if ( $this->db->run( "INSERT INTO {$table} (jkey, expires) VALUES (?, ?)", array( $key, $expires ) ) ) {
			return;
		}
		if ( $this->db->all( "SELECT jkey FROM {$table} WHERE jkey = ?", array( $key ) ) ) {
			throw PapError::invalidSession( 'This Session JWT was already used.' );
		}
		throw PapError::serverError( 'The site could not record this Session JWT because a DooRMaN.ai database table needed repair. It has been repaired, so try again.' );
	}
}
