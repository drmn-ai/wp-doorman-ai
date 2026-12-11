<?php
/**
 * Collects capabilities and the pieces each one contributes while it is on.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

final class CapabilityRegistry {

	/** @var array<string,Capability> */
	private array $items = array();

	/** A letter, then up to 63 letters, digits, or hyphens. */
	public static function validId( string $id ): bool {
		return 1 === preg_match( '/^[a-z][a-z0-9-]{0,63}$/', $id );
	}

	/**
	 * Registers a capability. A duplicate or an invalid id is refused and the first one stays,
	 * so an add-on cannot replace a capability that is already registered.
	 */
	public function register( Capability $capability ): bool {
		$id = $capability->id();
		if ( ! self::validId( $id ) || isset( $this->items[ $id ] ) ) {
			return false;
		}
		$this->items[ $id ] = $capability;
		return true;
	}

	/** @return array<string,Capability> Registration order. */
	public function all(): array {
		return $this->items;
	}

	public function get( string $id ): ?Capability {
		return $this->items[ $id ] ?? null;
	}

	/** @return array<string,Capability> On, and with their dependency met. */
	public function active(): array {
		$out = array();
		foreach ( $this->items as $id => $capability ) {
			if ( $capability->available() && $capability->enabled() ) {
				$out[ $id ] = $capability;
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $context
	 * @return array<int,string>
	 */
	public function prompts( array $context ): array {
		$lines = array();
		foreach ( $this->active() as $capability ) {
			foreach ( $capability->prompt( $context ) as $line ) {
				if ( is_string( $line ) && '' !== trim( $line ) ) {
					$lines[] = $line;
				}
			}
		}
		return $lines;
	}

	/**
	 * Tools for this channel. The first capability to claim a name keeps it.
	 *
	 * @param array<string,mixed> $context
	 * @return array<int,array<string,mixed>>
	 */
	public function tools( array $context ): array {
		$channel = (string) ( $context['channel'] ?? 'web' );
		$tools   = array();
		$seen    = array();
		foreach ( $this->active() as $capability ) {
			foreach ( $capability->tools( $context ) as $tool ) {
				if ( ! is_array( $tool ) ) {
					continue;
				}
				$name = isset( $tool['name'] ) && is_string( $tool['name'] ) ? $tool['name'] : '';
				if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $name ) || isset( $seen[ $name ] ) ) {
					continue;
				}
				if ( ! is_callable( $tool['handle'] ?? null ) ) {
					continue;
				}
				$channels = $tool['channels'] ?? null;
				if ( is_array( $channels ) && ! in_array( $channel, $channels, true ) ) {
					continue;
				}
				$seen[ $name ] = true;
				$tools[]       = $tool;
			}
		}
		return $tools;
	}

	/**
	 * OpenAI-style tool definitions, without handlers, for the chat completions API.
	 *
	 * @param array<int,array<string,mixed>> $tools
	 * @return array<int,array<string,mixed>>
	 */
	public static function chatSchema( array $tools ): array {
		$out = array();
		foreach ( $tools as $tool ) {
			$out[] = array(
				'type'     => 'function',
				'function' => array(
					'name'        => (string) $tool['name'],
					'description' => (string) ( $tool['description'] ?? '' ),
					'parameters'  => is_array( $tool['parameters'] ?? null ) ? $tool['parameters'] : array( 'type' => 'object', 'properties' => array() ),
				),
			);
		}
		return $out;
	}

	/**
	 * Tool definitions for the voice session, which names the function at the top level.
	 *
	 * @param array<string,mixed> $context
	 * @return array<int,array<string,mixed>>
	 */
	public function voiceSchema( array $context ): array {
		$out = array();
		foreach ( $this->tools( $context ) as $tool ) {
			$out[] = array(
				'type'        => 'function',
				'name'        => (string) $tool['name'],
				'description' => (string) ( $tool['description'] ?? '' ),
				'parameters'  => is_array( $tool['parameters'] ?? null ) ? $tool['parameters'] : array( 'type' => 'object', 'properties' => array() ),
			);
		}
		return $out;
	}

	/** @return array<int,array<string,mixed>> */
	public function discovery(): array {
		$out = array();
		foreach ( $this->active() as $capability ) {
			$entry = $capability->discovery();
			if ( $entry ) {
				$entry['id'] = $capability->id();
				$out[]       = $entry;
			}
		}
		return $out;
	}

	/** @return array<string,mixed> */
	public function widget(): array {
		$out = array();
		foreach ( $this->active() as $capability ) {
			$piece = $capability->widget();
			if ( $piece ) {
				$out = array_replace_recursive( $out, $piece );
			}
		}
		return $out;
	}

	public function boot(): void {
		foreach ( $this->items as $capability ) {
			$capability->boot();
		}
	}

	public function registerRoutes(): void {
		foreach ( $this->active() as $capability ) {
			$capability->registerRoutes();
		}
	}

	/**
	 * @param array<string,mixed> $input Posted `capabilities` rows.
	 * @param array<string,mixed> $old   Previously stored rows, including ones from an add-on that is not loaded.
	 * @return array<string,mixed>
	 */
	public function sanitize( array $input, array $old ): array {
		$out = $old;
		foreach ( $this->items as $id => $capability ) {
			$row  = is_array( $input[ $id ] ?? null ) ? $input[ $id ] : array();
			$prev = is_array( $old[ $id ] ?? null ) ? $old[ $id ] : array();
			$clean = $capability->sanitize( $row, $prev );
			$out[ $id ] = is_array( $clean ) ? $clean : $prev;
		}
		return $out;
	}
}
