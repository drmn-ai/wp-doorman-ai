<?php
/**
 * Runs one capability tool and collects any widget action it returns.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

final class ToolRunner {

	/**
	 * Keeps a tool's arguments small: scalars and a few levels of arrays, nothing else.
	 *
	 * @return array<string,mixed>
	 */
	public static function arguments( string $raw ): array {
		if ( strlen( $raw ) > 4000 ) {
			$raw = substr( $raw, 0, 4000 );
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? self::scalars( $data, 0 ) : array();
	}

	/**
	 * Runs the named tool. Null when no active tool has that name.
	 * An `action` key on the handler's array is also added to $actions for the widget.
	 *
	 * @param array<int,array<string,mixed>> $tools
	 * @param array<string,mixed>            $args
	 * @param array<string,mixed>            $context
	 * @return array<string,mixed>|null
	 */
	public static function call( array $tools, string $name, array $args, array $context, ActionList $actions ): ?array {
		$handle = null;
		foreach ( $tools as $tool ) {
			if ( ( $tool['name'] ?? '' ) === $name && is_callable( $tool['handle'] ?? null ) ) {
				$handle = $tool['handle'];
				break;
			}
		}
		if ( null === $handle ) {
			return null;
		}
		try {
			$result = $handle( $args, $context );
		} catch ( \Throwable $e ) {
			return array( 'error' => 'The tool failed.' );
		}
		if ( is_string( $result ) ) {
			return array( 'message' => mb_substr( $result, 0, 4000 ) );
		}
		if ( ! is_array( $result ) ) {
			return array( 'error' => 'The tool returned nothing.' );
		}
		if ( isset( $result['action'] ) && is_array( $result['action'] ) ) {
			$actions->add( $result['action'] );
		}
		return $result;
	}

	/**
	 * @param array<mixed> $data
	 * @return array<string|int,mixed>
	 */
	private static function scalars( array $data, int $depth ): array {
		if ( $depth > 4 ) {
			return array();
		}
		$out = array();
		$n   = 0;
		foreach ( $data as $key => $value ) {
			if ( $n++ > 40 ) {
				break;
			}
			if ( ! is_string( $key ) && ! is_int( $key ) ) {
				continue;
			}
			if ( is_string( $value ) ) {
				$out[ $key ] = mb_substr( $value, 0, 1000 );
			} elseif ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
				$out[ $key ] = $value;
			} elseif ( is_array( $value ) ) {
				$out[ $key ] = self::scalars( $value, $depth + 1 );
			}
		}
		return $out;
	}
}
