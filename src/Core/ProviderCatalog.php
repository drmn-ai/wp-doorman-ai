<?php
/**
 * Documented chat and voice choices for Settings → Doorman.ai.
 *
 * The settings screen and its script both read this list, so a preset, its default,
 * and the Custom escape hatch stay in one place. A saved value that is not in the
 * list is kept: the screen selects Custom and shows the saved text.
 *
 * Chat presets follow the xAI and OpenAI docs. Deepgram think models are the managed
 * ids published at https://agent.deepgram.com/v1/agent/settings/think/models . Speech
 * and speak choices are the documented Voice Agent listen models and a curated set of
 * Aura-2 and Flux voices. xAI voices are the five documented realtime voices.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

final class ProviderCatalog {

	/** Sentinel posted by the Custom… option. It is never stored as a model id. */
	public const CUSTOM = '__custom__';

	public const CHAT_XAI    = 'xai';
	public const CHAT_OPENAI = 'openai';
	public const CHAT_CUSTOM = 'custom';

	public const XAI_BASE    = 'https://api.x.ai/v1';
	public const OPENAI_BASE = 'https://api.openai.com/v1';

	public const XAI_CONSOLE    = 'https://console.x.ai/';
	public const OPENAI_CONSOLE = 'https://platform.openai.com/api-keys';

	/**
	 * @return array<string,array{label:string,base_url:string,console:string,console_label:string,default_model:string,models:array<string,string>}>
	 */
	public static function chatProviders(): array {
		return array(
			self::CHAT_XAI    => array(
				'label'          => 'xAI (Grok)',
				'base_url'       => self::XAI_BASE,
				'console'        => self::XAI_CONSOLE,
				'console_label'  => 'console.x.ai',
				'default_model'  => 'grok-4.7',
				'models'         => array(
					'grok-4.7' => 'grok-4.7 — flagship chat model',
				),
			),
			self::CHAT_OPENAI => array(
				'label'          => 'OpenAI',
				'base_url'       => self::OPENAI_BASE,
				'console'        => self::OPENAI_CONSOLE,
				'console_label'  => 'platform.openai.com',
				'default_model'  => 'gpt-5.5',
				'models'         => array(
					'gpt-5.5'      => 'gpt-5.5 — flagship',
					'gpt-5.4'      => 'gpt-5.4 — more affordable flagship',
					'gpt-5.4-mini' => 'gpt-5.4-mini — mini',
					'gpt-5.2'      => 'gpt-5.2 — previous flagship',
				),
			),
			self::CHAT_CUSTOM => array(
				'label'          => 'Custom OpenAI-compatible',
				'base_url'       => '',
				'console'        => '',
				'console_label'  => '',
				'default_model'  => '',
				'models'         => array(),
			),
		);
	}

	/** xAI, OpenAI, or custom. Comparison ignores case and a trailing slash. */
	public static function chatProviderId( string $baseUrl ): string {
		$normal = self::normalizeBaseUrl( $baseUrl );
		foreach ( self::chatProviders() as $id => $provider ) {
			if ( '' !== $provider['base_url'] && $normal === self::normalizeBaseUrl( $provider['base_url'] ) ) {
				return $id;
			}
		}
		return self::CHAT_CUSTOM;
	}

	public static function normalizeBaseUrl( string $url ): string {
		return strtolower( rtrim( trim( $url ), '/' ) );
	}

	/** @return array<string,string> */
	public static function chatModels( string $providerId ): array {
		$providers = self::chatProviders();
		return $providers[ $providerId ]['models'] ?? array();
	}

	public static function chatDefaultModel( string $providerId ): string {
		$providers = self::chatProviders();
		return $providers[ $providerId ]['default_model'] ?? '';
	}

	/** @return array<string,string> Documented xAI realtime voices. `eve` is the default. */
	public static function xaiVoices(): array {
		return array(
			'eve' => 'eve — energetic, upbeat',
			'ara' => 'ara — warm, friendly',
			'rex' => 'rex — confident, clear',
			'sal' => 'sal — smooth, balanced',
			'leo' => 'leo — authoritative, strong',
		);
	}

	/** @return array<string,string> `grok-voice-latest` is the default. */
	public static function xaiVoiceModels(): array {
		return array(
			'grok-voice-latest' => 'grok-voice-latest — default, tracks the current voice model',
			'grok-voice-3.0'    => 'grok-voice-3.0 — Grok Voice 3.0',
		);
	}

	/** @return array<string,string> Deepgram listen models. `nova-3` is the default. */
	public static function listenModels(): array {
		return array(
			'nova-3'          => 'nova-3 — default speech model',
			'nova-2'          => 'nova-2',
			'flux-general-en' => 'flux-general-en — Flux, uses the v2 API',
		);
	}

	/**
	 * Deepgram-managed think models, keyed by provider id.
	 * The default for `open_ai` stays `gpt-4o-mini`, which is also Voice::DEFAULT_THINK_MODEL.
	 *
	 * @return array<string,array{default:string,models:array<string,string>}>
	 */
	public static function think(): array {
		return array(
			'open_ai'   => array(
				'default' => 'gpt-4o-mini',
				'models'  => array(
					'gpt-4o-mini'   => 'GPT-4o mini (gpt-4o-mini)',
					'gpt-6.1-terra' => 'GPT-6.1 Terra (gpt-6.1-terra)',
					'gpt-6-luna'    => 'GPT-6 Luna (gpt-6-luna)',
					'gpt-5.6-terra' => 'GPT-5.6 Terra (gpt-5.6-terra)',
					'gpt-5.6-luna'  => 'GPT-5.6 Luna (gpt-5.6-luna)',
					'gpt-5.5'       => 'GPT-5.5 (gpt-5.5)',
					'gpt-5.4'       => 'GPT-5.4 (gpt-5.4)',
					'gpt-5.4-mini'  => 'GPT-5.4 mini (gpt-5.4-mini)',
					'gpt-5.4-nano'  => 'GPT-5.4 nano (gpt-5.4-nano)',
					'gpt-5.2'       => 'GPT-5.2 (gpt-5.2)',
					'gpt-5.1'       => 'GPT-5.1 (gpt-5.1)',
					'gpt-4.1'       => 'GPT-4.1 (gpt-4.1)',
					'gpt-4.1-mini'  => 'GPT-4.1 mini (gpt-4.1-mini)',
					'gpt-4o'        => 'GPT-4o (gpt-4o)',
				),
			),
			'anthropic' => array(
				'default' => 'claude-haiku-4-5',
				'models'  => array(
					'claude-haiku-4-5'  => 'Claude Haiku 4.5 (claude-haiku-4-5)',
					'claude-haiku-5-5'  => 'Claude Haiku 5.5 (claude-haiku-5-5)',
					'claude-sonnet-4-6' => 'Claude Sonnet 4.6 (claude-sonnet-4-6)',
					'claude-sonnet-5'   => 'Claude Sonnet 5 (claude-sonnet-5)',
					'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (claude-sonnet-5-5)',
				),
			),
			'google'    => array(
				'default' => 'gemini-3.5-flash',
				'models'  => array(
					'gemini-3.5-flash'      => 'Gemini 3.5 Flash (gemini-3.5-flash)',
					'gemini-3.8-flash'      => 'Gemini 3.8 Flash (gemini-3.8-flash)',
					'gemini-3.6-flash'      => 'Gemini 3.6 Flash (gemini-3.6-flash)',
					'gemini-3.5-flash-lite' => 'Gemini 3.5 Flash Lite (gemini-3.5-flash-lite)',
					'gemini-3.1-pro-preview' => 'Gemini 3.1 Pro Preview (gemini-3.1-pro-preview)',
					'gemini-3.1-flash-lite' => 'Gemini 3.1 Flash Lite (gemini-3.1-flash-lite)',
					'gemini-3-flash-preview' => 'Gemini 3.0 Flash Preview (gemini-3-flash-preview)',
					'gemini-2.5-flash-lite' => 'Gemini 2.5 Flash Lite (gemini-2.5-flash-lite)',
				),
			),
			'groq'      => array(
				'default' => 'openai/gpt-oss-20b',
				'models'  => array(
					'openai/gpt-oss-20b' => 'GPT OSS 20B (openai/gpt-oss-20b)',
				),
			),
			'nvidia'    => array(
				'default' => 'nvidia/nemotron-3.5-lightning-30b-a3b',
				'models'  => array(
					'nvidia/nemotron-3.5-lightning-30b-a3b' => 'Nemotron 3.5 Lightning 30B (nvidia/nemotron-3.5-lightning-30b-a3b)',
				),
			),
			'deepgram'  => array(
				'default' => 'think-fast',
				'models'  => array(
					'think-fast'                => 'Think Fast (think-fast)',
					'phonellm-mini-alpha-2-fp8' => 'PhoneLLM Mini (phonellm-mini-alpha-2-fp8)',
				),
			),
		);
	}

	/** @return array<string,string> */
	public static function thinkModels( string $provider ): array {
		$think = self::think();
		$id    = Voice::thinkProvider( $provider );
		return $think[ $id ]['models'];
	}

	public static function thinkDefault( string $provider ): string {
		$think = self::think();
		$id    = Voice::thinkProvider( $provider );
		return $think[ $id ]['default'];
	}

	/**
	 * Curated Aura-2 and Flux speak voices. `aura-2-thalia-en` is the default.
	 * Any other Deepgram voice id is still accepted through Custom.
	 *
	 * @return array<string,string>
	 */
	public static function speakVoices(): array {
		return array(
			'aura-2-thalia-en'    => 'aura-2-thalia-en — clear, confident, energetic',
			'aura-2-andromeda-en' => 'aura-2-andromeda-en — casual, expressive',
			'aura-2-apollo-en'    => 'aura-2-apollo-en — confident, comfortable',
			'aura-2-orion-en'     => 'aura-2-orion-en — approachable, calm',
			'aura-2-arcas-en'     => 'aura-2-arcas-en — natural, smooth, clear',
			'aura-2-luna-en'      => 'aura-2-luna-en — friendly, natural',
			'aura-2-asteria-en'   => 'aura-2-asteria-en — clear, confident, knowledgeable',
			'aura-2-helena-en'    => 'aura-2-helena-en — caring, natural, friendly',
			'aura-2-aries-en'     => 'aura-2-aries-en — warm, energetic',
			'aura-2-athena-en'    => 'aura-2-athena-en — calm, smooth, professional',
			'aura-2-orpheus-en'   => 'aura-2-orpheus-en — professional, clear, confident',
			'flux-kit-en'         => 'flux-kit-en — friendly, energetic, British (Flux v2)',
			'flux-alexis-en'      => 'flux-alexis-en — clear, professional, American (Flux v2)',
		);
	}

	/**
	 * How a saved value maps onto a dropdown. A known id selects that option.
	 * Anything else selects Custom and keeps the saved text.
	 *
	 * @param array<string,string> $options
	 * @return array{choice:string,custom:string}
	 */
	public static function match( string $value, array $options ): array {
		if ( array_key_exists( $value, $options ) ) {
			return array(
				'choice' => $value,
				'custom' => '',
			);
		}
		return array(
			'choice' => self::CUSTOM,
			'custom' => $value,
		);
	}

	/**
	 * The value to store for a preset-or-custom field.
	 *
	 * Null means that input was not posted. When none of them were posted, the result is null
	 * so the caller can keep the saved value. Custom stores the custom text, or $fallback when
	 * that text is empty and empty is not allowed. A posted choice is stored as-is, including
	 * one that is not in the current catalog, so an older or hand-edited id is not rewritten.
	 * The direct field is the previous plain text input.
	 */
	public static function resolvePosted( ?string $choice, ?string $custom, ?string $direct, string $fallback, bool $allowEmpty ): ?string {
		if ( null !== $choice ) {
			if ( self::CUSTOM === $choice ) {
				$value = null !== $custom ? $custom : '';
				if ( '' === $value && ! $allowEmpty ) {
					return $fallback;
				}
				return $value;
			}
			if ( '' === $choice && ! $allowEmpty ) {
				return $fallback;
			}
			return $choice;
		}
		if ( null !== $direct ) {
			if ( '' === $direct && ! $allowEmpty ) {
				return $fallback;
			}
			return $direct;
		}
		return null;
	}

	/**
	 * Catalog passed to the settings script. Labels here are the same strings the dropdowns render.
	 *
	 * @return array<string,mixed>
	 */
	public static function clientCatalog(): array {
		$chat = array();
		foreach ( self::chatProviders() as $id => $provider ) {
			$chat[ $id ] = array(
				'baseUrl'       => $provider['base_url'],
				'console'       => $provider['console'],
				'consoleLabel'  => $provider['console_label'],
				'defaultModel'  => $provider['default_model'],
				'models'        => self::pairs( $provider['models'] ),
			);
		}
		$think = array();
		foreach ( self::think() as $id => $provider ) {
			$think[ $id ] = array(
				'defaultModel' => $provider['default'],
				'models'       => self::pairs( $provider['models'] ),
			);
		}
		return array(
			'custom'          => self::CUSTOM,
			'xaiBase'         => self::XAI_BASE,
			'chat'            => $chat,
			'xaiVoices'       => self::pairs( self::xaiVoices() ),
			'xaiVoiceModels'  => self::pairs( self::xaiVoiceModels() ),
			'listen'          => self::pairs( self::listenModels() ),
			'think'           => $think,
			'speak'           => self::pairs( self::speakVoices() ),
		);
	}

	/**
	 * @param array<string,string> $options
	 * @return array<int,array{id:string,label:string}>
	 */
	private static function pairs( array $options ): array {
		$out = array();
		foreach ( $options as $id => $label ) {
			$out[] = array(
				'id'    => (string) $id,
				'label' => $label,
			);
		}
		return $out;
	}
}
