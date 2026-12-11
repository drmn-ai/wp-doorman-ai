<?php
/**
 * Buttons and other actions a tool asks the chat widget to show.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

final class ActionList {

	/** @var array<int,array<string,mixed>> */
	private array $items = array();

	/** @param array<string,mixed> $action */
	public function add( array $action ): void {
		$type = isset( $action['type'] ) && is_string( $action['type'] ) ? $action['type'] : '';
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,31}$/', $type ) ) {
			return;
		}
		$clean = array( 'type' => $type );
		foreach ( array( 'label' ) as $key ) {
			if ( isset( $action[ $key ] ) && is_string( $action[ $key ] ) ) {
				$clean[ $key ] = mb_substr( trim( $action[ $key ] ), 0, 160 );
			}
		}
		if ( isset( $action['url'] ) && is_string( $action['url'] ) && preg_match( '#^https?://#i', $action['url'] ) ) {
			$clean['url'] = mb_substr( $action['url'], 0, 500 );
		}
		foreach ( array( 'product_id', 'variation_id', 'quantity' ) as $key ) {
			if ( isset( $action[ $key ] ) && is_numeric( $action[ $key ] ) ) {
				$clean[ $key ] = (int) $action[ $key ];
			}
		}
		foreach ( $this->items as $have ) {
			if ( $have['type'] === $clean['type']
				&& (int) ( $have['product_id'] ?? 0 ) === (int) ( $clean['product_id'] ?? 0 )
				&& (int) ( $have['variation_id'] ?? 0 ) === (int) ( $clean['variation_id'] ?? 0 ) ) {
				return;
			}
		}
		$this->items[] = $clean;
	}

	/** @return array<int,array<string,mixed>> */
	public function all(): array {
		return $this->items;
	}
}
