<?php
/**
 * Wires the core to WordPress.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\AgentDirectory;
use DoormanAi\Core\AuthServer;
use DoormanAi\Core\CapabilityRegistry;
use DoormanAi\Core\ChatBrain;
use DoormanAi\Core\Conversations;
use DoormanAi\Core\Schema;
use DoormanAi\Core\SessionVerifier;
use DoormanAi\Core\Voice;
use DoormanAi\WordPress\Capabilities\LeadCapture;
use DoormanAi\WordPress\Capabilities\OrdersLookup;
use DoormanAi\WordPress\Capabilities\WooShop;

require_once __DIR__ . '/Adapters.php';
require_once __DIR__ . '/Migration.php';
require_once __DIR__ . '/Tables.php';

final class Plugin {

	public const OPTION     = 'doorman_ai_settings';
	public const NAMESPACE  = 'doorman-ai/v1';

	/**
	 * Screen positions the chat button can use. Anything else is bottom-right.
	 *
	 * @var array<int,string>
	 */
	public const WIDGET_POSITIONS = array(
		'bottom-right',
		'bottom-left',
		'bottom-center',
		'middle-right',
		'middle-left',
	);

	public const DB_VERSION_OPTION = 'doorman_ai_db_version';
	// 2: repairs tables that a concurrent move from Open Concierge dropped or left in an old layout (0.2.1).
	// 4: sign-in tables for Personal Agents (0.3.0).
	// 5: leads table for the lead capture capability.
	private const DB_VERSION = '5';
	private const REPAIR_WAIT = 'doorman_ai_repair_wait';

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
		// WordPress checks for plugin updates from wp-admin, from WP-Cron, and from WP-CLI.
		// Auto-updates run in cron, where is_admin() is false, so this cannot sit in the
		// admin block below. It also stays registered while Open Concierge is still active.
		if ( GithubUpdater::runsHere() ) {
			( new GithubUpdater( plugin_basename( DOORMAN_AI_FILE ), DOORMAN_AI_VERSION ) )->register();
		}
		if ( Migration::legacyActive() ) {
			// Open Concierge still answers on this site. Stand aside until it is deactivated.
			add_action( 'admin_notices', array( Migration::class, 'notice' ) );
			return;
		}
		Migration::maybeRun();
		add_action( 'init', array( $this, 'maybeInstall' ), 1 );
		add_action( 'doorman_ai_tidy', array( $this, 'tidy' ) );
		add_action( ProviderHealth::PROBE_HOOK, array( $this->health(), 'probe' ) );
		add_action( 'shutdown', array( $this, 'runJobs' ), 0 );

		// After other plugins_loaded callbacks, so an add-on can hook
		// doorman_ai_register_capabilities from its main file or from an earlier callback.
		// did_action() is already true while plugins_loaded is running, so that isn't the test.
		if ( doing_action( 'plugins_loaded' ) ) {
			add_action( 'plugins_loaded', array( $this, 'buildCapabilities' ), 20 );
		} else {
			$this->buildCapabilities();
		}

		( new Discovery( $this ) )->register();
		( new Rest( $this ) )->register();
		( new SignIn( $this ) )->register();
		( new Widget( $this ) )->register();
		if ( is_admin() ) {
			( new Admin( $this ) )->register();
			$this->health()->register();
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
			'voice_provider' => Voice::PROVIDER_XAI,
			'deepgram_api_key' => '',
			'deepgram_listen_model' => Voice::DEFAULT_LISTEN,
			'deepgram_think_provider' => Voice::DEFAULT_THINK_PROVIDER,
			'deepgram_think_model' => Voice::DEFAULT_THINK_MODEL,
			'deepgram_speak_model' => Voice::DEFAULT_SPEAK,
			'deepgram_region' => '',
			'deepgram_think_endpoint' => '',
			'agents_enabled' => 1,
			'signin_enabled' => 1,
			'chat_enabled'   => 1,
			'voice_enabled'  => 1,
			'ask_link_text'  => 1,
			'requests_enabled' => 0,
			'requests_email' => '',
			'requests_ask'   => '',
			'assistant_name' => '',
			'greeting'       => '',
			'instructions'   => '',
			'description'    => '',
			'no_person'      => '',
			'color'          => '#1f2937',
			'widget_position' => 'bottom-right',
			'daily_replies'  => 500,
			'daily_voice'    => 40,
			'voice_minutes'  => 5,
			'max_reply_tokens' => 1500,
			'blocked_agents' => '',
			'alerts_enabled' => 1,
			'alerts_email'   => '',
			'alerts_all_admins' => 0,
		);
	}

	/** An empty or unknown value is the bottom-right corner. */
	public static function widgetPosition( string $value ): string {
		$value = strtolower( trim( $value ) );
		return in_array( $value, self::WIDGET_POSITIONS, true ) ? $value : 'bottom-right';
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
		if ( 'deepgram_api_key' === $key && null !== Voice::constantName() ) {
			return Voice::apiKey( (string) constant( Voice::constantName() ), '' );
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

	/** `xai` (the default, including installs saved before this setting existed) or `deepgram`. */
	public function voiceProvider(): string {
		return Voice::provider( (string) $this->setting( 'voice_provider' ) );
	}

	/**
	 * Voice is on, and the selected provider can take a call.
	 * xAI needs the chat key and https://api.x.ai. Deepgram needs its own key. Chat is unchanged.
	 */
	public function voiceReady(): bool {
		$ready = Voice::ready(
			$this->voiceProvider(),
			(bool) $this->setting( 'voice_enabled' ),
			(string) $this->setting( 'api_key' ),
			(string) wp_parse_url( (string) $this->setting( 'base_url' ), PHP_URL_HOST ),
			(string) $this->setting( 'deepgram_api_key' )
		);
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
				'max_reply_tokens' => (int) $this->setting( 'max_reply_tokens' ),
				'requests'       => (bool) $this->setting( 'requests_enabled' ),
				'requests_ask'   => (string) $this->setting( 'requests_ask' ),
				'capability_prompt' => fn( array $context ): array => $this->capabilities()->prompts( $context ),
				'capability_tools'  => fn( array $context ): array => $this->capabilities()->tools( $context ),
			),
			array( Usage::class, 'record' )
		);
	}

	/** Notices when the AI provider stops answering, and tells the site's admins. */
	public function health(): ProviderHealth {
		return $this->services['health'] ??= new ProviderHealth( $this );
	}

	public function brain(): BudgetedBrain {
		return $this->services['brain'] ??= new BudgetedBrain(
			apply_filters( 'doorman_ai_brain', new WatchedBrain( $this->chatBrain(), $this->health(), '' !== (string) $this->setting( 'api_key' ) ), $this ),
			$this->limits(),
			(int) $this->setting( 'daily_replies' )
		);
	}

	public function agents(): AgentDirectory {
		return $this->services['agents'] ??= new AgentDirectory( $this->http(), $this->cache() );
	}

	/** @return array<int,string> Blocked Personal Agent hosts, one per line in the settings. */
	public function blockedAgents(): array {
		return array_values( array_filter( array_map( 'trim', explode( "\n", strtolower( (string) $this->setting( 'blocked_agents' ) ) ) ) ) );
	}

	/**
	 * Bundled capabilities, plus any an add-on registered on `doorman_ai_register_capabilities`.
	 * Built once, on plugins_loaded priority 20, or the first time something asks.
	 */
	public function capabilities(): CapabilityRegistry {
		if ( ! isset( $this->services['capabilities'] ) ) {
			$this->buildCapabilities();
		}
		return $this->services['capabilities'];
	}

	public function buildCapabilities(): void {
		if ( isset( $this->services['capabilities'] ) ) {
			return;
		}
		$registry = new CapabilityRegistry();
		// Stored before the hook and boot(), so a callback that asks for the registry gets this
		// one instead of starting a second build.
		$this->services['capabilities'] = $registry;
		$registry->register( new OrdersLookup( $this ) );
		$registry->register( new LeadCapture( $this ) );
		$registry->register( new WooShop( $this ) );
		do_action( 'doorman_ai_register_capabilities', $registry );
		$registry->boot();
	}

	public function accounts(): WpAccounts {
		return $this->services['accounts'] ??= new WpAccounts();
	}

	/** The OAuth authorization server that lets Personal Agents sign in to visitors' accounts here. */
	public function authServer(): AuthServer {
		return $this->services['auth'] ??= new AuthServer(
			$this->db(),
			$this->agents(),
			$this->accounts(),
			'https://' . $this->domain(),
			array(
				'enabled' => (bool) $this->setting( 'signin_enabled' ),
				'block'   => $this->blockedAgents(),
			)
		);
	}

	public function verifier(): SessionVerifier {
		return $this->services['verifier'] ??= new SessionVerifier(
			$this->db(),
			$this->cache(),
			$this->agents(),
			'https://' . $this->domain(),
			array(
				'block' => $this->blockedAgents(),
				'rate'  => (int) apply_filters( 'doorman_ai_agent_rate', 300 ),
			),
			$this->authServer()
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
				'unavailable'    => array( $this, 'unavailable' ), // Asked when needed, so a failure that just opened an outage is told so.
				'sign_in'        => __( 'To answer that I need to see your account on this site. Please connect it, then ask again.', 'doorman-ai' ),
			),
			$this->accounts()
		);
	}

	/** What visitors and agents are told when no reply could be written. */
	public function unavailable(): string {
		return $this->health()->broken()
			? __( 'Sorry, this site\'s assistant is unavailable right now. The site owner has been notified. Please try again later, or use the contact details on the website.', 'doorman-ai' )
			: __( 'Sorry, I can\'t answer right now. Please try again later.', 'doorman-ai' );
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
		self::instance()->health()->resume(); // Deactivating cleared the hourly check; an outage still needs it.
		set_transient( 'doorman_ai_activated', 1, 60 );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'doorman_ai_tidy' );
		wp_clear_scheduled_hook( ProviderHealth::PROBE_HOOK );
	}

	public function maybeInstall(): void {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) && ! get_transient( self::REPAIR_WAIT ) ) {
			$this->install();
		}
	}

	private bool $repairRan = false;

	/** Whether the last repair in this request got the tables lock and ran. */
	public function lastRepairRan(): bool {
		return $this->repairRan;
	}

	/** Repairs the tables now, such as when the site owner opens the settings page. */
	public function repairTables(): void {
		$this->install();
	}

	/** Creates or repairs the tables. The version is recorded only once every table is in place. */
	private function install(): void {
		$healthy = false;
		$ran     = Tables::locked(
			static function () use ( &$healthy ): void {
				Migration::moveTables(); // Adopts an Open Concierge table left next to a missing one.
				$healthy = Tables::repair();
			}
		);
		$this->repairRan = $ran;
		if ( ! $ran ) {
			return; // Another page load is changing the tables; a later load checks again.
		}
		if ( $healthy ) {
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
			delete_transient( self::REPAIR_WAIT );
			return;
		}
		// Retry later, not on every page load, when the database refuses (for example missing privileges).
		set_transient( self::REPAIR_WAIT, 1, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Called when the database refused a write that should have worked. Logs the database's own
	 * error and repairs the tables now, so the next request works.
	 */
	public function databaseFailed(): void {
		global $wpdb;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( 'Doorman.ai: database write failed: ' . ( '' !== $wpdb->last_error ? $wpdb->last_error : 'no error message' ) );
		if ( ! get_transient( self::REPAIR_WAIT ) && Tables::problems() ) {
			$this->install();
		}
	}

	/** Closes conversations idle for a day and deletes closed ones after 90 days; clears expired sign-in codes and tokens. */
	public function tidy(): void {
		$this->conversations()->tidy( DAY_IN_SECONDS, 90 * DAY_IN_SECONDS );
		$this->authServer()->tidy();
	}
}
