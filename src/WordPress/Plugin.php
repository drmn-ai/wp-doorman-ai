<?php
/**
 * Wires the core to WordPress.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

use DoormanAi\Core\AgentDirectory;
use DoormanAi\Core\ChatBrain;
use DoormanAi\Core\Conversations;
use DoormanAi\Core\Schema;
use DoormanAi\Core\SessionVerifier;

require_once __DIR__ . '/Adapters.php';
require_once __DIR__ . '/Migration.php';

final class Plugin {

	public const OPTION     = 'doorman_ai_settings';
	public const NAMESPACE  = 'doorman-ai/v1';
	private const DB_VERSION = '1';

	private static ?Plugin $instance = null;

	/** @var array<int,callable> Jobs to run after the response is sent. */
	private array $jobs = array();

	/** @var array<string,object> */
	private array $services = array();

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	public function boot(): void {
		// Plugins load in turn, so whether Open Concierge is also active is known only once all have.
		if ( did_action( 'plugins_loaded' ) ) {
			$this->start();
			return;
		}
		add_action( 'plugins_loaded', array( $this, 'start' ) );
	}

	public function start(): void {
		if ( Migration::legacyActive() ) {
			// Open Concierge still answers on this site. Stand aside until it is deactivated.
			add_action( 'admin_notices', array( Migration::class, 'notice' ) );
			return;
		}
		Migration::maybeRun();
		add_action( 'init', array( $this, 'maybeInstall' ), 1 );
		add_action( 'doorman_ai_tidy', array( $this, 'tidy' ) );
		add_action( 'shutdown', array( $this, 'runJobs' ), 0 );

		( new Discovery( $this ) )->register();
		( new Rest( $this ) )->register();
		( new Widget( $this ) )->register();
		if ( is_admin() ) {
			( new Admin( $this ) )->register();
		}
	}

	// ---------------------------------------------------------------- settings

	/** @return array<string,mixed> */
	public static function defaults(): array {
		return array(
			'api_key'        => '',
			'base_url'       => 'https://api.x.ai/v1',
			'model'          => 'grok-4.7',
			'voice_model'    => 'grok-voice-latest',
			'voice_name'     => 'eve',
			'agents_enabled' => 1,
			'chat_enabled'   => 1,
			'voice_enabled'  => 1,
			'assistant_name' => '',
			'greeting'       => '',
			'instructions'   => '',
			'description'    => '',
			'no_person'      => '',
			'color'          => '#1f2937',
			'daily_replies'  => 500,
			'daily_voice'    => 40,
			'voice_minutes'  => 5,
			'blocked_agents' => '',
		);
	}

	/** @return mixed */
	public function setting( string $key ) {
		static $settings = null;
		if ( null === $settings || did_action( 'update_option_' . self::OPTION ) ) {
			$settings = array_merge( self::defaults(), (array) get_option( self::OPTION, array() ) );
		}
		if ( 'api_key' === $key && null !== self::apiKeyConstant() ) {
			return (string) constant( self::apiKeyConstant() );
		}
		return $settings[ $key ] ?? null;
	}

	/** The wp-config.php constant that holds the API key, if any. The old name still works after the rename. */
	public static function apiKeyConstant(): ?string {
		foreach ( array( 'DOORMAN_AI_API_KEY', 'OPEN_CONCIERGE_API_KEY' ) as $name ) {
			if ( defined( $name ) ) {
				return $name;
			}
		}
		return null;
	}

	public function siteName(): string {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/** `organization.domain`: the host that serves the site, with its port if it isn't 443. */
	public function domain(): string {
		return (string) AgentDirectory::httpsHost( set_url_scheme( home_url( '/' ), 'https' ) );
	}

	/** True when the site can serve Personal Agents: HTTPS, pretty permalinks, and a domain name. */
	public function agentsReady(): bool {
		return (bool) $this->setting( 'agents_enabled' )
			&& 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME )
			&& '' !== (string) get_option( 'permalink_structure' )
			&& str_contains( $this->domain(), '.' );
	}

	public function voiceReady(): bool {
		$ready = (bool) $this->setting( 'voice_enabled' ) && '' !== (string) $this->setting( 'api_key' )
			&& 'api.x.ai' === wp_parse_url( (string) $this->setting( 'base_url' ), PHP_URL_HOST );
		return (bool) apply_filters( 'doorman_ai_voice_ready', $ready );
	}

	// ---------------------------------------------------------------- services

	public function db(): WpDb {
		return $this->services['db'] ??= new WpDb();
	}

	public function cache(): WpCache {
		return $this->services['cache'] ??= new WpCache();
	}

	public function http(): WpHttp {
		return $this->services['http'] ??= new WpHttp();
	}

	public function limits(): Limits {
		return $this->services['limits'] ??= new Limits( $this->cache() );
	}

	public function knowledge(): WpKnowledge {
		return $this->services['knowledge'] ??= new WpKnowledge();
	}

	public function chatBrain(): ChatBrain {
		return $this->services['chat_brain'] ??= new ChatBrain(
			$this->http(),
			$this->knowledge(),
			array(
				'base_url'       => (string) $this->setting( 'base_url' ),
				'api_key'        => (string) $this->setting( 'api_key' ),
				'model'          => (string) $this->setting( 'model' ),
				'site_name'      => $this->siteName(),
				'instructions'   => (string) $this->setting( 'instructions' ),
				'assistant_name' => (string) $this->setting( 'assistant_name' ),
			)
		);
	}

	public function brain(): BudgetedBrain {
		return $this->services['brain'] ??= new BudgetedBrain(
			apply_filters( 'doorman_ai_brain', $this->chatBrain(), $this ),
			$this->limits(),
			(int) $this->setting( 'daily_replies' )
		);
	}

	public function verifier(): SessionVerifier {
		return $this->services['verifier'] ??= new SessionVerifier(
			$this->db(),
			$this->cache(),
			new AgentDirectory( $this->http(), $this->cache() ),
			'https://' . $this->domain(),
			array(
				'block' => array_filter( array_map( 'trim', explode( "\n", strtolower( (string) $this->setting( 'blocked_agents' ) ) ) ) ),
				'rate'  => (int) apply_filters( 'doorman_ai_agent_rate', 300 ),
			)
		);
	}

	public function conversations(): Conversations {
		$no_person = trim( (string) $this->setting( 'no_person' ) );
		return $this->services['conversations'] ??= new Conversations(
			$this->db(),
			$this->brain(),
			array( $this, 'defer' ),
			array(
				'max_wait'       => (int) apply_filters( 'doorman_ai_max_wait', 25 ),
				'assistant_name' => (string) $this->setting( 'assistant_name' ),
				'no_person'      => '' !== $no_person ? $no_person : __( 'No one is available to join this conversation right now. I can keep helping here, or you can reach the team through the contact details on the website.', 'doorman-ai' ),
				'unavailable'    => __( 'Sorry, I can\'t answer right now. Please try again later.', 'doorman-ai' ),
			)
		);
	}

	/** Runs a job once the response has been sent, when the server can do that, and right away when it can't. */
	public function defer( callable $job ): void {
		if ( function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) ) {
			$this->jobs[] = $job;
			return;
		}
		$job();
	}

	public function runJobs(): void {
		if ( ! $this->jobs ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		while ( $this->jobs ) {
			try {
				( array_shift( $this->jobs ) )();
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}

	// ---------------------------------------------------------------- lifecycle

	public static function activate(): void {
		Migration::maybeRun();
		self::instance()->install();
		if ( ! wp_next_scheduled( 'doorman_ai_tidy' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'doorman_ai_tidy' );
		}
		set_transient( 'doorman_ai_activated', 1, 60 );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'doorman_ai_tidy' );
	}

	public function maybeInstall(): void {
		if ( self::DB_VERSION !== get_option( 'doorman_ai_db_version' ) ) {
			$this->install();
		}
	}

	private function install(): void {
		global $wpdb;
		foreach ( Schema::statements( $this->db()->prefix(), $wpdb->get_charset_collate() ) as $statement ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $statement );
		}
		update_option( 'doorman_ai_db_version', self::DB_VERSION, false );
	}

	/** Closes conversations idle for a day and deletes closed ones after 90 days. */
	public function tidy(): void {
		$this->conversations()->tidy( DAY_IN_SECONDS, 90 * DAY_IN_SECONDS );
	}
}
