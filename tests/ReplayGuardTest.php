<?php
declare(strict_types=1);

use DoormanAi\Core\Db;
use DoormanAi\Core\PapError;
use DoormanAi\Core\ReplayGuard;
use DoormanAi\Core\Schema;

/** An in-memory jtis table, or a missing one, like a site whose table was lost in the move from Open Concierge. */
final class FakeJtiDb implements Db {
	/** @var array<string,int> */
	public array $rows = array();

	public function __construct( public bool $tableExists = true ) {}

	public function prefix(): string {
		return 'wp_doormanai_';
	}

	public function run( string $sql, array $params = array() ) {
		if ( ! $this->tableExists ) {
			return false; // Table 'wp_doormanai_jtis' doesn't exist.
		}
		if ( str_starts_with( $sql, 'DELETE' ) ) {
			$before     = count( $this->rows );
			$this->rows = array_filter( $this->rows, fn( $expires ) => $expires >= $params[0] );
			return $before - count( $this->rows );
		}
		if ( isset( $this->rows[ $params[0] ] ) ) {
			return false; // Duplicate entry for key 'PRIMARY'.
		}
		$this->rows[ $params[0] ] = (int) $params[1];
		return 1;
	}

	public function all( string $sql, array $params = array() ): array {
		if ( ! $this->tableExists || ! isset( $this->rows[ $params[0] ] ) ) {
			return array();
		}
		return array( array( 'jkey' => $params[0] ) );
	}
}

function replay_error( ReplayGuard $guard, string $jti, int $now = 1000 ): ?PapError {
	try {
		$guard->remember( 'https://agent.example/agent.json', $jti, $now, $now + 120 );
		return null;
	} catch ( PapError $e ) {
		return $e;
	}
}

$db    = new FakeJtiDb();
$guard = new ReplayGuard( $db );
check( null === replay_error( $guard, 'jti-1' ), 'a fresh jti is accepted' );
$e = replay_error( $guard, 'jti-1' );
check( null !== $e && 'invalid_session' === $e->error() && 400 === $e->status(), 'a reused jti is a replay' );
check( null === replay_error( $guard, 'jti-2' ), 'another jti is accepted' );
check( null === replay_error( $guard, 'jti-1', 2000 ), 'an expired jti is forgotten' );

// The lenassecrets.com failure: the jtis table is gone, and the first Session JWT was called a replay.
$e = replay_error( new ReplayGuard( new FakeJtiDb( false ) ), 'jti-1' );
check( null !== $e && 'server_error' === $e->error() && 500 === $e->status(), 'a missing table is a server error, not a replay' );
check( null !== $e && ! str_contains( $e->getMessage(), 'already used' ), 'a missing table is not reported as already used' );

// Schema problems: a missing table, a table with old columns, and healthy ones.
$found = array();
foreach ( Schema::COLUMNS as $table => $columns ) {
	$found[ $table ] = $columns;
}
check( array() === Schema::problems( $found ), 'healthy tables have no problems' );
unset( $found['jtis'] );
$found['events'] = array( 'seq', 'conversation_id', 'type', 'body' );
$problems        = Schema::problems( $found );
check( array_key_exists( 'jtis', $problems ) && null === $problems['jtis'], 'a missing table is reported' );
check( array( 'event_id', 'created_at' ) === ( $problems['events'] ?? null ), 'missing columns are reported' );
check( 2 === count( $problems ), 'only the broken tables are reported' );
