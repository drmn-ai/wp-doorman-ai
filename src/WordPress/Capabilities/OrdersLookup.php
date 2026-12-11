<?php
/**
 * Signed-in WooCommerce order lookup, as a capability.
 *
 * The lookup itself stays in WpAccounts, which is what personal agents already use.
 * This module owns the on/off switch. Leaving it on (the default) keeps the previous
 * behavior: orders:read is offered whenever WooCommerce is active and account sign-in is on.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress\Capabilities;

defined( 'ABSPATH' ) || exit;

use DoormanAi\WordPress\WpAccounts;

final class OrdersLookup extends PluginCapability {

	public function id(): string {
		return 'woocommerce-orders';
	}

	public function title(): string {
		return __( 'Signed-in order lookup', 'doorman-ai' );
	}

	public function description(): string {
		return __( 'A customer who connects their personal agent can let it read their own orders: status, items, totals, shipping, and tracking. Read-only. Turning this off removes orders:read; account sign-in can stay on.', 'doorman-ai' );
	}

	public function meta(): array {
		return array(
			'source' => 'bundled',
			'tier'   => 'core',
		);
	}

	public function available(): bool {
		return WpAccounts::shop();
	}

	public function requirement(): string {
		return __( 'WooCommerce needs to be active.', 'doorman-ai' );
	}

	public function defaultEnabled(): bool {
		return true;
	}

	public function boot(): void {
		add_filter( 'doorman_ai_scopes', array( $this, 'scopes' ) );
	}

	/**
	 * Drops orders:read when the site owner has turned this capability off.
	 * While it is on, WpAccounts keeps offering the scope exactly as before.
	 *
	 * @param array<string,array<string,mixed>> $scopes
	 * @return array<string,array<string,mixed>>
	 */
	public function scopes( array $scopes ): array {
		if ( ! $this->enabled() ) {
			unset( $scopes['orders:read'] );
		}
		return $scopes;
	}

	public function discovery(): array {
		return array(
			'title'       => $this->title(),
			'description' => __( 'A signed-in personal agent can read that customer\'s own orders. Read-only: nothing can be changed, cancelled, or placed.', 'doorman-ai' ),
			'source'      => 'bundled',
			'tier'        => 'core',
			'scopes'      => array( 'orders:read' ),
		);
	}
}
