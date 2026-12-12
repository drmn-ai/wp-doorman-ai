<?php
/**
 * GitHub Releases updates: version check, zip asset, cache, and the details modal.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

use DoormanAi\WordPress\GithubUpdater;

final class GithubUpdaterCache {
	/** @var array<string,mixed> */
	public array $values = array();

	/** @var array<string,int> */
	public array $ttls = array();

	/** @var array<int,string> */
	public array $generation_writes = array();

	public function get( string $key ) {
		return array_key_exists( $key, $this->values ) ? $this->values[ $key ] : null;
	}

	public function set( string $key, $value, int $ttl ): void {
		if ( GithubUpdater::GENERATION === $key ) {
			$this->generation_writes[] = (string) $value;
		}
		$this->values[ $key ] = $value;
		$this->ttls[ $key ]   = $ttl;
	}

	public function delete( string $key ): void {
		unset( $this->values[ $key ], $this->ttls[ $key ] );
	}
}

final class GithubUpdaterHttp {
	public int $calls = 0;

	public string $url = '';

	/** @var array<string,mixed>|null */
	public ?array $args = null;

	/** @var callable|null */
	public $responder;

	public function __invoke( string $url, array $args ): ?array {
		++$this->calls;
		$this->url  = $url;
		$this->args = $args;
		if ( null === $this->responder ) {
			return null;
		}
		return ( $this->responder )();
	}
}

/**
 * @param array<string,mixed> $over
 */
function github_updater_body( array $over = array() ): string {
	$release = array(
		'tag_name'   => 'v0.3.11',
		'draft'      => false,
		'prerelease' => false,
		'html_url'   => 'https://github.com/drmn-ai/wp-doorman-ai/releases/tag/v0.3.11',
		'body'       => "Hello\n\n- Fixed <script>alert(1)</script>\n\nSee [the docs](https://drmn.ai/docs).",
		'published_at' => '2026-12-11T22:30:55Z',
		'zipball_url'  => 'https://api.github.com/repos/drmn-ai/wp-doorman-ai/zipball/v0.3.11',
		'tarball_url'  => 'https://api.github.com/repos/drmn-ai/wp-doorman-ai/tarball/v0.3.11',
		'assets'       => array(
			array(
				'name'                 => 'notes.txt',
				'state'                => 'uploaded',
				'browser_download_url' => 'https://github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.11/notes.txt',
			),
			array(
				'name'                 => 'doorman-ai.zip',
				'state'                => 'uploaded',
				'browser_download_url' => 'https://github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.11/doorman-ai.zip',
			),
		),
	);
	foreach ( $over as $key => $value ) {
		$release[ $key ] = $value;
	}
	return (string) json_encode( $release );
}

function github_updater_zip( string $version = '0.3.11' ): string {
	return 'https://github.com/drmn-ai/wp-doorman-ai/releases/download/v' . $version . '/doorman-ai.zip';
}

/**
 * @return array{0:GithubUpdater,1:GithubUpdaterCache,2:GithubUpdaterHttp}
 */
function github_updater_make( ?callable $responder = null ): array {
	$cache = new GithubUpdaterCache();
	$http  = new GithubUpdaterHttp();
	if ( null !== $responder ) {
		$http->responder = $responder;
	}
	$updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10', $cache, $http, 'https://example.com/' );
	return array( $updater, $cache, $http );
}

/** @return array<string,string> */
function github_updater_installed(): array {
	return array( 'Version' => '0.3.10', 'UpdateURI' => 'https://github.com/drmn-ai/wp-doorman-ai/' );
}

check( GithubUpdater::SUCCESS_TTL >= 6 * 3600 && GithubUpdater::SUCCESS_TTL <= 12 * 3600, 'a successful check is cached for 6 to 12 hours' );
check( GithubUpdater::FAILURE_TTL >= 15 * 60 && GithubUpdater::FAILURE_TTL <= 30 * 60, 'a failed check is cached for 15 to 30 minutes' );
check( GithubUpdater::runsInContext( false, true, false ), 'cron registers the updater so auto-updates run without wp-admin' );
check( GithubUpdater::runsInContext( false, false, true ), 'WP-CLI registers the updater' );
check( GithubUpdater::runsInContext( true, false, false ), 'wp-admin registers the updater' );
check( ! GithubUpdater::runsInContext( false, false, false ), 'a front-end request does not register the updater' );

$plugin_source = (string) file_get_contents( dirname( __DIR__ ) . '/src/WordPress/Plugin.php' );
$updater_at    = strpos( $plugin_source, 'new GithubUpdater(' );
$admin_at      = strpos( $plugin_source, 'if ( is_admin() )' );
$legacy_at     = strpos( $plugin_source, 'Migration::legacyActive()' );
check( is_int( $updater_at ) && is_int( $admin_at ) && $updater_at < $admin_at, 'the updater is registered outside the is_admin block' );
check( is_int( $updater_at ) && is_int( $legacy_at ) && $updater_at < $legacy_at, 'updates still register while the plugin is standing aside' );
check( str_contains( $plugin_source, 'GithubUpdater::runsHere()' ), 'registration follows admin, cron, and WP-CLI' );
$uninstall = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
check( str_contains( $uninstall, GithubUpdater::TRANSIENT ), 'deleting the plugin clears the release cache' );
check( str_contains( $uninstall, "set_site_transient( '" . GithubUpdater::GENERATION . "'" ), 'uninstall moves the generation so an in-flight lookup cannot refill the cache' );
check( ! str_contains( $uninstall, "delete_site_transient( '" . GithubUpdater::GENERATION . "'" ), 'uninstall keeps the new generation in place' );
check( str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/src/WordPress/GithubUpdater.php' ), "'update_plugins_github.com'" ), 'the updater hooks update_plugins_github.com' );

$args = GithubUpdater::requestArgs( '0.3.10', 'https://example.com/' );
check( 5 === $args['timeout'], 'the GitHub request uses a short timeout' );
check( 'application/vnd.github+json' === $args['headers']['Accept'], 'the request asks for the GitHub JSON API' );
check( str_contains( (string) $args['user-agent'], 'DoormanAi/0.3.10' ), 'the User-Agent names the plugin and version' );
check( '0.3.10' === GithubUpdater::versionFromTag( 'v0.3.10' ), 'a leading v is stripped from the tag' );
check( '0.3.10' === GithubUpdater::versionFromTag( 'V0.3.10' ), 'a leading V is stripped from the tag' );
check( null === GithubUpdater::versionFromTag( 'v0.3.10-beta' ), 'a prerelease tag is not a version we install' );
check( GithubUpdater::isNewer( '0.3.10', '0.3.9' ), '0.3.10 is newer than 0.3.9 by version_compare, not string order' );
check( ! GithubUpdater::isNewer( '0.3.9', '0.3.10' ), 'an older release is not an update' );
check( ! GithubUpdater::isNewer( '0.3.10', '0.3.10' ), 'the same version is not an update' );

$zip = github_updater_zip();
check( $zip === GithubUpdater::packageUrl( $zip ), 'the release asset URL is accepted' );
check( null !== GithubUpdater::packageUrl( 'https://objects.githubusercontent.com/github-production-release-asset/1/ab' ), 'a GitHub release CDN host is accepted' );
foreach (
	array(
		'http://github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.10/doorman-ai.zip',
		'https://api.github.com/repos/drmn-ai/wp-doorman-ai/zipball/v0.3.10',
		'https://codeload.github.com/drmn-ai/wp-doorman-ai/zipball/v0.3.10/doorman-ai.zip',
		'https://github.com/other/plugin/releases/download/v1.0.0/doorman-ai.zip',
		'https://github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.10/other.zip',
		'https://github.com/drmn-ai/wp-doorman-ai/archive/refs/tags/v0.3.10/doorman-ai.zip',
		'https://user:pass@github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.10/doorman-ai.zip',
		'https://evil.example/doorman-ai.zip',
		'https://github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.10/doorman-ai.zip?raw=1',
	) as $rejected
) {
	check( null === GithubUpdater::packageUrl( $rejected ), 'rejected package URL: ' . $rejected );
}

$parsed = GithubUpdater::parseRelease( (array) json_decode( github_updater_body(), true ) );
check( is_array( $parsed ) && '0.3.11' === $parsed['version'] && $zip === $parsed['package'], 'a stable release with doorman-ai.zip is usable' );
check( is_array( $parsed ) && ! str_contains( $parsed['package'], 'zipball' ), 'the source zipball is not the package' );
check( null === GithubUpdater::parseRelease( (array) json_decode( github_updater_body( array( 'draft' => true ) ), true ) ), 'a draft is ignored' );
check( null === GithubUpdater::parseRelease( (array) json_decode( github_updater_body( array( 'prerelease' => true ) ), true ) ), 'a prerelease is ignored' );
check( null === GithubUpdater::parseRelease( (array) json_decode( github_updater_body( array( 'assets' => array() ) ), true ) ), 'a release without doorman-ai.zip is ignored' );
check(
	null === GithubUpdater::parseRelease(
		(array) json_decode(
			github_updater_body(
				array(
					'assets' => array(
						array(
							'name'                 => 'doorman-ai.zip',
							'state'                => 'uploaded',
							'browser_download_url' => 'https://api.github.com/repos/drmn-ai/wp-doorman-ai/zipball/v0.3.10',
						),
					),
				)
			),
			true
		)
	),
	'an asset that points at the zipball is ignored'
);
check(
	null === GithubUpdater::parseRelease(
		(array) json_decode(
			github_updater_body(
				array(
					'assets' => array(
						array(
							'name'                 => 'doorman-ai.zip',
							'state'                => 'starter',
							'browser_download_url' => $zip,
						),
					),
				)
			),
			true
		)
	),
	'an asset that is still uploading is ignored'
);

[ $updater, $cache, $http ] = github_updater_make( static fn(): array => array( 'status' => 200, 'body' => github_updater_body() ) );
$offer = $updater->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE, array( 'en_US' ) );
check( is_array( $offer ), 'a newer release is offered to WordPress' );
check( is_array( $offer ) && '0.3.11' === $offer['new_version'] && '0.3.11' === $offer['version'], 'the offered version has no leading v' );
check( is_array( $offer ) && $zip === $offer['package'] && GithubUpdater::SLUG === $offer['slug'], 'the offer downloads doorman-ai.zip' );
check( is_array( $offer ) && ! str_contains( (string) json_encode( $offer ), 'zipball' ), 'the offer does not mention the zipball' );
check( 1 === $http->calls && GithubUpdater::API === $http->url, 'the check calls the latest-release API' );
check( is_array( $http->args ) && 'application/vnd.github+json' === $http->args['headers']['Accept'], 'the live request sends the GitHub Accept header' );
check( is_array( $http->args ) && str_contains( (string) $http->args['user-agent'], 'DoormanAi/0.3.10; https://example.com/' ), 'the live request sends a User-Agent' );
check( GithubUpdater::SUCCESS_TTL === ( $cache->ttls[ GithubUpdater::TRANSIENT ] ?? 0 ), 'a good release is cached for the success interval' );
$again = $updater->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( $again === $offer && 1 === $http->calls, 'a second check uses the cache' );

$foreign = array( 'slug' => 'hello-dolly', 'version' => '1.0' );
$left    = $updater->onUpdate( $foreign, array( 'Version' => '1.0' ), 'hello-dolly/hello.php' );
check( $foreign === $left && 1 === $http->calls, 'another plugin hosted on github.com is left untouched' );

[ $current, $current_cache, $current_http ] = github_updater_make( static fn(): array => array( 'status' => 200, 'body' => github_updater_body( array( 'tag_name' => 'v0.3.10', 'html_url' => 'https://github.com/drmn-ai/wp-doorman-ai/releases/tag/v0.3.10' ) ) ) );
$same = $current->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( is_array( $same ) && '0.3.10' === $same['new_version'] && isset( $same['package'] ), 'the current release is reported so WordPress can show auto-updates' );
check( is_array( $same ) && ! GithubUpdater::isNewer( $same['new_version'], '0.3.10' ), 'the current release is not a newer version' );
unset( $current_http );
check( GithubUpdater::SUCCESS_TTL === ( $current_cache->ttls[ GithubUpdater::TRANSIENT ] ?? 0 ), 'being up to date is still a successful check' );

[ $older ] = github_updater_make( static fn(): array => array( 'status' => 200, 'body' => github_updater_body( array( 'tag_name' => 'v0.3.8' ) ) ) );
$behind = $older->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( is_array( $behind ) && '0.3.8' === $behind['new_version'] && ! GithubUpdater::isNewer( '0.3.8', '0.3.10' ), 'an older tag is reported and is not an update' );

[ $no_zip, $no_zip_cache ] = github_updater_make( static fn(): array => array( 'status' => 200, 'body' => github_updater_body( array( 'assets' => array() ) ) ) );
check( false === $no_zip->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE ), 'no zip means no update' );
$stored = $no_zip_cache->values[ GithubUpdater::TRANSIENT ] ?? null;
check( is_array( $stored ) && array_key_exists( 'release', $stored ) && null === $stored['release'], 'a release without the zip is cached as nothing to install' );
check( ! str_contains( (string) json_encode( $no_zip_cache->values ), 'zipball' ), 'the zipball URL is not stored' );

[ $draft ] = github_updater_make( static fn(): array => array( 'status' => 200, 'body' => github_updater_body( array( 'draft' => true ) ) ) );
check( false === $draft->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE ), 'a draft does not update the site' );
[ $pre ] = github_updater_make( static fn(): array => array( 'status' => 200, 'body' => github_updater_body( array( 'prerelease' => true ) ) ) );
check( false === $pre->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE ), 'a prerelease does not update the site' );

[ $down, $down_cache, $down_http ] = github_updater_make( static fn(): ?array => null );
check( false === $down->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE ), 'a failed request offers no update' );
check( GithubUpdater::FAILURE_TTL === ( $down_cache->ttls[ GithubUpdater::TRANSIENT ] ?? 0 ), 'a failure is negative-cached' );
check( false === $down->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE ) && 1 === $down_http->calls, 'a negative cache skips GitHub' );

[ $limited, $limited_cache, $limited_http ] = github_updater_make(
	static fn(): array => array( 'status' => 403, 'body' => '{"message":"API rate limit exceeded"}' )
);
check( false === $limited->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE ), 'a rate limit offers no update' );
check( GithubUpdater::FAILURE_TTL === ( $limited_cache->ttls[ GithubUpdater::TRANSIENT ] ?? 0 ), 'a rate limit is negative-cached' );
$limited->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( 1 === $limited_http->calls, 'a rate limit does not call GitHub again until the short cache ends' );

[ $broken ] = github_updater_make( static fn(): array => array( 'status' => 200, 'body' => '{not json' ) );
check( false === $broken->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE ), 'invalid JSON offers no update' );

$threw = false;
[ $boom ] = github_updater_make(
	static function (): ?array {
		throw new RuntimeException( 'GitHub is down' );
	}
);
try {
	$boom_result = $boom->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
} catch ( Throwable $e ) {
	$threw       = true;
	$boom_result = 'threw';
}
check( ! $threw && false === $boom_result, 'an HTTP exception does not escape into wp-admin' );

$throwing_cache = new class() {
	public function get( string $key ): mixed {
		throw new RuntimeException( 'cache down' );
	}
	public function set( string $key, $value, int $ttl ): void {}
	public function delete( string $key ): void {}
};
$guarded = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10', $throwing_cache, static fn(): array => array( 'status' => 200, 'body' => github_updater_body() ), 'https://example.com/' );
$guard_threw = false;
try {
	$guard_result = $guarded->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
} catch ( Throwable $e ) {
	$guard_threw  = true;
	$guard_result = 'threw';
}
check( ! $guard_threw && false === $guard_result, 'a cache failure offers no update and does not escape' );

[ $modal_updater, , $modal_http ] = github_updater_make( static fn(): array => array( 'status' => 200, 'body' => github_updater_body() ) );
check( false === $modal_updater->onPluginsApi( false, 'query_plugins', (object) array( 'slug' => GithubUpdater::SLUG ) ) && 0 === $modal_http->calls, 'other plugins_api actions are ignored' );
check( 'leave' === $modal_updater->onPluginsApi( 'leave', 'plugin_information', (object) array( 'slug' => 'woocommerce' ) ) && 0 === $modal_http->calls, 'another slug is ignored' );
$info = $modal_updater->onPluginsApi( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );
check( is_object( $info ), 'our slug returns plugin information' );
check( is_object( $info ) && 'Doorman.ai' === $info->name && '0.3.11' === $info->version, 'the modal names the release' );
check( is_object( $info ) && 'https://github.com/drmn-ai/wp-doorman-ai/' === $info->homepage, 'the modal links to the repository' );
check( is_object( $info ) && isset( $info->download_link ) && $zip === $info->download_link, 'the modal download is the zip asset' );
check( is_object( $info ) && str_contains( (string) $info->author, 'Arnaud Budkiewicz' ), 'the modal names the author' );
check( is_object( $info ) && str_contains( $info->sections['changelog'], 'the docs' ) && str_contains( $info->sections['changelog'], 'href="https://drmn.ai/docs"' ), 'release notes become HTML' );
check( is_object( $info ) && ! str_contains( $info->sections['changelog'], '<script>' ) && str_contains( $info->sections['changelog'], '&lt;script&gt;' ), 'release notes escape HTML' );
check( 1 === $modal_http->calls, 'the modal uses one GitHub request' );
$modal_updater->onPluginsApi( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );
check( 1 === $modal_http->calls, 'the modal reuses the cached release' );

[ $quiet ] = github_updater_make( static fn(): ?array => null );
$quiet_info = $quiet->onPluginsApi( false, 'plugin_information', (object) array( 'slug' => GithubUpdater::SLUG ) );
check( is_object( $quiet_info ) && '0.3.10' === $quiet_info->version && ! isset( $quiet_info->download_link ), 'a failed lookup still describes this plugin and does not offer a download' );

[ $fresh, $fresh_cache, $fresh_http ] = github_updater_make( static fn(): array => array( 'status' => 200, 'body' => github_updater_body() ) );
$fresh->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( 1 === $fresh_http->calls, 'the upgrade test starts with one request' );
$fresh->onUpgraded( null, array( 'action' => 'update', 'type' => 'plugin', 'plugins' => array( 'akismet/akismet.php' ) ) );
check( isset( $fresh_cache->values[ GithubUpdater::TRANSIENT ] ), 'updating another plugin keeps the cache' );
$fresh->onUpgraded( null, array( 'action' => 'install', 'type' => 'plugin', 'plugin' => GithubUpdater::PLUGIN_FILE ) );
check( isset( $fresh_cache->values[ GithubUpdater::TRANSIENT ] ), 'installing does not clear the update cache' );
$fresh->onUpgraded( null, array( 'action' => 'update', 'type' => 'plugin', 'plugins' => array( GithubUpdater::PLUGIN_FILE ) ) );
check( ! isset( $fresh_cache->values[ GithubUpdater::TRANSIENT ] ), 'upgrading Doorman.ai clears the release cache' );
$fresh->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( 2 === $fresh_http->calls, 'the next check after an upgrade asks GitHub again' );

[ $forced, $forced_cache, $forced_http ] = github_updater_make( static fn(): array => array( 'status' => 500, 'body' => '' ) );
$forced->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( isset( $forced_cache->values[ GithubUpdater::TRANSIENT ] ) && 1 === $forced_http->calls, 'a failure is stored before Check again' );
check( ! $forced->prepareForceCheck( array( '1' ), true, true ), 'an array force-check is ignored' );
check( ! $forced->prepareForceCheck( 'yes', true, true ), 'only force-check=1 counts' );
check( ! $forced->prepareForceCheck( '1', true, true, 'POST' ), 'Check again is a GET' );
check( ! $forced->prepareForceCheck( '1', false, true ), 'Check again only runs in wp-admin' );
check( ! $forced->prepareForceCheck( '1', true, false ), 'Check again requires update_plugins' );
check( isset( $forced_cache->values[ GithubUpdater::TRANSIENT ] ), 'a rejected Check again keeps the cache' );
check( $forced->prepareForceCheck( '1', true, true, 'GET' ), 'a clean Check again is accepted' );
check( ! isset( $forced_cache->values[ GithubUpdater::TRANSIENT ] ), 'Check again clears the negative cache' );
$forced->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( 2 === $forced_http->calls, 'Check again lets the next lookup call GitHub' );

$poison = new GithubUpdaterCache();
$poison->set(
	GithubUpdater::TRANSIENT,
	array(
		'hit'     => 1,
		'release' => array(
			'version' => '9.9.9',
			'package' => 'https://evil.example/doorman-ai.zip',
			'url'     => 'https://evil.example/',
			'notes'   => '',
			'published' => '',
		),
	),
	GithubUpdater::SUCCESS_TTL
);
$poison_http = new GithubUpdaterHttp();
$poisoned    = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10', $poison, $poison_http, 'https://example.com/' );
check( false === $poisoned->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE ), 'a cached package on another host is not installed' );
check( ! isset( $poison->values[ GithubUpdater::TRANSIENT ] ) && 0 === $poison_http->calls, 'a poisoned cache entry is dropped without a download' );

$race_box            = new stdClass();
$race_cache          = new GithubUpdaterCache();
$race_http           = new GithubUpdaterHttp();
$race_http->responder = static function () use ( $race_box ): array {
	$race_box->updater->forget();
	$race_box->updater->forget();
	return array( 'status' => 200, 'body' => github_updater_body() );
};
$race_box->updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10', $race_cache, $race_http, 'https://example.com/' );
$race_offer        = $race_box->updater->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( false === $race_offer, 'a superseded lookup is not published to WordPress' );
check( ! isset( $race_cache->values[ GithubUpdater::TRANSIENT ] ), 'that lookup does not write the answer back after the refresh' );
check( 2 === count( $race_cache->generation_writes ) && $race_cache->generation_writes[0] !== $race_cache->generation_writes[1], 'overlapping refreshes get different generations' );
$race_box->updater->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( 2 === $race_http->calls, 'the next check asks GitHub again after the interrupted lookup' );

$board = new class() {
	/** @var array<string,mixed> */
	public array $values = array();
};
$split = new class( $board ) {
	public bool $frozen = false;
	public mixed $cached = null;
	public function __construct( private object $board ) {}
	public function get( string $key ): mixed {
		if ( $this->frozen && GithubUpdater::GENERATION === $key ) {
			return $this->cached;
		}
		$value = $this->board->values[ $key ] ?? null;
		if ( GithubUpdater::GENERATION === $key ) {
			$this->cached = $value;
			$this->frozen = true;
		}
		return $value;
	}
	public function getFresh( string $key ): mixed {
		return $this->board->values[ $key ] ?? null;
	}
	public function set( string $key, $value, int $ttl ): void {
		unset( $ttl );
		$this->board->values[ $key ] = $value;
	}
	public function delete( string $key ): void {
		unset( $this->board->values[ $key ] );
	}
};
$other = new class( $board ) {
	public function __construct( private object $board ) {}
	public function get( string $key ): mixed {
		return $this->board->values[ $key ] ?? null;
	}
	public function set( string $key, $value, int $ttl ): void {
		unset( $ttl );
		$this->board->values[ $key ] = $value;
	}
	public function delete( string $key ): void {
		unset( $this->board->values[ $key ] );
	}
};
$other_updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10', $other, static fn(): ?array => null, 'https://example.com/' );
$split_http    = static function () use ( $other_updater ): array {
	$other_updater->forget();
	return array( 'status' => 200, 'body' => github_updater_body() );
};
$split_updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10', $split, $split_http, 'https://example.com/' );
check( false === $split_updater->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE ), 'a second request\'s refresh is visible before this lookup returns an offer' );
check( ! isset( $board->values[ GithubUpdater::TRANSIENT ] ), 'the stale lookup does not refill the release cache' );

check( '1' === GithubUpdater::generationId( 1 ) && '1' === GithubUpdater::generationId( '1' ), 'an integer generation and its database string are the same' );
$round = new class() {
	/** @var array<string,mixed> */
	public array $values = array();
	public function get( string $key ) {
		if ( ! array_key_exists( $key, $this->values ) ) {
			return null;
		}
		$value = $this->values[ $key ];
		return is_int( $value ) ? (string) $value : $value;
	}
	public function set( string $key, $value, int $ttl ): void {
		unset( $ttl );
		$this->values[ $key ] = $value;
	}
	public function delete( string $key ): void {
		unset( $this->values[ $key ] );
	}
};
$round->set( GithubUpdater::GENERATION, 1, 0 );
$round->set(
	GithubUpdater::TRANSIENT,
	array(
		'hit'     => 1,
		'gen'     => 1,
		'release' => array(
			'version'   => '0.3.11',
			'package'   => github_updater_zip(),
			'url'       => 'https://github.com/drmn-ai/wp-doorman-ai/releases/tag/v0.3.11',
			'notes'     => '',
			'published' => '2026-12-11T22:30:55Z',
		),
	),
	0
);
$round_calls = 0;
$round_http  = static function () use ( &$round_calls ): array {
	++$round_calls;
	return array( 'status' => 500, 'body' => '' );
};
$round_updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10', $round, $round_http, 'https://example.com/' );
$round_offer   = $round_updater->onUpdate( false, github_updater_installed(), GithubUpdater::PLUGIN_FILE );
check( is_array( $round_offer ) && '0.3.11' === $round_offer['new_version'] && 0 === $round_calls, 'a numeric generation still matches after it comes back as a string' );
