<?php
/**
 * Watches the AI provider. When chat or voice stops working because of it, such as an empty balance
 * or a refused key, it tells the site's admins by email and with a notice in wp-admin, keeps a log,
 * and tells them again once the assistant answers again.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\ProviderError;
use DoormanAi\Core\Voice;

final class ProviderHealth {

	public const OPTION     = 'doorman_ai_provider_health';
	public const LOG_OPTION = 'doorman_ai_provider_alerts';
	public const PROBE_HOOK = 'doorman_ai_provider_probe';
	public const MAIL_CLAIM = 'doorman_ai_alert_mail_';
	public const DISMISSED  = 'doorman_ai_alert_dismissed';
	/**
	 * One option per outage, named after the time it began: that its down email went out (kept
	 * apart from the state, so noting it can't undo a recovery), and who sends its "answering
	 * again" email. Each outage has its own, so a late note about an old outage can't touch a new one.
	 */
	public const NOTED   = 'doorman_ai_alert_mail_noted_';
	public const UP_CLAIM = 'doorman_ai_alert_mail_up_';
	/** A voice-only outage closed because voice was turned off, waiting for voice to work again. */
	private const RECOVERY = 'doorman_ai_voice_recovery';

	/** Passing failures (rate limits, 5xx, timeouts) count as broken after this many in a row. */
	public const STREAK = 3;
	/** At most one email per kind of problem in this many seconds. */
	public const MAIL_EVERY = 6 * HOUR_IN_SECONDS;
	/** While broken, ask the provider again this often, so a fix is noticed without visitors. */
	public const PROBE_EVERY = HOUR_IN_SECONDS;
	private const KEEP = 30;
	/** How long after the next outage began an outage's email notes are kept: longer than any request runs. */
	private const SETTLED = HOUR_IN_SECONDS;

	/** Transient prefix for one "Check again" result, keyed by a token in the redirect. */
	private const CHECKED = 'doorman_ai_checked_';
	/**
	 * How long, in seconds, a change keeps being read and tried again when other requests keep
	 * writing first. Every request that writes takes the same named lock, so in practice the first
	 * try wins; this only bounds a database whose locks don't work.
	 */
	private const PATIENCE = 10;
	/** Problems that belong to chat or to voice alone. */
	private const SCOPED = array( 'model', 'request' );

	public function __construct( private Plugin $plugin ) {}

	// ---------------------------------------------------------------- state

	/**
	 * @return array{broken:bool,kind:string,status:?int,channel:string,detail:string,host:string,since:int,last:int,streak:int,caps:list<string>,scoped:array<string,int>}
	 */
	public function state(): array {
		$state = get_option( self::OPTION, array() );
		return self::normalize( is_array( $state ) ? $state : array() );
	}

	/**
	 * @param array<string,mixed> $state
	 * @return array{broken:bool,kind:string,status:?int,channel:string,detail:string,host:string,since:int,last:int,streak:int,caps:list<string>,scoped:array<string,int>}
	 */
	private static function normalize( array $state ): array {
		return array(
			'broken'   => ! empty( $state['broken'] ),
			'kind'     => (string) ( $state['kind'] ?? '' ),
			'status'   => isset( $state['status'] ) ? (int) $state['status'] : null,
			'channel'  => (string) ( $state['channel'] ?? '' ),
			'detail'   => (string) ( $state['detail'] ?? '' ),
			'host'     => (string) ( $state['host'] ?? '' ),
			'since'    => (int) ( $state['since'] ?? 0 ),
			'last'     => (int) ( $state['last'] ?? 0 ),
			'streak'   => (int) ( $state['streak'] ?? 0 ),
			'caps'     => self::caps( $state ),
			// Failures in a row of a problem that belongs to chat or to voice alone, per capability,
			// so an answer from the other one doesn't start the count again.
			'scoped'   => array_filter( array_map( 'intval', array_intersect_key( (array) ( $state['scoped'] ?? array() ), array( 'text' => 1, 'voice' => 1 ) ) ) ),
		);
	}

	/** True while the assistant can't answer visitors because of the AI provider. */
	public function broken(): bool {
		return $this->state()['broken'];
	}

	/**
	 * Records a failed call to the provider.
	 *
	 * @param string $channel `web`, `agent`, `voice`, `test`, or `probe`.
	 */
	public function failed( ProviderError $error, string $channel ): void {
		$now    = time();
		$kind   = $error->kind();
		$opened   = false;
		$during   = null;    // The outage this failure first saw, if any.
		$scope    = array(); // The capabilities that outage was confined to (none: the whole provider).
		$previous = 0;       // The outage before the one this failure opens.
		$cap      = self::capability( $channel );
		// A Deepgram grant uses its own key, so its failure stays on voice. xAI voice shares the chat key.
		$scoped   = in_array( $kind, self::SCOPED, true ) || 'api.deepgram.com' === $error->host();
		$state    = $this->change(
			function ( array $state ) use ( $error, $channel, $now, $kind, $cap, $scoped, &$opened, &$during, &$scope, &$previous ): ?array {
				$opened = false;
				if ( null === $during ) {
					$during = $state['broken'] ? $state['since'] : 0;
					$scope  = $state['broken'] ? self::caps( $state ) : array();
				} elseif ( $during && ! $state['broken'] && $state['since'] === $during
					&& ( ! $scoped || ! $scope || in_array( $cap, $scope, true ) ) ) {
					// It began during an outage that a success has ended since, and that success
					// covers it: it belongs to that outage, so it doesn't open a new one or send
					// another email. A capability that outage didn't include (voice failing while
					// only chat was down) still counts on its own.
					return null;
				}
				$state['streak'] = $state['streak'] + 1;
				$state['last']   = $now;
				// Keep what visitors ran into; a test question only fills in when it's a new kind of problem.
				if ( ! $state['broken'] || $kind !== $state['kind'] || ! in_array( $channel, array( 'test', 'probe' ), true ) ) {
					$state['channel'] = $channel;
				}
				// A missing model or a refused request is one capability's problem (chat or voice); keep
				// every capability that has one open, so one working again doesn't hide the other.
				// Other kinds of problem come and go on top of these without clearing them.
				$state['caps'] = $state['broken'] || $state['streak'] > 1 ? $state['caps'] : array();
				if ( $scoped ) {
					$state['caps']           = array_values( array_unique( array_merge( $state['caps'], array( $cap ) ) ) );
					$state['scoped'][ $cap ] = ( $state['scoped'][ $cap ] ?? 0 ) + 1;
				}
				$state['kind']   = $kind;
				$state['status'] = $error->httpStatus();
				$state['detail'] = $error->detail();
				$state['host']   = $error->host();
				$repeated = $state['streak'] >= self::STREAK || ( $scoped && $state['scoped'][ $cap ] >= self::STREAK );
				if ( ! $state['broken'] && ( in_array( $kind, ProviderError::LASTING, true ) || $repeated ) ) {
					$previous        = $state['since'];
					$state['broken'] = true;
					$state['since']  = max( $now, $state['since'] + 1 ); // Each outage its own, even one in the same second.
					$opened          = true;
				}
				return $state;
			},
			$written
		);
		$opened = $opened && $written;
		if ( $opened ) {
			$this->forgetOutages( array( (int) $previous, (int) $state['since'] ), $now );
		}
		$send = $state['broken'] && $this->plugin->setting( 'alerts_enabled' ) && $this->claimMail( $kind, $now, (int) $state['since'] );

		if ( $state['broken'] ) {
			$this->scheduleProbe(); // Also re-arms it if the plugin was deactivated during the outage.
		}
		if ( $opened || $send ) {
			$entry = $this->entry( 'down', $state );
			if ( $send ) {
				$this->plugin->defer(
					function () use ( $entry, $state ): void {
						$entry['mailed'] = $this->mailDown( $state ) ? '1' : '0';
						$this->log( $entry );
						if ( '1' === $entry['mailed'] && ! $this->markNotified( (int) $state['since'] ) && $this->claimUp( (int) $state['since'] ) ) {
							// It answered again while this email was going out: say so too, on that recovery's entry.
							$up           = $this->entry( 'up', $state );
							$up['mailed'] = $this->mailUp( $state ) ? '1' : '0';
							$this->log( $up );
						}
					}
				);
			} else {
				$entry['mailed'] = '';
				$this->log( $entry );
			}
		}
	}

	/** Records a successful call. Cheap when nothing was wrong: one read of an autoloaded option. */
	public function succeeded( string $channel ): void {
		$cap   = self::capability( $channel );
		$state = $this->state();
		if ( ! $state['broken'] && 0 === $state['streak'] && empty( $state['scoped'][ $cap ] ) ) {
			$this->finishDeferredRecovery( $channel );
			return;
		}
		$was     = null;
		$cleared = false;
		$this->change(
			function ( array $state ) use ( $cap, &$was, &$cleared ): ?array {
				$was     = $state;
				$cleared = false;
				if ( ! $state['broken'] && 0 === $state['streak'] && empty( $state['scoped'][ $cap ] ) ) {
					return null;
				}
				// Deepgram voice and chat use different keys. A grant does not end a chat outage,
				// and a chat reply does not end an active Deepgram voice outage. Once voice is
				// turned off, dropVoice() retires that capability, and chat may record recovery.
				// xAI still shares one key.
				if ( self::isolatesProvider( $this->plugin->voiceProvider(), $cap, (string) ( $state['host'] ?? '' ), $state['caps'] ) ) {
					return null;
				}
				// A voice call working says nothing about a chat model that doesn't exist, or about
				// voice requests that keep being refused, and the other way round.
				unset( $state['scoped'][ $cap ] );
				if ( $state['broken'] && $state['caps'] ) {
					if ( ! in_array( $cap, $state['caps'], true ) ) {
						return $state === $was ? null : $state;
					}
					$state['caps'] = array_values( array_diff( $state['caps'], array( $cap ) ) );
					if ( $state['caps'] ) {
						$state['channel'] = 'text' === $state['caps'][0] ? 'web' : 'voice';
						return $state;
					}
				}
				$state['streak'] = 0;
				$state['broken'] = false;
				$state['caps']   = array();
				$cleared         = true;
				return $state;
			},
			$written
		);
		if ( ! $cleared || ! $written || ! is_array( $was ) ) {
			return;
		}
		if ( ! $was['broken'] ) {
			// A passing failure that never reached the threshold. Voice may still owe a recovery.
			$this->finishDeferredRecovery( $channel );
			return;
		}
		$this->dropDeferredRecovery();
		$this->completeOutage( $was, $channel );
	}

	/**
	 * Writes the recovery log and, when the down email already went out, the one recovery email.
	 * claimUp() lets only one sender win, including the down email if it finishes late.
	 *
	 * @param array<string,mixed> $was The outage as it stood when it ended.
	 */
	private function completeOutage( array $was, string $channel ): void {
		if ( empty( $was['broken'] ) ) {
			return;
		}
		// The hourly check stays scheduled: a newer outage may already count on it, and it does
		// nothing once the provider answers.
		delete_transient( 'doorman_ai_provider_check' );
		$entry            = $this->entry( 'up', $was );
		$entry['channel'] = $channel;
		$entry['mailed']  = '';
		// Read after saving the recovery: if the down email's note isn't there yet, that email's
		// sender sees the recovery once it writes the note, and sends this email itself.
		if ( $this->plugin->setting( 'alerts_enabled' ) && $this->notified( (int) $was['since'] ) && $this->claimUp( (int) $was['since'] ) ) {
			$this->plugin->defer(
				function () use ( $entry, $was ): void {
					$entry['mailed'] = $this->mailUp( $was ) ? '1' : '0';
					$this->log( $entry );
				}
			);
			return;
		}
		$this->log( $entry );
	}

	/**
	 * Asks the provider a test question and records the answer. Used by the settings page,
	 * the Check again link, and the hourly probe while broken.
	 *
	 * @return array{0:bool,1:string}
	 */
	public function check( string $channel = 'test' ): array {
		$this->retireUnusedVoice();
		$chat_key = (string) $this->plugin->setting( 'api_key' );
		$voice_only = '' === $chat_key && Voice::PROVIDER_DEEPGRAM === $this->plugin->voiceProvider() && $this->plugin->voiceReady();
		if ( '' === $chat_key && ! $voice_only ) {
			// With no key the brain answers a canned line without asking anyone, which proves nothing.
			return array( false, __( 'No API key is set. Add one under AI provider.', 'doorman-ai' ) );
		}
		if ( $voice_only ) {
			$token = $this->voiceToken();
			if ( null === $token ) {
				$state = $this->state();
				return array( false, sprintf(
					/* translators: %s: what went wrong with voice calls */
					__( 'Chat has no API key. Deepgram voice still fails. %s', 'doorman-ai' ),
					self::describe( $state['kind'], $state['status'], 'voice', 'api.deepgram.com' )
				) );
			}
			return array( true, __( 'Deepgram granted a voice token. Chat still needs an API key under AI provider.', 'doorman-ai' ) );
		}
		$state = $this->state();
		if ( $state['broken'] && in_array( 'voice', $state['caps'], true ) ) {
			if ( $this->plugin->voiceReady() ) {
				$this->voiceToken(); // Voice failed on its own, so ask voice too, whatever chat answers.
			} else {
				$this->dropVoice(); // Voice isn't offered any more, so its problem no longer keeps the assistant down.
			}
		}
		try {
			$answer = $this->plugin->chatBrain()->reply( array( array( 'role' => 'user', 'content' => 'Reply with the single word: ready' ) ), array( 'channel' => 'web' ) );
			if ( '' === trim( $answer ) ) {
				$result = array( false, __( 'The test question failed: the AI provider answered with no text. Check the model name.', 'doorman-ai' ) );
				set_transient( 'doorman_ai_provider_check', $result, 10 * MINUTE_IN_SECONDS );
				return $result;
			}
			$this->succeeded( $channel );
			$state  = $this->state();
			$result = array( true, __( 'Connected. The assistant answered a test question.', 'doorman-ai' ) );
			if ( $state['broken'] ) {
				/* translators: %s: what went wrong with voice calls */
				$result = array( false, sprintf( __( 'Chat answers, but voice calls still fail. %s', 'doorman-ai' ), self::describe( $state['kind'], $state['status'], $state['channel'], $state['host'] ) ) );
			}
		} catch ( ProviderError $e ) {
			$this->failed( $e, $channel );
			/* translators: 1: error message, 2: what to do */
			$result = array( false, sprintf( __( 'The test question failed: %1$s %2$s', 'doorman-ai' ), $e->getMessage(), self::todo( $e->kind(), (string) $this->plugin->setting( 'model' ), $e->host() ) ) );
		} catch ( \Throwable $e ) {
			/* translators: %s: error message */
			$result = array( false, sprintf( __( 'The test question failed: %s Check the key, the model name, and your provider balance.', 'doorman-ai' ), $e->getMessage() ) );
		}
		set_transient( 'doorman_ai_provider_check', $result, 10 * MINUTE_IN_SECONDS );
		return $result;
	}

	/** Restores the hourly check if the plugin comes back during an outage. */
	public function resume(): void {
		if ( $this->broken() ) {
			$this->scheduleProbe();
		}
	}

	/**
	 * A Deepgram voice outage can open with no chat key. Turning voice off then has nothing
	 * to ask, so the notice is cleared here. The recovery log and email wait until voice works
	 * again, on the same path as any other recovery. A site that still has a chat key keeps the
	 * outage until chat answers.
	 */
	private function retireUnusedVoice(): void {
		$state = $this->state();
		if ( ! self::voiceOutageRetiresWithoutChat(
			$this->plugin->voiceReady(),
			(string) $this->plugin->setting( 'api_key' ),
			$state['broken'],
			$state['caps']
		) ) {
			return;
		}
		$was = null;
		$this->change(
			function ( array $state ) use ( &$was ): ?array {
				if ( ! $state['broken'] || ! in_array( 'voice', $state['caps'], true ) || in_array( 'text', $state['caps'], true ) ) {
					return null;
				}
				$was = $state;
				$state['caps']   = array();
				$state['scoped'] = array();
				$state['streak'] = 0;
				$state['broken'] = false;
				return $state;
			},
			$written
		);
		if ( ! $written || ! is_array( $was ) || empty( $was['broken'] ) ) {
			return;
		}
		delete_transient( 'doorman_ai_provider_check' );
		update_option( self::RECOVERY, $was, false );
	}

	/** Sends the recovery that was held when voice was turned off, once something answers again. */
	private function finishDeferredRecovery( string $channel ): void {
		$pending = get_option( self::RECOVERY );
		if ( ! is_array( $pending ) || empty( $pending['since'] ) ) {
			return;
		}
		delete_option( self::RECOVERY );
		if ( $this->broken() ) {
			return;
		}
		$pending['broken'] = true;
		$this->completeOutage( $pending, $channel );
	}

	/** A newer outage has its own recovery, so the one held for a retired voice outage is dropped. */
	private function dropDeferredRecovery(): void {
		delete_option( self::RECOVERY );
	}

	/**
	 * True when voice is off, chat has no key, and the open outage is voice alone.
	 *
	 * @param list<string> $caps
	 */
	private static function voiceOutageRetiresWithoutChat( bool $voiceReady, string $chatKey, bool $broken, array $caps ): bool {
		return ! $voiceReady && '' === $chatKey && $broken && in_array( 'voice', $caps, true ) && ! in_array( 'text', $caps, true );
	}

	/**
	 * Takes voice's own problem off an outage once voice isn't offered, without counting it as a
	 * success: the outage then ends with chat's next answer, or at once when chat is fine.
	 */
	private function dropVoice(): void {
		$this->change(
			function ( array $state ): ?array {
				if ( ! in_array( 'voice', $state['caps'], true ) ) {
					return null;
				}
				$state['caps'] = array_values( array_diff( $state['caps'], array( 'voice' ) ) );
				unset( $state['scoped']['voice'] );
				return $state;
			}
		);
	}

	/** The hourly check while broken. */
	public function probe(): void {
		$this->retireUnusedVoice();
		$chat_key   = (string) $this->plugin->setting( 'api_key' );
		$voice_only = '' === $chat_key && Voice::PROVIDER_DEEPGRAM === $this->plugin->voiceProvider() && $this->plugin->voiceReady();
		if ( ! $this->broken() || ( '' === $chat_key && ! $voice_only ) ) {
			return;
		}
		$this->check( 'probe' );
		if ( $this->broken() ) {
			$this->scheduleProbe();
		}
	}

	/**
	 * Asks the provider for a short-lived voice token and records how that went.
	 * Used by the widget's voice button and by checks while voice is failing.
	 *
	 * @return string|null The token, or null when the provider didn't give one.
	 */
	public function voiceToken(): ?string {
		if ( Voice::PROVIDER_DEEPGRAM === $this->plugin->voiceProvider() ) {
			return $this->deepgramToken();
		}
		$identity = $this->actingVoiceIdentity();
		$base     = rtrim( (string) $this->plugin->setting( 'base_url' ), '/' );
		$response = $this->plugin->http()->postJson(
			$base . '/realtime/client_secrets',
			array( 'Authorization' => 'Bearer ' . $this->plugin->setting( 'api_key' ) ),
			array( 'expires_after' => array( 'seconds' => 120 ) ),
			15
		);
		$token = Voice::xaiToken( is_array( $response ) ? $response : null );
		if ( ! self::voiceResultApplies( $identity, $this->voiceResultIdentity() ) ) {
			return $token;
		}
		if ( null === $token ) {
			$this->failed( new ProviderError( is_array( $response ) ? ( $response['status'] ?? null ) : null, is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '', (string) wp_parse_url( $base, PHP_URL_HOST ) ), 'voice' );
			return null;
		}
		$this->succeeded( 'voice' );
		return $token;
	}

	/**
	 * Mints a Deepgram JWT. The API key stays in the Token header of this server-side request.
	 */
	private function deepgramToken(): ?string {
		$mark     = $this->voiceKeyMark();
		$identity = $this->actingVoiceIdentity();
		$key      = trim( (string) $this->plugin->setting( 'deepgram_api_key' ) );
		if ( '' === $key ) {
			$this->failed( new ProviderError( 401, 'No Deepgram API key', 'api.deepgram.com' ), 'voice' );
			$this->rememberVoiceCheck( false, __( 'Deepgram did not grant a voice token. No Deepgram API key is set.', 'doorman-ai' ), $mark );
			return null;
		}
		$request  = Voice::grantRequest( $key );
		$response = $this->plugin->http()->postJson( $request['url'], $request['headers'], $request['body'], 15 );
		$token    = Voice::grantToken( is_array( $response ) ? $response : null );
		if ( ! self::voiceResultApplies( $identity, $this->voiceResultIdentity() ) ) {
			return $token;
		}
		if ( null === $token ) {
			$this->failed( new ProviderError( is_array( $response ) ? ( $response['status'] ?? null ) : null, is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '', 'api.deepgram.com' ), 'voice' );
			$state = $this->state();
			$this->rememberVoiceCheck(
				false,
				sprintf(
					/* translators: %s: what went wrong */
					__( 'Deepgram did not grant a voice token. %s', 'doorman-ai' ),
					self::describe( $state['kind'], $state['status'], 'voice', 'api.deepgram.com' )
				),
				$mark
			);
			return null;
		}
		$this->succeeded( 'voice' );
		$this->rememberVoiceCheck( true, __( 'Deepgram granted a short-lived voice token. Visitors can talk to the assistant.', 'doorman-ai' ), $mark );
		return $token;
	}

	/**
	 * The voice configuration this request is using. Compared with a fresh database read after
	 * the token request, so a result cannot clear an outage opened by the provider that replaced it.
	 */
	private function actingVoiceIdentity(): string {
		$provider = $this->plugin->voiceProvider();
		$enabled  = (bool) $this->plugin->setting( 'voice_enabled' );
		if ( Voice::PROVIDER_DEEPGRAM === $provider ) {
			return self::voiceIdentity( $provider, $enabled, (string) $this->plugin->setting( 'deepgram_api_key' ) );
		}
		$host = (string) wp_parse_url( (string) $this->plugin->setting( 'base_url' ), PHP_URL_HOST );
		return self::voiceIdentity( $provider, $enabled, (string) $this->plugin->setting( 'api_key' ), $host );
	}

	/** The voice configuration saved now, read past this request's settings cache. */
	private function voiceResultIdentity(): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw      = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Plugin::OPTION ) );
		$stored   = is_string( $raw ) ? maybe_unserialize( $raw ) : array();
		$settings = array_merge( Plugin::defaults(), is_array( $stored ) ? $stored : array() );
		$provider = Voice::provider( (string) ( $settings['voice_provider'] ?? '' ) );
		$enabled  = ! empty( $settings['voice_enabled'] );
		if ( Voice::PROVIDER_DEEPGRAM === $provider ) {
			$secret = null !== Voice::constantName() ? (string) constant( Voice::constantName() ) : (string) ( $settings['deepgram_api_key'] ?? '' );
			return self::voiceIdentity( $provider, $enabled, $secret );
		}
		$secret = null !== Plugin::apiKeyConstant() ? (string) constant( Plugin::apiKeyConstant() ) : (string) ( $settings['api_key'] ?? '' );
		$host   = (string) wp_parse_url( (string) ( $settings['base_url'] ?? '' ), PHP_URL_HOST );
		return self::voiceIdentity( $provider, $enabled, $secret, $host );
	}

	/** Identifies a voice configuration. The secret is hashed and is not recoverable from the result. */
	public static function voiceIdentity( string $provider, bool $enabled, string $secret, string $host = '' ): string {
		$provider = Voice::provider( $provider );
		$id       = $provider . '|' . ( $enabled ? '1' : '0' ) . '|' . hash( 'sha256', $secret );
		if ( Voice::PROVIDER_DEEPGRAM !== $provider ) {
			$id .= '|' . strtolower( $host );
		}
		return $id;
	}

	/** A token result counts only for the configuration that requested it. */
	private static function voiceResultApplies( string $before, string $after ): bool {
		return '' !== $before && hash_equals( $before, $after );
	}

	/** A hash of the Deepgram key, so a cached grant verdict is not reused for a different key. */
	public function voiceKeyMark(): string {
		return hash( 'sha256', (string) $this->plugin->setting( 'deepgram_api_key' ) );
	}

	/**
	 * Writes the settings checklist only when the key is still the one that was tested.
	 */
	private function rememberVoiceCheck( bool $ok, string $message, string $mark ): void {
		if ( $mark !== $this->voiceKeyMark() ) {
			return;
		}
		set_transient(
			'doorman_ai_voice_check',
			array(
				'key'     => $mark,
				'ok'      => $ok,
				'message' => $message,
			),
			10 * MINUTE_IN_SECONDS
		);
	}

	private function scheduleProbe(): void {
		if ( ! wp_next_scheduled( self::PROBE_HOOK ) ) {
			wp_schedule_single_event( time() + self::PROBE_EVERY, self::PROBE_HOOK );
		}
	}

	/**
	 * Changes the stored state in one step that no other request can split: reads it fresh, lets
	 * $change edit it, and writes it only if it is still what was read; otherwise reads it again
	 * and starts over. So a chat failure and a voice failure at the same moment both count. A
	 * database lock lines up the requests that change it, so retries are rare; the write never
	 * goes over a change it didn't read, and if it can't get a turn it is dropped rather than
	 * forced (the next failure or success records the same thing again).
	 *
	 * @param callable(array):?array $change Returns the new state, or null to leave it as it is.
	 * @param bool|null $written Set to whether the new state was written.
	 * @return array{broken:bool,kind:string,status:?int,channel:string,detail:string,host:string,since:int,last:int,streak:int,caps:list<string>,scoped:array<string,int>} The state as it now stands.
	 */
	private function change( callable $change, ?bool &$written = null ): array {
		$now = self::swap(
			self::OPTION,
			'yes',
			function ( $stored ) use ( $change ): ?array {
				return $change( self::normalize( is_array( $stored ) ? $stored : array() ) );
			},
			$written
		);
		return self::normalize( is_array( $now ) ? $now : array() );
	}

	/**
	 * Changes one option in a step no other request can split. $edit gets the stored value (null
	 * when there is none) and returns the new one, or null to leave it. Returns the value as it
	 * now stands.
	 *
	 * @param callable(mixed):mixed $edit
	 * @return mixed
	 */
	private static function swap( string $name, string $autoload, callable $edit, ?bool &$written = null ) {
		global $wpdb;
		$written = false;
		$quiet   = $wpdb->suppress_errors(); // Not every database has named locks; the compare-and-swap still holds.
		$lock    = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $wpdb->prefix . $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $quiet );
		$until = microtime( true ) + self::PATIENCE;
		try {
			for ( $try = 1; ; ++$try ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$raw    = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
				$stored = is_string( $raw ) ? maybe_unserialize( $raw ) : null;
				$next   = $edit( $stored );
				if ( null === $next ) {
					return $stored;
				}
				$value = maybe_serialize( $next );
				if ( $value === $raw ) {
					$written = true;
					return $next;
				}
				if ( null === $raw ) {
					$won = self::insertOnce( $name, $value, $autoload );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$won = 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", $value, $name, $raw ) );
				}
				wp_cache_delete( $name, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				if ( $won ) {
					$written = true;
					return $next;
				}
				if ( microtime( true ) >= $until ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
					return is_string( $raw ) ? maybe_unserialize( $raw ) : null;
				}
				usleep( min( 50000, 2000 * $try ) );
			}
		} finally {
			if ( '1' === (string) $lock ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $wpdb->prefix . $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * Notes that the outage that began at $since was emailed. False when that outage is already
	 * over. The note is written before the state is read again from the database, so a recovery
	 * saved meanwhile is either seen here or sees the note.
	 */
	private function markNotified( int $since ): bool {
		global $wpdb;
		self::insertOnce( self::NOTED . $since, '1' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		$state = is_string( $raw ) ? maybe_unserialize( $raw ) : array();
		$state = is_array( $state ) ? $state : array();
		return ! empty( $state['broken'] ) && (int) ( $state['since'] ?? 0 ) === $since;
	}

	/** Whether the down email for the outage that began at $since went out, read fresh. */
	private function notified( int $since ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $since > 0 && null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::NOTED . $since ) );
	}

	/**
	 * Adds an option only if it isn't there yet. One INSERT IGNORE statement, so of two requests at
	 * the same moment only one sees a row added (add_option() would update the other's row).
	 */
	private static function insertOnce( string $name, string $value, string $autoload = 'no' ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$won = 1 === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $name, $value, $autoload ) );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $won;
	}

	/** Takes the right to send the "answering again" email for the outage that began at $since; only one sender wins. */
	private function claimUp( int $since ): bool {
		return self::insertOnce( self::UP_CLAIM . $since, '1' );
	}

	/**
	 * Drops the email notes of outages that no request can still need. An outage ended before the
	 * next one began, so once the next one began more than an hour ago, longer than any request
	 * runs, nothing can still be reading its notes. $known lists outages the caller knows of (the
	 * one that just opened and the one before it), which may have no notes of their own.
	 *
	 * @param int[] $known
	 */
	private function forgetOutages( array $known, int $now ): void {
		global $wpdb;
		$rows = array();
		foreach ( array( self::NOTED, self::UP_CLAIM ) as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ) as $name ) {
				$rows[ $name ] = (int) substr( $name, strlen( $prefix ) );
			}
		}
		$settled = array_filter( array_merge( $known, array_values( $rows ) ), fn( $since ) => $since > 0 && $since <= $now - self::SETTLED );
		if ( ! $settled ) {
			return;
		}
		$before = max( $settled ); // Every outage older than this one ended more than an hour ago.
		$old    = array_keys( array_filter( $rows, fn( $since ) => $since < $before ) );
		foreach ( array_chunk( $old, 100 ) as $chunk ) {
			$in = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ( {$in} )", $chunk ) );
		}
	}

	/**
	 * Takes the right to email about this kind of problem, at most once every MAIL_EVERY. The claim
	 * holds when it was sent and the outage it was about. Credit, key and model problems last until
	 * someone fixes them, so a new outage of that kind is news and emails at once; another failure
	 * of the same outage, even one that was already under way when the provider answered again,
	 * doesn't. Rate limits, server errors and the like come and go, so they keep the six-hour limit
	 * across outages. Adding the option and the conditional UPDATE are each one statement, so two
	 * failing requests at the same moment can't both win.
	 */
	private function claimMail( string $kind, int $now, int $since ): bool {
		global $wpdb;
		$name  = self::MAIL_CLAIM . $kind;
		$value = $now . ':' . $since;
		if ( self::insertOnce( $name, $value ) ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$old = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		$parts  = explode( ':', $old ) + array( '0', '0' );
		$sent   = (int) $parts[0];
		$outage = (int) $parts[1];
		$news   = in_array( $kind, ProviderError::LASTING, true ) && $outage < $since;
		if ( ! $news && $now - $sent < self::MAIL_EVERY ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$won = 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $name, $old ) );
		wp_cache_delete( $name, 'options' );
		return $won;
	}

	/**
	 * Whether a success on one capability must leave the other provider's outage alone.
	 * An active Deepgram voice outage stays up when chat answers. After voice is turned
	 * off, that capability is gone, so chat may clear the leftover record.
	 *
	 * @param list<string> $caps
	 */
	private static function isolatesProvider( string $voiceProvider, string $cap, string $host, array $caps ): bool {
		if ( Voice::PROVIDER_DEEPGRAM !== $voiceProvider ) {
			return false;
		}
		if ( 'voice' === $cap && 'api.deepgram.com' !== $host && ! in_array( 'voice', $caps, true ) ) {
			return true;
		}
		return 'text' === $cap && 'api.deepgram.com' === $host && in_array( 'voice', $caps, true ) && ! in_array( 'text', $caps, true );
	}

	/** `voice` for voice calls, `text` for everything that goes through chat. */
	private static function capability( string $channel ): string {
		return 'voice' === $channel ? 'voice' : 'text';
	}

	/**
	 * The capabilities with an open problem of their own. Older saved state has none listed,
	 * so it falls back to the channel of the last failure.
	 *
	 * @param array<string,mixed> $state
	 * @return list<string>
	 */
	private static function caps( array $state ): array {
		if ( isset( $state['caps'] ) && is_array( $state['caps'] ) ) {
			return array_values( array_intersect( array( 'text', 'voice' ), $state['caps'] ) );
		}
		if ( ! empty( $state['broken'] ) && in_array( $state['kind'] ?? '', self::SCOPED, true ) ) {
			return array( self::capability( (string) ( $state['channel'] ?? '' ) ) );
		}
		return array();
	}

	// ---------------------------------------------------------------- log

	/**
	 * @param array<string,mixed> $state
	 * @return array<string,string>
	 */
	private function entry( string $type, array $state ): array {
		return array(
			'at'      => gmdate( 'c' ),
			'type'    => $type,
			'kind'    => (string) $state['kind'],
			'status'  => null === $state['status'] ? '' : (string) $state['status'],
			'channel' => (string) $state['channel'],
			'detail'  => (string) $state['detail'],
			'host'    => (string) $state['host'],
			'since'   => (string) $state['since'],
		);
	}

	/**
	 * Adds an alert to the list. Two requests logging at once both keep their entry. An outage
	 * has one "answering again" entry: logging it again only fills in whether its email went out.
	 *
	 * @param array<string,string> $entry
	 */
	private function log( array $entry ): void {
		self::swap(
			self::LOG_OPTION,
			'no',
			function ( $all ) use ( $entry ): ?array {
				$all = array_values( array_filter( (array) $all, 'is_array' ) );
				if ( 'up' === $entry['type'] ) {
					foreach ( $all as $i => $old ) {
						if ( 'up' === ( $old['type'] ?? '' ) && (string) ( $old['since'] ?? '' ) === $entry['since'] ) {
							if ( '' !== $entry['mailed'] && '' === (string) ( $old['mailed'] ?? '' ) ) {
								$all[ $i ]['mailed'] = $entry['mailed'];
								return $all;
							}
							return null;
						}
					}
				}
				array_unshift( $all, $entry );
				return array_slice( $all, 0, self::KEEP );
			}
		);
	}

	/** @return array<int,array<string,string>> Newest first. */
	public function recent(): array {
		return array_values( array_filter( (array) get_option( self::LOG_OPTION, array() ), 'is_array' ) );
	}

	// ---------------------------------------------------------------- words

	/** What went wrong, in a few words. */
	public static function headline( string $kind ): string {
		switch ( $kind ) {
			case 'credit':
				return __( 'Your AI provider account is out of credit.', 'doorman-ai' );
			case 'key':
				return __( 'The AI provider refused the API key.', 'doorman-ai' );
			case 'model':
				return __( 'The AI provider doesn\'t recognize the chat model.', 'doorman-ai' );
			case 'rate':
				return __( 'The AI provider keeps refusing requests as too many.', 'doorman-ai' );
			case 'server':
				return __( 'The AI provider keeps failing on its side.', 'doorman-ai' );
			case 'unreachable':
				return __( 'Your website can\'t reach the AI provider.', 'doorman-ai' );
			default:
				return __( 'The AI provider keeps refusing requests.', 'doorman-ai' );
		}
	}

	/** What the site owner can do about it. */
	public static function todo( string $kind, string $model = '', string $host = '' ): string {
		$xai = '' === $host || 'api.x.ai' === $host;
		switch ( $kind ) {
			case 'credit':
				return $xai
					? __( 'Add credit, or turn on auto top-up, under Billing at console.x.ai.', 'doorman-ai' )
					: __( 'Add credit, or raise the spending limit, on your provider\'s billing page.', 'doorman-ai' );
			case 'key':
				return __( 'Check the API key in Settings → Doorman.ai. It may have been deleted, disabled, or mistyped.', 'doorman-ai' );
			case 'model':
				/* translators: %s: model name */
				return sprintf( __( 'Check the chat model in Settings → Doorman.ai (now %s). The provider may have renamed or retired it.', 'doorman-ai' ), '' !== $model ? $model : '-' );
			case 'rate':
				return __( 'Your provider account\'s rate limit is being hit. Check its usage page, raise the limit, or lower Replies per day.', 'doorman-ai' );
			case 'server':
				return __( 'This usually passes on its own. Check your provider\'s status page if it lasts.', 'doorman-ai' );
			case 'unreachable':
				return __( 'Check the API address in Settings → Doorman.ai, and ask your host whether outgoing connections are blocked.', 'doorman-ai' );
			default:
				return __( 'Check the API address and the chat model in Settings → Doorman.ai.', 'doorman-ai' );
		}
	}

	private static function statusText( ?int $status ): string {
		if ( null === $status ) {
			return __( 'no response', 'doorman-ai' );
		}
		$reason = get_status_header_desc( $status );
		return trim( $status . ' ' . $reason );
	}

	private static function channelText( string $channel ): string {
		switch ( $channel ) {
			case 'voice':
				return __( 'a voice call', 'doorman-ai' );
			case 'agent':
				return __( 'a reply to a personal agent', 'doorman-ai' );
			case 'test':
			case 'probe':
				return __( 'a test question', 'doorman-ai' );
			default:
				return __( 'a chat reply', 'doorman-ai' );
		}
	}

	/** One line for the notice, the status table, and the log. */
	public static function describe( string $kind, ?int $status, string $channel, string $host = '' ): string {
		/* translators: 1: provider host, 2: HTTP status such as "402 Payment Required", 3: what was asked, such as "a chat reply" */
		return self::headline( $kind ) . ' ' . sprintf( __( '%1$s answered %2$s to %3$s.', 'doorman-ai' ), '' !== $host ? $host : __( 'The provider', 'doorman-ai' ), self::statusText( $status ), self::channelText( $channel ) );
	}

	// ---------------------------------------------------------------- email

	/** @return array<int,string> */
	public function recipients(): array {
		$to   = array();
		$main = sanitize_email( (string) $this->plugin->setting( 'alerts_email' ) );
		$to[] = '' !== $main ? $main : (string) get_option( 'admin_email' );
		if ( $this->plugin->setting( 'alerts_all_admins' ) ) {
			foreach ( get_users( array( 'role' => 'administrator', 'fields' => array( 'user_email' ) ) ) as $user ) {
				$to[] = (string) $user->user_email;
			}
		}
		return array_values( array_unique( array_filter( array_map( 'strtolower', $to ), 'is_email' ) ) );
	}

	/** @param array<string,mixed> $state */
	private function mailDown( array $state ): bool {
		$to = $this->recipients();
		if ( ! $to ) {
			return false;
		}
		$site    = $this->plugin->siteName();
		$kind    = (string) $state['kind'];
		$subject = sprintf(
			/* translators: 1: site name, 2: what went wrong */
			__( '[%1$s] Your website assistant is down: %2$s', 'doorman-ai' ),
			$site,
			lcfirst( rtrim( self::headline( $kind ), '.' ) )
		);
		$lines = array(
			/* translators: %s: site name */
			sprintf( __( 'Doorman.ai on %s can\'t get answers from its AI provider, so the chat and voice assistant isn\'t answering visitors or personal agents.', 'doorman-ai' ), $site ),
			'',
			__( 'What happened:', 'doorman-ai' ) . ' ' . self::describe( $kind, $state['status'], (string) $state['channel'], (string) $state['host'] )
				/* translators: %s: date and time */
				. ' ' . sprintf( __( 'First seen %s.', 'doorman-ai' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['since'] ) ),
		);
		if ( '' !== (string) $state['detail'] ) {
			$lines[] = __( 'The provider said:', 'doorman-ai' ) . ' ' . (string) $state['detail'];
		}
		$lines[] = __( 'What to do:', 'doorman-ai' ) . ' ' . self::todo( $kind, (string) $this->plugin->setting( 'model' ), (string) $state['host'] );
		$lines[] = __( 'What visitors see meanwhile: a short message that the assistant is unavailable and to try again later.', 'doorman-ai' );
		$lines[] = '';
		$lines[] = __( 'Settings:', 'doorman-ai' ) . ' ' . admin_url( 'options-general.php?page=doorman-ai' );
		$lines[] = '';
		$lines[] = __( 'You\'ll get one more email when the assistant answers again. If it stays down, this reminder comes at most every 6 hours.', 'doorman-ai' );
		return (bool) wp_mail( $to, $subject, implode( "\n", $lines ) );
	}

	/** @param array<string,mixed> $was */
	private function mailUp( array $was ): bool {
		$to = $this->recipients();
		if ( ! $to ) {
			return false;
		}
		$site    = $this->plugin->siteName();
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Your website assistant is answering again', 'doorman-ai' ), $site );
		$lines   = array(
			/* translators: 1: site name, 2: how long it was down */
			sprintf( __( 'Doorman.ai on %1$s is getting answers from its AI provider again, after %2$s.', 'doorman-ai' ), $site, human_time_diff( (int) $was['since'] ) ),
			'',
			__( 'The problem was:', 'doorman-ai' ) . ' ' . self::headline( (string) $was['kind'] ),
			__( 'Settings:', 'doorman-ai' ) . ' ' . admin_url( 'options-general.php?page=doorman-ai' ),
		);
		return (bool) wp_mail( $to, $subject, implode( "\n", $lines ) );
	}

	// ---------------------------------------------------------------- wp-admin

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'wp_ajax_doorman_ai_dismiss_alert', array( $this, 'dismiss' ) );
		add_action( 'admin_post_doorman_ai_recheck', array( $this, 'recheck' ) );
	}

	/** A notice on every admin screen while the assistant is down, for people who can fix it. */
	public function notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state = $this->state();
		if ( ! $state['broken'] ) {
			$checked = $this->checked();
			if ( null === $checked ) {
				return;
			}
			if ( $checked[0] ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Doorman.ai: the assistant answered the test question. It\'s working.', 'doorman-ai' ) . '</p></div>';
			} else {
				// It failed, but not often enough yet to call it an outage: say what the check found.
				$words = '' !== $checked[1] ? $checked[1] : __( 'The test question failed.', 'doorman-ai' );
				echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( 'Doorman.ai: ' . $words ) . '</p></div>';
			}
			return;
		}
		$screen   = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$settings = $screen && 'settings_page_doorman-ai' === $screen->id;
		if ( ! $settings && (int) get_user_meta( get_current_user_id(), self::DISMISSED, true ) === $state['since'] ) {
			return;
		}
		$recheck = wp_nonce_url( admin_url( 'admin-post.php?action=doorman_ai_recheck' ), 'doorman_ai_recheck' );
		$checked = $this->checked();
		$still   = null !== $checked && ! $checked[0];
		printf(
			'<div class="notice notice-error%1$s" id="doorman-ai-alert" data-nonce="%2$s" data-since="%11$s"><p><strong>%3$s</strong> %4$s</p><p>%5$s</p><p>%6$s</p><p><a class="button button-primary" href="%7$s">%8$s</a> <a class="button" href="%9$s">%10$s</a></p></div>',
			$settings ? '' : ' is-dismissible',
			esc_attr( wp_create_nonce( 'doorman_ai_dismiss_alert' ) ),
			esc_html__( 'Doorman.ai: your website assistant isn\'t answering visitors.', 'doorman-ai' ),
			/* translators: %s: time since */
			esc_html( sprintf( __( 'Since %s ago.', 'doorman-ai' ), human_time_diff( $state['since'] ) ) . ( $still ? ' ' . __( 'Checked again just now: still failing.', 'doorman-ai' ) : '' ) ),
			esc_html( self::describe( $state['kind'], $state['status'], $state['channel'], $state['host'] ) ),
			esc_html( self::todo( $state['kind'], (string) $this->plugin->setting( 'model' ), $state['host'] ) ),
			esc_url( $recheck ),
			esc_html__( 'Check again', 'doorman-ai' ),
			esc_url( admin_url( 'options-general.php?page=doorman-ai' ) ),
			esc_html__( 'Open Doorman.ai settings', 'doorman-ai' ),
			esc_attr( (string) $state['since'] )
		);
		if ( ! $settings ) {
			?>
			<script>
			( function () {
				var box = document.getElementById( 'doorman-ai-alert' );
				box && box.addEventListener( 'click', function ( e ) {
					if ( e.target.classList.contains( 'notice-dismiss' ) ) {
						var body = new URLSearchParams( { action: 'doorman_ai_dismiss_alert', _ajax_nonce: box.dataset.nonce, since: box.dataset.since } );
						fetch( <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: body } );
					}
				} );
			} )();
			</script>
			<?php
		}
	}

	/** Hides the notice for this person until the next time it breaks. */
	public function dismiss(): void {
		check_ajax_referer( 'doorman_ai_dismiss_alert' );
		// Only the outage the notice showed: a click in an old tab doesn't hide a newer one.
		$since = isset( $_POST['since'] ) ? absint( wp_unslash( $_POST['since'] ) ) : 0;
		$state = $this->state();
		if ( current_user_can( 'manage_options' ) && $state['broken'] && $since === $state['since'] ) {
			update_user_meta( get_current_user_id(), self::DISMISSED, $since );
		}
		wp_die( '', '', array( 'response' => 204 ) );
	}

	/** The Check again button: asks the provider now and goes back to where the admin was. */
	public function recheck(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'doorman-ai' ), 403 );
		}
		check_admin_referer( 'doorman_ai_recheck' );
		$result = $this->check( 'test' );
		// Keep this check's own answer for the page we send them back to, so another check
		// (the hourly probe, another admin) can't change what this one is said to have found.
		$token = bin2hex( random_bytes( 8 ) );
		set_transient(
			self::CHECKED . $token,
			array(
				'user' => get_current_user_id(),
				'ok'   => (bool) $result[0],
				'says' => (string) $result[1],
			),
			10 * MINUTE_IN_SECONDS
		);
		$back = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'doorman_ai_checked', $token, $back ? $back : admin_url( 'options-general.php?page=doorman-ai' ) ) );
		exit;
	}

	/**
	 * What the "Check again" this page came back from found, if it was this admin's.
	 *
	 * @return array{0: bool, 1: string}|null
	 */
	private function checked(): ?array {
		$token = isset( $_GET['doorman_ai_checked'] ) ? sanitize_key( wp_unslash( $_GET['doorman_ai_checked'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 1 !== preg_match( '/^[0-9a-f]{16}$/', $token ) ) {
			return null;
		}
		$found = get_transient( self::CHECKED . $token );
		if ( ! is_array( $found ) || (int) ( $found['user'] ?? 0 ) !== get_current_user_id() ) {
			return null;
		}
		return array( (bool) ( $found['ok'] ?? false ), (string) ( $found['says'] ?? '' ) );
	}
}
