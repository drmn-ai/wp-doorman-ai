<?php
/**
 * Voice sessions for the website widget.
 *
 * xAI uses a short-lived client secret and its realtime WebSocket. Deepgram uses a
 * short-lived JWT from /v1/auth/grant and one Voice Agent WebSocket. The Deepgram API
 * key never leaves the server. Chat stays on whatever OpenAI-compatible provider is configured.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

final class Voice {

	public const PROVIDER_XAI      = 'xai';
	public const PROVIDER_DEEPGRAM = 'deepgram';

	/** wp-config.php constant for the Deepgram API key. When defined, the settings field is hidden. */
	public const KEY_CONSTANT = 'DOORMAN_AI_DEEPGRAM_API_KEY';

	public const GRANT_URL = 'https://api.deepgram.com/v1/auth/grant';
	public const GRANT_TTL = 30;

	/** Matches the widget's microphone and playback rate. */
	public const SAMPLE_RATE = 24000;

	/** Managed LLMs reject a longer system prompt. A custom endpoint does not. */
	public const PROMPT_LIMIT   = 25000;
	public const GREETING_LIMIT = 500;

	/** Kept at the end of a capped prompt so the voice agent still knows it can search the site. */
	public const SEARCH_NOTE = "\n\nUse the search_site tool to look up anything the site information above doesn't answer.";

	public const DEFAULT_LISTEN         = 'nova-3';
	public const DEFAULT_THINK_PROVIDER = 'open_ai';
	public const DEFAULT_THINK_MODEL    = 'gpt-4o-mini';
	public const DEFAULT_SPEAK          = 'aura-2-thalia-en';

	/** @var array<string,string> Region code => Voice Agent WebSocket URL. Empty is the global endpoint. */
	public const REGIONS = array(
		''   => 'wss://agent.deepgram.com/v1/agent/converse',
		'us' => 'wss://api.us.deepgram.com/v1/agent/converse',
		'eu' => 'wss://api.eu.deepgram.com/v1/agent/converse',
		'au' => 'wss://api.au.deepgram.com/v1/agent/converse',
		'in' => 'wss://api.in.deepgram.com/v1/agent/converse',
	);

	/** @var array<int,string> */
	public const THINK_PROVIDERS = array( 'open_ai', 'anthropic', 'google', 'groq', 'nvidia', 'deepgram' );

	/** Anything other than `deepgram` is xAI, including a missing value from an older install. */
	public static function provider( string $value ): string {
		return self::PROVIDER_DEEPGRAM === strtolower( trim( $value ) ) ? self::PROVIDER_DEEPGRAM : self::PROVIDER_XAI;
	}

	/**
	 * Whether voice can be offered, before the site's own HTTPS check.
	 * xAI still needs its chat key and https://api.x.ai. Deepgram needs only its own key.
	 */
	public static function ready( string $provider, bool $enabled, string $chatKey, string $chatHost, string $deepgramKey ): bool {
		if ( ! $enabled ) {
			return false;
		}
		if ( self::PROVIDER_DEEPGRAM === self::provider( $provider ) ) {
			return '' !== trim( $deepgramKey );
		}
		return '' !== trim( $chatKey ) && 'api.x.ai' === $chatHost;
	}

	/** The constant's name when wp-config.php defines it. */
	public static function constantName(): ?string {
		return defined( self::KEY_CONSTANT ) ? self::KEY_CONSTANT : null;
	}

	/**
	 * The Deepgram key to use. A defined constant wins, even when it is empty, so a
	 * wp-config.php value is never mixed with one saved in the database.
	 */
	public static function apiKey( ?string $fromConstant, string $stored ): string {
		return null !== $fromConstant ? $fromConstant : $stored;
	}

	public static function thinkProvider( string $value ): string {
		$value = strtolower( trim( $value ) );
		return in_array( $value, self::THINK_PROVIDERS, true ) ? $value : self::DEFAULT_THINK_PROVIDER;
	}

	/** Unknown regions use the global endpoint. */
	public static function region( string $value ): string {
		$value = strtolower( trim( $value ) );
		return array_key_exists( $value, self::REGIONS ) ? $value : '';
	}

	public static function websocket( string $region ): string {
		return self::REGIONS[ self::region( $region ) ];
	}

	/**
	 * The custom think address when this provider will actually use it.
	 * Deepgram's own think provider rejects an endpoint.
	 */
	public static function effectiveEndpoint( string $thinkProvider, string $url ): string {
		if ( self::PROVIDER_DEEPGRAM === self::thinkProvider( $thinkProvider ) ) {
			return '';
		}
		return self::httpsUrl( $url );
	}

	/** Caps a managed prompt and keeps the site-search note when it is already on the end. */
	public static function capPrompt( string $prompt, bool $managed ): string {
		if ( ! $managed || mb_strlen( $prompt ) <= self::PROMPT_LIMIT ) {
			return $prompt;
		}
		$note = self::SEARCH_NOTE;
		if ( str_ends_with( $prompt, $note ) && mb_strlen( $note ) < self::PROMPT_LIMIT ) {
			return rtrim( mb_substr( $prompt, 0, self::PROMPT_LIMIT - mb_strlen( $note ) ) ) . $note;
		}
		return mb_substr( $prompt, 0, self::PROMPT_LIMIT );
	}

	/** An https URL with a host and no userinfo, or empty when it is not one. A fragment is dropped. */
	public static function httpsUrl( string $url ): string {
		$url = trim( preg_replace( '/#.*$/', '', trim( $url ) ) ?? '' );
		if ( '' === $url ) {
			return '';
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || '' === $parts['host'] ) {
			return '';
		}
		if ( 'https' !== strtolower( (string) $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * POST /v1/auth/grant. The key is the Token header, never the body.
	 *
	 * @return array{url:string,headers:array<string,string>,body:array{ttl_seconds:int}}
	 */
	public static function grantRequest( string $apiKey ): array {
		return array(
			'url'     => self::GRANT_URL,
			'headers' => array( 'Authorization' => 'Token ' . $apiKey ),
			'body'    => array( 'ttl_seconds' => self::GRANT_TTL ),
		);
	}

	/**
	 * The JWT from a grant response, or null when the provider refused or omitted it.
	 *
	 * @param array{status?:int,body?:string}|null $response
	 */
	public static function grantToken( ?array $response ): ?string {
		if ( ! is_array( $response ) || 200 !== (int) ( $response['status'] ?? 0 ) ) {
			return null;
		}
		$body  = json_decode( (string) ( $response['body'] ?? '' ), true );
		$token = is_array( $body ) ? ( $body['access_token'] ?? null ) : null;
		return is_string( $token ) && '' !== $token ? $token : null;
	}

	/**
	 * The xAI realtime client secret (`value`), or null.
	 *
	 * @param array{status?:int,body?:string}|null $response
	 */
	public static function xaiToken( ?array $response ): ?string {
		if ( ! is_array( $response ) || 200 !== (int) ( $response['status'] ?? 0 ) ) {
			return null;
		}
		$body  = json_decode( (string) ( $response['body'] ?? '' ), true );
		$token = is_array( $body ) ? ( $body['value'] ?? null ) : null;
		return is_string( $token ) && '' !== $token ? $token : null;
	}

	/**
	 * What the widget needs to open the call. An xAI payload keeps the original keys
	 * (`url`, `token`, `max_seconds`, `session`). Deepgram adds `provider`, `protocols`, and `settings`.
	 *
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	public static function clientConfig( array $args ): array {
		$minutes = 60 * max( 1, (int) ( $args['max_minutes'] ?? 5 ) );
		$token   = (string) ( $args['token'] ?? '' );
		if ( self::PROVIDER_DEEPGRAM === self::provider( (string) ( $args['provider'] ?? '' ) ) ) {
			return array(
				'provider'    => self::PROVIDER_DEEPGRAM,
				'url'         => self::websocket( (string) ( $args['region'] ?? '' ) ),
				'token'       => $token,
				'protocols'   => array( 'bearer', $token ),
				'max_seconds' => $minutes,
				'settings'    => self::settings( $args ),
			);
		}
		$host = (string) ( $args['chat_host'] ?? '' );
		return array(
			'url'         => 'wss://' . $host . '/v1/realtime?model=' . rawurlencode( (string) ( $args['voice_model'] ?? '' ) ),
			'token'       => $token,
			'max_seconds' => $minutes,
			'session'     => array(
				'voice'          => (string) ( $args['voice_name'] ?? '' ),
				'instructions'   => (string) ( $args['instructions'] ?? '' ),
				'turn_detection' => array( 'type' => 'server_vad' ),
				'audio'          => array(
					'input'  => array(
						'format' => array(
							'type' => 'audio/pcm',
							'rate' => self::SAMPLE_RATE,
						),
					),
					'output' => array(
						'format' => array(
							'type' => 'audio/pcm',
							'rate' => self::SAMPLE_RATE,
						),
					),
				),
				'tools'          => is_array( $args['tools'] ?? null ) ? $args['tools'] : array(),
			),
		);
	}

	/**
	 * The Settings message sent after Deepgram's Welcome. Audio is 24 kHz linear16, the same
	 * PCM the widget already records and plays.
	 *
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	public static function settings( array $args ): array {
		$listen = trim( (string) ( $args['listen_model'] ?? '' ) );
		$speak  = trim( (string) ( $args['speak_model'] ?? '' ) );
		$think  = self::thinkProvider( (string) ( $args['think_provider'] ?? '' ) );
		$model  = trim( (string) ( $args['think_model'] ?? '' ) );
		$listen = '' !== $listen ? $listen : self::DEFAULT_LISTEN;
		$speak  = '' !== $speak ? $speak : self::DEFAULT_SPEAK;
		$model  = '' !== $model ? $model : self::DEFAULT_THINK_MODEL;

		$endpoint = self::effectiveEndpoint( $think, (string) ( $args['think_endpoint'] ?? '' ) );
		$prompt   = self::capPrompt( (string) ( $args['instructions'] ?? '' ), '' === $endpoint );
		$thinkBody = array(
			'provider'  => array(
				'type'  => $think,
				'model' => $model,
			),
			'prompt'    => $prompt,
			'functions' => self::functions( is_array( $args['tools'] ?? null ) ? $args['tools'] : array() ),
		);
		if ( '' !== $endpoint ) {
			$thinkBody['endpoint'] = array( 'url' => $endpoint );
			// A key saved only for this address. The site's chat API key is never copied in.
			$key = trim( (string) ( $args['think_key'] ?? '' ) );
			if ( '' !== $key ) {
				$thinkBody['endpoint']['headers'] = array( 'authorization' => 'Bearer ' . $key );
			}
		}
		$agent = array(
			'listen' => array( 'provider' => self::listenProvider( $listen ) ),
			'think'  => $thinkBody,
			'speak'  => array( 'provider' => self::speakProvider( $speak ) ),
		);
		$greeting = trim( (string) ( $args['greeting'] ?? '' ) );
		if ( '' !== $greeting ) {
			$agent['greeting'] = mb_substr( $greeting, 0, self::GREETING_LIMIT );
		}
		return array(
			'type'  => 'Settings',
			'audio' => array(
				'input'  => array(
					'encoding'    => 'linear16',
					'sample_rate' => self::SAMPLE_RATE,
				),
				'output' => array(
					'encoding'    => 'linear16',
					'sample_rate' => self::SAMPLE_RATE,
					'container'   => 'none',
				),
			),
			'agent' => $agent,
		);
	}

	/**
	 * Deepgram function definitions. The xAI voice schema's top-level `type` is left out.
	 *
	 * @param array<int,mixed> $tools
	 * @return array<int,array<string,mixed>>
	 */
	public static function functions( array $tools ): array {
		$out = array();
		foreach ( $tools as $tool ) {
			if ( ! is_array( $tool ) ) {
				continue;
			}
			$name = trim( (string) ( $tool['name'] ?? '' ) );
			if ( '' === $name ) {
				continue;
			}
			$out[] = array(
				'name'        => $name,
				'description' => (string) ( $tool['description'] ?? '' ),
				'parameters'  => is_array( $tool['parameters'] ?? null ) ? $tool['parameters'] : array( 'type' => 'object', 'properties' => array() ),
			);
		}
		return $out;
	}

	/** @return array<string,string> */
	private static function listenProvider( string $model ): array {
		$provider = array(
			'type'  => 'deepgram',
			'model' => $model,
		);
		if ( str_starts_with( $model, 'flux-' ) ) {
			$provider['version'] = 'v2';
		}
		return $provider;
	}

	/** @return array<string,string> */
	private static function speakProvider( string $model ): array {
		$provider = array(
			'type'  => 'deepgram',
			'model' => $model,
		);
		if ( str_starts_with( $model, 'flux-' ) ) {
			$provider['version'] = 'v2';
		}
		return $provider;
	}
}
