<?php
/**
 * A capability that reads its toggle and fields from the Doorman.ai settings.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress\Capabilities;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\AbstractCapability;
use DoormanAi\WordPress\Plugin;

abstract class PluginCapability extends AbstractCapability {

	public function __construct( protected Plugin $plugin ) {}

	public function wantsEnabled(): bool {
		$row = $this->row();
		if ( ! array_key_exists( 'enabled', $row ) ) {
			return $this->defaultEnabled();
		}
		return (bool) $row['enabled'];
	}

	/** @return array<string,mixed> */
	protected function row(): array {
		$all = $this->plugin->setting( 'capabilities' );
		$id  = $this->id();
		if ( ! is_array( $all ) || ! isset( $all[ $id ] ) || ! is_array( $all[ $id ] ) ) {
			return array();
		}
		return $all[ $id ];
	}

	protected function stored( string $key, string $default = '' ): string {
		$value = $this->row()[ $key ] ?? $default;
		return is_scalar( $value ) ? (string) $value : $default;
	}
}
