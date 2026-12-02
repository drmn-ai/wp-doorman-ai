<?php
/**
 * Runs the core unit tests with no WordPress and no PHPUnit: php tests/run.php
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/src/autoload.php';

$failures = 0;
$count    = 0;

function check( bool $ok, string $name ): void {
	global $failures, $count;
	++$count;
	if ( ! $ok ) {
		++$failures;
		fwrite( STDERR, "FAIL: {$name}\n" );
	}
}

foreach ( glob( __DIR__ . '/*Test.php' ) as $file ) {
	require $file;
}

echo "{$count} checks, {$failures} failed\n";
exit( $failures ? 1 : 0 );
