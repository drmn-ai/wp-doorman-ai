<?php
/**
 * Defaults for a capability, so an add-on only writes the parts it uses.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

abstract class AbstractCapability implements Capability {

	public function meta(): array {
		return array(
			'source' => 'addon',
			'tier'   => '',
		);
	}

	public function available(): bool {
		return true;
	}

	public function requirement(): string {
		return '';
	}

	public function wantsEnabled(): bool {
		return $this->defaultEnabled();
	}

	public function enabled(): bool {
		return $this->available() && $this->wantsEnabled();
	}

	public function defaultEnabled(): bool {
		return true;
	}

	public function prompt( array $context ): array {
		return array();
	}

	public function tools( array $context ): array {
		return array();
	}

	public function discovery(): array {
		return array();
	}

	public function widget(): array {
		return array();
	}

	public function fields(): array {
		return array();
	}

	public function sanitize( array $input, array $old ): array {
		return array(
			'enabled' => empty( $input['enabled'] ) ? 0 : 1,
		);
	}

	public function boot(): void {}

	public function registerRoutes(): void {}

	public function adminAfter(): void {}
}
