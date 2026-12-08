<?php
/**
 * Minimal PSR-4 autoloader for Doorman.ai and its bundled libraries.
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class ): void {
		static $map = null;
		if ( null === $map ) {
			$root = dirname( __DIR__ );
			$map  = array(
				'DoormanAi\\'               => $root . '/src/',
				'phpseclib3\\'              => $root . '/lib/phpseclib3/',
				'ParagonIE\\ConstantTime\\' => $root . '/lib/ParagonIE/ConstantTime/',
			);
		}
		foreach ( $map as $prefix => $dir ) {
			if ( 0 === strncmp( $class, $prefix, strlen( $prefix ) ) ) {
				$file = $dir . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
				if ( is_file( $file ) ) {
					require $file;
				}
				return;
			}
		}
	}
);

require_once dirname( __DIR__ ) . '/lib/phpseclib3/bootstrap.php';
require_once __DIR__ . '/Core/Contracts.php';
