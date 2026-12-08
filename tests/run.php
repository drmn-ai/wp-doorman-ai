<?php
/**
 * Runs the core unit tests with no WordPress and no PHPUnit: php tests/run.php
 */

declare(strict_types=1);

// The plugin files refuse to load unless WordPress defined this. The unit tests have no WordPress.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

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
