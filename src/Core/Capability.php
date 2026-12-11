<?php
/**
 * A self-contained capability: metadata, settings, tools, and the hooks a host wires up.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/**
 * One module the assistant can offer. Core ships several. An add-on plugin registers its own
 * through the `doorman_ai_register_capabilities` action, using this same interface.
 *
 * `enabled()` is the live switch: the site owner's toggle and any dependency (for example
 * WooCommerce) both have to hold. `wantsEnabled()` is the toggle alone, so a dependency that
 * is missing today can still keep the owner's choice.
 */
interface Capability {

	/** Stable slug: a letter, then letters, digits, or hyphens, up to 64 characters. */
	public function id(): string;

	public function title(): string;

	public function description(): string;

	/**
	 * Where it comes from. `source` is `bundled` (shipped in this plugin) or `addon`.
	 * `tier` is a short label such as `core` or `pro`, shown on the settings page.
	 *
	 * @return array{source:string,tier:string}
	 */
	public function meta(): array;

	/** False when a dependency is missing. A missing dependency keeps the capability off. */
	public function available(): bool;

	/** Why it is unavailable, for the settings page. Empty when it is available. */
	public function requirement(): string;

	/** The saved toggle, ignoring whether the dependency is met right now. */
	public function wantsEnabled(): bool;

	/** On for visitors and agents: the toggle is on and the dependency is met. */
	public function enabled(): bool;

	/** Used when the site has not saved a choice for this capability yet. */
	public function defaultEnabled(): bool;

	/**
	 * Lines added to the assistant's instructions. Keep them stable for a channel: nothing
	 * from the current question, so the provider can keep them in its prompt cache.
	 *
	 * @param array<string,mixed> $context `channel` is `web`, `voice`, or `agent`.
	 * @return array<int,string>
	 */
	public function prompt( array $context ): array;

	/**
	 * Tools the assistant may call. Each entry is a function definition plus a handler.
	 * `channels`, when set, limits the tool to those channels.
	 *
	 * The handler is `function (array $args, array $context): array|string`.
	 *
	 * @param array<string,mixed> $context
	 * @return array<int,array<string,mixed>>
	 */
	public function tools( array $context ): array;

	/**
	 * One entry for `poppy.json`'s `capabilities` list, or an empty array to add nothing.
	 *
	 * @return array<string,mixed>
	 */
	public function discovery(): array;

	/**
	 * Values merged into the chat widget's configuration.
	 *
	 * @return array<string,mixed>
	 */
	public function widget(): array;

	/**
	 * Admin fields under this capability. Stored at `capabilities[id][key]`.
	 *
	 * @return array<int,array{key:string,type:string,label:string,help?:string}>
	 */
	public function fields(): array;

	/**
	 * @param array<string,mixed> $input Raw fields for this capability, including `enabled`.
	 * @param array<string,mixed> $old   Previously stored fields.
	 * @return array<string,mixed>
	 */
	public function sanitize( array $input, array $old ): array;

	/** WordPress hooks that must exist whether or not the capability is currently on. */
	public function boot(): void;

	/** REST routes. Called only while the capability is on. */
	public function registerRoutes(): void;

	/** Extra admin markup after the settings form, such as a list of saved records. */
	public function adminAfter(): void;
}
