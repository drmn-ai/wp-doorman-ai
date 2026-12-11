<?php
/**
 * Updates from GitHub Releases through WordPress's own updater.
 *
 * WordPress 5.8+ calls `update_plugins_{hostname}` for a plugin whose Update URI
 * header points at that host. This class answers only for Doorman.ai, and only
 * with the `doorman-ai.zip` asset. The source zipball is a different folder layout,
 * so it is never used as the package. Automatic updates run in WP-Cron, where
 * `is_admin()` is false, so the hooks are registered for cron and WP-CLI too.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

final class GithubUpdater {

	public const REPOSITORY  = 'drmn-ai/wp-doorman-ai';
	public const API         = 'https://api.github.com/repos/drmn-ai/wp-doorman-ai/releases/latest';
	public const ASSET       = 'doorman-ai.zip';
	public const SLUG        = 'doorman-ai';
	public const PLUGIN_FILE = 'doorman-ai/doorman-ai.php';
	public const TRANSIENT   = 'doorman_ai_github_release';
	public const GENERATION = 'doorman_ai_github_release_gen';

	/** How long a usable answer from GitHub is kept. WordPress checks about twice a day. */
	public const SUCCESS_TTL = 6 * 3600;

	/** How long a failed or rate-limited check is kept, so wp-admin does not wait on GitHub again. */
	public const FAILURE_TTL = 15 * 60;

	/** Mirrors the plugin header and readme.txt. */
	public const REQUIRES     = '6.4';
	public const TESTED       = '6.9';
	public const REQUIRES_PHP = '8.1';

	private const TIMEOUT = 5;

	/**
	 * Release-asset hosts. `codeload.github.com` is the source archive and is not listed.
	 *
	 * @var array<int,string>
	 */
	private const CDN_HOSTS = array(
		'release-assets.githubusercontent.com',
		'objects.githubusercontent.com',
		'github-releases.githubusercontent.com',
	);

	/**
	 * @param object|null $store Object with get(string), set(string, mixed, int), and delete(string). Null uses site transients.
	 * @param mixed       $http  Callable(string $url, array $args): ?array{status:int,body:string}. Null uses WordPress HTTP.
	 */
	public function __construct(
		private string $pluginFile = self::PLUGIN_FILE,
		private string $version = '',
		private ?object $store = null,
		private mixed $http = null,
		private string $site = '',
	) {}

	/** True in wp-admin, during WP-Cron, and under WP-CLI. Front-end requests do not check for updates. */
	public static function runsInContext( bool $admin, bool $cron, bool $cli ): bool {
		return $admin || $cron || $cli;
	}

	public static function runsHere(): bool {
		$admin = function_exists( 'is_admin' ) && is_admin();
		$cron  = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
		$cli   = defined( 'WP_CLI' ) && WP_CLI;
		return self::runsInContext( $admin, $cron, $cli );
	}

	public function register(): void {
		add_filter( 'update_plugins_github.com', array( $this, 'onUpdate' ), 10, 4 );
		add_filter( 'plugins_api', array( $this, 'onPluginsApi' ), 10, 3 );
		// Priority 9: WordPress refreshes plugin updates on this hook at priority 10.
		add_action( 'upgrader_process_complete', array( $this, 'onUpgraded' ), 9, 2 );
		add_action( 'load-update-core.php', array( $this, 'onUpdatesScreen' ), 1 );
	}

	/**
	 * Supplies the latest release for this plugin only. Any other plugin hosted
	 * on github.com is returned unchanged.
	 *
	 * @param mixed $update      False until a filter fills it in.
	 * @param mixed $plugin_data Headers from the installed plugin.
	 * @param mixed $plugin_file Plugin basename.
	 */
	public function onUpdate( mixed $update, mixed $plugin_data = array(), mixed $plugin_file = '', mixed $locales = null ): mixed {
		unset( $locales );
		try {
			if ( ! is_string( $plugin_file ) || $plugin_file !== $this->pluginFile ) {
				return $update;
			}
			$installed = $this->installedVersion( $plugin_data );
			$release   = $this->currentRelease();
			// WordPress files a greater version under response and anything else under no_update.
			// no_update is what shows Enable auto-updates while this copy is already current.
			if ( null === $release || '' === $installed ) {
				return $update;
			}
			return self::updatePayload( $release, $this->pluginFile );
		} catch ( \Throwable $e ) {
			return $update;
		}
	}

	/**
	 * The "View version details" modal. Other slugs and actions pass through.
	 *
	 * @param mixed $result What an earlier filter returned.
	 */
	public function onPluginsApi( mixed $result, mixed $action, mixed $args ): mixed {
		try {
			if ( 'plugin_information' !== $action || ! self::isOurSlug( $args ) ) {
				return $result;
			}
			return self::pluginInfo( $this->currentRelease(), $this->version );
		} catch ( \Throwable $e ) {
			return $result;
		}
	}

	/** Drops the cached release after Doorman.ai itself is upgraded. */
	public function onUpgraded( mixed $upgrader, mixed $extra ): void {
		unset( $upgrader );
		try {
			if ( is_array( $extra ) && self::upgradeIncludes( $extra, $this->pluginFile ) ) {
				$this->forget();
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Dashboard → Updates → Check again. WordPress's link is `force-check=1` with no nonce.
	 * Only an admin who can update plugins, on a normal GET, clears the cache.
	 */
	public function onUpdatesScreen(): void {
		try {
			$this->refreshFromUpdatesScreen();
		} catch ( \Throwable $e ) {
			return;
		}
	}

	private function refreshFromUpdatesScreen(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core's Check again link is an un-nonced GET.
		$flag = $_GET['force-check'] ?? null;
		if ( function_exists( 'wp_unslash' ) ) {
			$flag = wp_unslash( $flag );
		}
		$method = 'GET';
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ) {
			$raw = function_exists( 'wp_unslash' ) ? wp_unslash( $_SERVER['REQUEST_METHOD'] ) : $_SERVER['REQUEST_METHOD'];
			$method = function_exists( 'sanitize_text_field' ) ? strtoupper( sanitize_text_field( (string) $raw ) ) : strtoupper( (string) $raw );
		}
		$admin = function_exists( 'is_admin' ) && is_admin();
		$can   = function_exists( 'current_user_can' ) && current_user_can( 'update_plugins' );
		if ( ! $this->prepareForceCheck( $flag, $admin, $can, $method ) ) {
			return;
		}
		// Age the timestamp only. Deleting the transient would drop every plugin's offers, and
		// wp_update_plugins() keeps that empty list when WordPress.org does not answer.
		$this->allowPluginCheck();
	}

	private function allowPluginCheck(): void {
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return;
		}
		$current = get_site_transient( 'update_plugins' );
		if ( ! is_object( $current ) || ! isset( $current->last_checked ) ) {
			return;
		}
		// The updates screen skips a check from the last minute. Older than that already runs.
		if ( ( time() - (int) $current->last_checked ) >= 60 ) {
			return;
		}
		$current->last_checked = 0;
		set_site_transient( 'update_plugins', $current );
	}

	/** Clears our cache when the Check again request is one we trust. */
	public function prepareForceCheck( mixed $flag, bool $admin, bool $can_update, string $method = 'GET' ): bool {
		if ( ! self::wantsForceRefresh( $flag, $admin, $can_update, $method ) ) {
			return false;
		}
		$this->forget();
		return true;
	}

	public static function wantsForceRefresh( mixed $flag, bool $admin, bool $can_update, string $method = 'GET' ): bool {
		return $admin && $can_update && 'GET' === $method && '1' === $flag;
	}

	/**
	 * @param array<string,mixed> $extra `upgrader_process_complete` context.
	 */
	public static function upgradeIncludes( array $extra, string $plugin_file ): bool {
		if ( ( $extra['action'] ?? '' ) !== 'update' || ( $extra['type'] ?? '' ) !== 'plugin' ) {
			return false;
		}
		$plugins = array();
		if ( isset( $extra['plugins'] ) && is_array( $extra['plugins'] ) ) {
			foreach ( $extra['plugins'] as $file ) {
				if ( is_string( $file ) ) {
					$plugins[] = $file;
				}
			}
		}
		if ( isset( $extra['plugin'] ) && is_string( $extra['plugin'] ) ) {
			$plugins[] = $extra['plugin'];
		}
		return in_array( $plugin_file, $plugins, true );
	}

	public static function isOurSlug( mixed $args ): bool {
		$slug = '';
		if ( is_object( $args ) && isset( $args->slug ) ) {
			$slug = (string) $args->slug;
		} elseif ( is_array( $args ) && isset( $args['slug'] ) ) {
			$slug = (string) $args['slug'];
		}
		return self::SLUG === $slug;
	}

	public static function isNewer( string $release, string $installed ): bool {
		return '' !== $release && '' !== $installed && version_compare( $release, $installed, '>' );
	}

	/**
	 * Arguments for the GitHub request. The URL is fixed; nothing from the site is sent except the User-Agent.
	 *
	 * @return array<string,mixed>
	 */
	public static function requestArgs( string $version, string $site ): array {
		$agent = 'DoormanAi/' . ( '' !== $version ? $version : '0' ) . '; ' . ( '' !== $site ? $site : 'WordPress' );
		return array(
			'timeout'             => self::TIMEOUT,
			'redirection'         => 2,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => 524288,
			'user-agent'          => $agent,
			'headers'             => array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => $agent,
			),
		);
	}

	/**
	 * Turns one API body into a cache decision. Non-200, invalid JSON, and rate-limit
	 * messages are a short negative cache. A real release, including one we ignore, is kept longer.
	 *
	 * @param array{status?:int,body?:string}|null $result
	 * @return array{ttl:int,release:array<string,string>|null}
	 */
	public static function decide( ?array $result ): array {
		$failure = array(
			'ttl'     => self::FAILURE_TTL,
			'release' => null,
		);
		if ( null === $result || ! isset( $result['status'], $result['body'] ) || 200 !== (int) $result['status'] ) {
			return $failure;
		}
		$json = json_decode( (string) $result['body'], true );
		if ( ! is_array( $json ) ) {
			return $failure;
		}
		if ( isset( $json['message'] ) && ! isset( $json['tag_name'] ) ) {
			return $failure;
		}
		return array(
			'ttl'     => self::SUCCESS_TTL,
			'release' => self::parseRelease( $json ),
		);
	}

	/**
	 * A stable release that has the zip asset. Drafts, prereleases, and anything
	 * without that exact asset (including the source zipball) are null.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,string>|null
	 */
	public static function parseRelease( array $payload ): ?array {
		if ( ! empty( $payload['draft'] ) || ! empty( $payload['prerelease'] ) ) {
			return null;
		}
		$version = self::versionFromTag( $payload['tag_name'] ?? null );
		if ( null === $version ) {
			return null;
		}
		$package = self::assetPackage( $payload['assets'] ?? null );
		if ( null === $package ) {
			return null;
		}
		$notes = $payload['body'] ?? '';
		return array(
			'version'   => $version,
			'notes'     => self::clip( is_string( $notes ) ? $notes : '' ),
			'url'       => self::releasePage( $payload['html_url'] ?? null, $version ),
			'package'   => $package,
			'published' => self::publishedAt( $payload['published_at'] ?? null ),
		);
	}

	/** Strips one leading `v` and keeps a dotted numeric version. */
	public static function versionFromTag( mixed $tag ): ?string {
		if ( ! is_string( $tag ) ) {
			return null;
		}
		$tag = trim( $tag );
		if ( str_starts_with( $tag, 'v' ) || str_starts_with( $tag, 'V' ) ) {
			$tag = substr( $tag, 1 );
		}
		if ( ! preg_match( '/^\d+(?:\.\d+)+$/', $tag ) ) {
			return null;
		}
		return $tag;
	}

	/**
	 * The browser download URL for `doorman-ai.zip`, or null. Never the zipball.
	 *
	 * @param mixed $assets
	 */
	public static function assetPackage( mixed $assets ): ?string {
		if ( ! is_array( $assets ) ) {
			return null;
		}
		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) || ( $asset['name'] ?? '' ) !== self::ASSET ) {
				continue;
			}
			if ( isset( $asset['state'] ) && 'uploaded' !== $asset['state'] ) {
				continue;
			}
			$url = self::packageUrl( $asset['browser_download_url'] ?? null );
			if ( null !== $url ) {
				return $url;
			}
		}
		return null;
	}

	/** HTTPS download on github.com for this repository, or a known GitHub release host. */
	public static function packageUrl( mixed $url ): ?string {
		if ( ! is_string( $url ) || ! str_starts_with( $url, 'https://' ) ) {
			return null;
		}
		if ( strlen( $url ) > 2048 || preg_match( '/[\s\x00\\\\<>"\']/', $url ) ) {
			return null;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return null;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path = (string) ( $parts['path'] ?? '' );
		if ( '' === $host || str_contains( $host, '..' ) || str_contains( $path, '..' ) ) {
			return null;
		}
		if ( preg_match( '#/(zipball|tarball|archive)(/|$)#', $path ) ) {
			return null;
		}
		if ( 'github.com' === $host ) {
			$pattern = '#^/' . preg_quote( self::REPOSITORY, '#' ) . '/releases/download/[^/]+/' . preg_quote( self::ASSET, '#' ) . '$#';
			if ( isset( $parts['query'] ) || isset( $parts['fragment'] ) || 1 !== preg_match( $pattern, $path ) ) {
				return null;
			}
			return $url;
		}
		if ( in_array( $host, self::CDN_HOSTS, true ) ) {
			return $url;
		}
		return null;
	}

	/**
	 * @param array<string,string> $release
	 */
	public static function validRelease( array $release ): bool {
		return isset( $release['version'], $release['package'] )
			&& is_string( $release['version'] )
			&& null !== self::versionFromTag( $release['version'] )
			&& is_string( $release['package'] )
			&& null !== self::packageUrl( $release['package'] );
	}

	/**
	 * @param array<string,string> $release
	 * @return array<string,string>
	 */
	public static function updatePayload( array $release, string $plugin_file ): array {
		return array(
			'slug'         => self::SLUG,
			'plugin'       => $plugin_file,
			'version'      => $release['version'],
			'new_version'  => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires'     => self::REQUIRES,
			'tested'       => self::TESTED,
			'requires_php' => self::REQUIRES_PHP,
		);
	}

	/**
	 * Plugin information for the details modal. A missing release still describes
	 * the installed plugin, so WordPress does not ask WordPress.org about this slug.
	 *
	 * @param array<string,string>|null $release
	 */
	public static function pluginInfo( ?array $release, string $installed ): object {
		$info               = new \stdClass();
		$info->name         = 'Doorman.ai';
		$info->slug         = self::SLUG;
		$info->version      = ( is_array( $release ) && isset( $release['version'] ) ) ? $release['version'] : $installed;
		$info->author       = '<a href="https://github.com/' . self::REPOSITORY . '/">Arnaud Budkiewicz</a>';
		$info->homepage     = 'https://github.com/' . self::REPOSITORY . '/';
		$info->requires     = self::REQUIRES;
		$info->tested       = self::TESTED;
		$info->requires_php = self::REQUIRES_PHP;
		$info->sections     = array(
			'description' => '<p>A chat and voice assistant for your visitors, and a Personal Agent Protocol endpoint for their AI agents.</p>',
			'changelog'   => self::notesHtml( is_array( $release ) ? (string) ( $release['notes'] ?? '' ) : '' ),
		);
		if ( is_array( $release ) && isset( $release['package'] ) && is_string( $release['package'] ) ) {
			$info->download_link = $release['package'];
		}
		if ( is_array( $release ) && isset( $release['published'] ) && '' !== $release['published'] ) {
			$info->last_updated = $release['published'];
		}
		return $info;
	}

	/** Release notes as a short list of HTML tags. Text from GitHub is escaped. */
	public static function notesHtml( string $notes ): string {
		$notes = str_replace( array( "\0", "\r\n", "\r" ), array( '', "\n", "\n" ), $notes );
		$notes = self::clip( $notes );
		$html  = '';
		$list  = false;
		foreach ( explode( "\n", $notes ) as $line ) {
			$heading = array();
			$item    = array();
			if ( preg_match( '/^#{1,3}[ \t]+(.+)$/', $line, $heading ) ) {
				if ( $list ) {
					$html .= '</ul>';
					$list  = false;
				}
				$html .= '<h4>' . self::inlineHtml( $heading[1] ) . '</h4>';
				continue;
			}
			if ( preg_match( '/^[-*][ \t]+(.+)$/', $line, $item ) ) {
				if ( ! $list ) {
					$html .= '<ul>';
					$list  = true;
				}
				$html .= '<li>' . self::inlineHtml( $item[1] ) . '</li>';
				continue;
			}
			if ( $list ) {
				$html .= '</ul>';
				$list  = false;
			}
			if ( '' === trim( $line ) ) {
				continue;
			}
			$html .= '<p>' . self::inlineHtml( $line ) . '</p>';
		}
		if ( $list ) {
			$html .= '</ul>';
		}
		if ( '' === $html ) {
			return '<p>' . self::esc( 'Release notes for this version are published on GitHub.' ) . '</p>';
		}
		return $html;
	}

	public function forget(): void {
		// A new token, not an increment. Two refreshes that overlap each write their own value,
		// so the later one cannot land on the same generation the earlier one already published.
		$this->writeScalar( self::GENERATION, self::freshGeneration(), 30 * 86400 );
		if ( null !== $this->store ) {
			$this->store->delete( self::TRANSIENT );
			return;
		}
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( self::TRANSIENT );
		}
	}

	private function installedVersion( mixed $plugin_data ): string {
		if ( is_array( $plugin_data ) && isset( $plugin_data['Version'] ) && is_string( $plugin_data['Version'] ) ) {
			$version = trim( $plugin_data['Version'] );
			if ( '' !== $version ) {
				return $version;
			}
		}
		return $this->version;
	}

	/** @return array<string,string>|null */
	private function currentRelease(): ?array {
		try {
			return $this->readRelease();
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** @return array<string,string>|null */
	private function readRelease(): ?array {
		$stored     = $this->cacheGet();
		$generation = $this->generation();
		$has_gen    = is_array( $stored ) && array_key_exists( 'gen', $stored );
		$stored_gen = $has_gen ? self::generationId( $stored['gen'] ) : null;
		$current    = ! $has_gen || ( null !== $stored_gen && $stored_gen === $generation );
		if ( $current && is_array( $stored ) && ! empty( $stored['hit'] ) ) {
			if ( ! isset( $stored['release'] ) || null === $stored['release'] ) {
				return null;
			}
			if ( ! is_array( $stored['release'] ) || ! self::validRelease( $stored['release'] ) ) {
				$this->forget();
				return null;
			}
			return $stored['release'];
		}
		$decision = self::decide( $this->fetch() );
		$release  = $decision['release'];
		if ( is_array( $release ) && ! self::validRelease( $release ) ) {
			$release         = null;
			$decision['ttl'] = self::FAILURE_TTL;
		}
		// A Check again or upgrade that landed during this lookup wins. Returning the
		// release would let this request publish an offer that refresh just discarded.
		if ( $this->generation( true ) !== $generation ) {
			return null;
		}
		$this->cacheSet(
			array(
				'hit'     => 1,
				'gen'     => $generation,
				'release' => $release,
			),
			(int) $decision['ttl']
		);
		return is_array( $release ) ? $release : null;
	}

	/** @return array{status:int,body:string}|null */
	private function fetch(): ?array {
		try {
			$args = self::requestArgs( $this->version, $this->siteLabel() );
			if ( null !== $this->http ) {
				if ( ! is_callable( $this->http ) ) {
					return null;
				}
				$result = ( $this->http )( self::API, $args );
				if ( ! is_array( $result ) || ! isset( $result['status'], $result['body'] ) ) {
					return null;
				}
				return array(
					'status' => (int) $result['status'],
					'body'   => (string) $result['body'],
				);
			}
			return $this->fetchWithWordPress( $args );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array{status:int,body:string}|null
	 */
	private function fetchWithWordPress( array $args ): ?array {
		if ( ! function_exists( 'wp_remote_get' ) || ! function_exists( 'wp_remote_retrieve_response_code' ) || ! function_exists( 'wp_remote_retrieve_body' ) ) {
			return null;
		}
		$response = wp_remote_get( self::API, $args );
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
			return null;
		}
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		);
	}

	private function siteLabel(): string {
		if ( '' !== $this->site ) {
			return $this->site;
		}
		if ( function_exists( 'home_url' ) ) {
			$url = (string) home_url( '/' );
			if ( '' !== $url ) {
				return $url;
			}
		}
		return 'WordPress';
	}

	private function cacheGet(): mixed {
		if ( null !== $this->store ) {
			$value = $this->store->get( self::TRANSIENT );
			return false === $value ? null : $value;
		}
		if ( ! function_exists( 'get_site_transient' ) ) {
			return null;
		}
		$value = get_site_transient( self::TRANSIENT );
		return false === $value ? null : $value;
	}

	/** @param array<string,mixed> $value */
	private function cacheSet( array $value, int $ttl ): void {
		if ( null !== $this->store ) {
			$this->store->set( self::TRANSIENT, $value, $ttl );
			return;
		}
		if ( function_exists( 'set_site_transient' ) ) {
			set_site_transient( self::TRANSIENT, $value, $ttl );
		}
	}

	private function generation( bool $fresh = false ): string {
		$value = $fresh ? $this->readScalarFresh( self::GENERATION ) : $this->readScalar( self::GENERATION );
		return self::generationId( $value ) ?? '';
	}

	/** A token, or a decimal generation. Integers and numeric strings are the same value. */
	public static function generationId( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return '';
		}
		if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^[0-9]+$/', $value ) ) ) {
			return (string) ( 0 + $value );
		}
		if ( is_string( $value ) && preg_match( '/^g[0-9a-f]{16}$/', $value ) ) {
			return $value;
		}
		return null;
	}

	public static function freshGeneration(): string {
		return 'g' . bin2hex( random_bytes( 8 ) );
	}

	private function readScalar( string $key ): mixed {
		if ( null !== $this->store ) {
			$value = $this->store->get( $key );
			return false === $value ? null : $value;
		}
		if ( ! function_exists( 'get_site_transient' ) ) {
			return null;
		}
		$value = get_site_transient( $key );
		return false === $value ? null : $value;
	}

	/**
	 * The second generation read has to see another request's refresh. get_site_transient()
	 * keeps the first value for the rest of this request, so a lookup would miss the invalidation.
	 */
	private function readScalarFresh( string $key ): mixed {
		if ( null !== $this->store ) {
			if ( method_exists( $this->store, 'getFresh' ) ) {
				$value = $this->store->getFresh( $key );
				return false === $value ? null : $value;
			}
			return $this->readScalar( $key );
		}
		// Redis keeps a request-local copy. force=true reloads that copy from the
		// persistent cache without deleting the generation.
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_get' ) ) {
			$value = wp_cache_get( $key, 'site-transient', true );
			return false === $value ? null : $value;
		}
		$this->bypassTransientCache( $key );
		return $this->readScalar( $key );
	}

	private function bypassTransientCache( string $key ): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}
		// Redis and Memcached keep the site transient in this group. Deleting it
		// removes the generation, and the lookup then looks like a refresh.
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return;
		}
		foreach ( array( 'options', 'site-options' ) as $group ) {
			wp_cache_delete( 'alloptions', $group );
			wp_cache_delete( 'notoptions', $group );
			wp_cache_delete( '_site_transient_' . $key, $group );
			wp_cache_delete( '_site_transient_timeout_' . $key, $group );
		}
	}

	private function writeScalar( string $key, string $value, int $ttl ): void {
		if ( null !== $this->store ) {
			$this->store->set( $key, $value, $ttl );
			return;
		}
		if ( function_exists( 'set_site_transient' ) ) {
			set_site_transient( $key, $value, $ttl );
		}
	}

	private static function clip( string $text ): string {
		$text = str_replace( "\0", '', $text );
		if ( strlen( $text ) > 20000 ) {
			return substr( $text, 0, 20000 );
		}
		return $text;
	}

	private static function releasePage( mixed $url, string $version ): string {
		$fallback = 'https://github.com/' . self::REPOSITORY . '/releases/tag/v' . $version;
		if ( ! is_string( $url ) || ! str_starts_with( $url, 'https://github.com/' . self::REPOSITORY . '/' ) ) {
			return $fallback;
		}
		return null === self::browserUrl( $url ) ? $fallback : $url;
	}

	private static function publishedAt( mixed $value ): string {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value ) ) {
			return '';
		}
		return $value;
	}

	private static function browserUrl( string $url ): ?string {
		if ( ! str_starts_with( $url, 'https://' ) || strlen( $url ) > 2048 || preg_match( '/[\s\x00\\\\<>"\']/', $url ) ) {
			return null;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host || str_contains( $host, '..' ) ) {
			return null;
		}
		return $url;
	}

	private static function inlineHtml( string $text ): string {
		$html    = '';
		$offset  = 0;
		$pattern = '/\[([^\]\n]+)\]\((https:\/\/[^)\s]+)\)|\*\*([^*\n]+)\*\*|`([^`\n]+)`/';
		if ( preg_match_all( $pattern, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[0] as $i => $full ) {
				$start = (int) $full[1];
				$html .= self::esc( substr( $text, $offset, $start - $offset ) );
				$label = $matches[1][ $i ][0];
				$link  = $matches[2][ $i ][0];
				$bold  = $matches[3][ $i ][0];
				$code  = $matches[4][ $i ][0];
				if ( '' !== $label ) {
					$safe  = self::browserUrl( $link );
					$label = self::esc( $label );
					$html .= null === $safe ? $label : '<a href="' . self::esc( $safe ) . '">' . $label . '</a>';
				} elseif ( '' !== $bold ) {
					$html .= '<strong>' . self::esc( $bold ) . '</strong>';
				} else {
					$html .= '<code>' . self::esc( $code ) . '</code>';
				}
				$offset = $start + strlen( (string) $full[0] );
			}
		}
		return $html . self::esc( substr( $text, $offset ) );
	}

	private static function esc( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
