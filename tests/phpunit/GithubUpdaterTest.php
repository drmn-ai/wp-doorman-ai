<?php
/**
 * GitHub Releases updater: notices, the details modal, caching, and WP-Cron.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 */

declare(strict_types=1);

namespace DoormanAi\Tests;

use DoormanAi\WordPress\GithubUpdater;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/github-updater-wp.php';

final class GithubUpdaterTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['doorman_test_is_admin']      = false;
		$GLOBALS['doorman_test_cron']           = false;
		$GLOBALS['doorman_test_caps']           = array();
		$GLOBALS['doorman_http_log']            = array();
		$GLOBALS['doorman_site_transients']     = array();
		$GLOBALS['doorman_site_transient_ttl']  = array();
		$GLOBALS['doorman_ext_object_cache']    = false;
		$GLOBALS['doorman_cache_deleted']       = array();
		$GLOBALS['doorman_cache_gets']          = array();
		$GLOBALS['doorman_local_cache']         = array();
		unset( $GLOBALS['doorman_http_response'] );
		$_GET    = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	public function testNewerReleaseIsOfferedFromTheZipAsset(): void {
		[ $updater, $cache, $http ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $this->body() ) );

		$offer = $updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE, array( 'en_US' ) );

		$this->assertIsArray( $offer );
		$this->assertSame( '0.3.11', $offer['version'] );
		$this->assertSame( '0.3.11', $offer['new_version'] );
		$this->assertSame( 'doorman-ai', $offer['slug'] );
		$this->assertSame( $this->zip(), $offer['package'] );
		$this->assertStringNotContainsString( 'zipball', (string) json_encode( $offer ) );
		$this->assertSame( GithubUpdater::API, $http->url );
		$this->assertSame( 'application/vnd.github+json', $http->args['headers']['Accept'] );
		$this->assertStringContainsString( 'DoormanAi/0.3.10; https://example.com/', (string) $http->args['user-agent'] );
		$this->assertSame( 5, $http->args['timeout'] );
		$this->assertSame( GithubUpdater::SUCCESS_TTL, $cache->ttls[ GithubUpdater::TRANSIENT ] );
		$this->assertTrue( GithubUpdater::isNewer( '0.3.10', '0.3.9' ) );
		$this->assertSame( '0.3.10', GithubUpdater::versionFromTag( 'v0.3.10' ) );
	}

	public function testCurrentAndOlderReleasesStayAvailableForAutoUpdates(): void {
		[ $current ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $this->body( array( 'tag_name' => 'v0.3.10' ) ) ) );
		$same = $current->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );
		$this->assertIsArray( $same );
		$this->assertSame( '0.3.10', $same['new_version'] );
		$this->assertArrayHasKey( 'package', $same );
		$this->assertFalse( GithubUpdater::isNewer( $same['new_version'], '0.3.10' ) );

		[ $older ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $this->body( array( 'tag_name' => 'v0.3.8' ) ) ) );
		$behind = $older->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );
		$this->assertIsArray( $behind );
		$this->assertSame( '0.3.8', $behind['new_version'] );
		$this->assertFalse( GithubUpdater::isNewer( '0.3.8', '0.3.10' ) );
	}

	public function testOtherGithubPluginIsIgnored(): void {
		[ $updater, , $http ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $this->body() ) );
		$foreign = array( 'slug' => 'hello-dolly' );

		$this->assertSame( $foreign, $updater->onUpdate( $foreign, array( 'Version' => '1.0' ), 'hello-dolly/hello.php' ) );
		$this->assertSame( 0, $http->calls );
	}

	public function testReleasesWithoutTheZipOrStillInProgressAreIgnored(): void {
		[ $no_zip, $cache ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $this->body( array( 'assets' => array() ) ) ) );
		$this->assertFalse( $no_zip->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );
		$stored = $cache->values[ GithubUpdater::TRANSIENT ];
		$this->assertNull( $stored['release'] );
		$this->assertStringNotContainsString( 'zipball', (string) json_encode( $stored ) );

		$zipball = $this->body(
			array(
				'assets' => array(
					array(
						'name'                 => 'doorman-ai.zip',
						'state'                => 'uploaded',
						'browser_download_url' => 'https://api.github.com/repos/drmn-ai/wp-doorman-ai/zipball/v0.3.10',
					),
				),
			)
		);
		[ $bad_asset ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $zipball ) );
		$this->assertFalse( $bad_asset->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );

		[ $draft ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $this->body( array( 'draft' => true ) ) ) );
		$this->assertFalse( $draft->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );

		[ $preview ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $this->body( array( 'prerelease' => true ) ) ) );
		$this->assertFalse( $preview->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );
		$this->assertNull( GithubUpdater::versionFromTag( 'v0.3.10-rc.1' ) );
	}

	public function testErrorsAreNegativeCachedAndDoNotEscape(): void {
		[ $down, $cache, $http ] = $this->pair( static fn(): ?array => null );
		$this->assertFalse( $down->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );
		$this->assertSame( GithubUpdater::FAILURE_TTL, $cache->ttls[ GithubUpdater::TRANSIENT ] );
		$this->assertFalse( $down->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );
		$this->assertSame( 1, $http->calls );

		[ $limited, $limited_cache ] = $this->pair(
			static fn(): array => array( 'status' => 403, 'body' => '{"message":"API rate limit exceeded"}' )
		);
		$this->assertFalse( $limited->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );
		$this->assertSame( GithubUpdater::FAILURE_TTL, $limited_cache->ttls[ GithubUpdater::TRANSIENT ] );

		[ $invalid ] = $this->pair( static fn(): array => array( 'status' => 200, 'body' => '{' ) );
		$this->assertFalse( $invalid->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );

		[ $boom ] = $this->pair(
			static function (): ?array {
				throw new \RuntimeException( 'down' );
			}
		);
		$this->assertFalse( $boom->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );

		$this->assertGreaterThanOrEqual( 15 * 60, GithubUpdater::FAILURE_TTL );
		$this->assertLessThanOrEqual( 30 * 60, GithubUpdater::FAILURE_TTL );
		$this->assertGreaterThanOrEqual( 6 * 3600, GithubUpdater::SUCCESS_TTL );
		$this->assertLessThanOrEqual( 12 * 3600, GithubUpdater::SUCCESS_TTL );
	}

	public function testPluginsApiRendersOurReleaseOnly(): void {
		[ $updater, , $http ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $this->body() ) );

		$this->assertFalse( $updater->onPluginsApi( false, 'query_plugins', (object) array( 'slug' => 'doorman-ai' ) ) );
		$this->assertSame( 'leave', $updater->onPluginsApi( 'leave', 'plugin_information', (object) array( 'slug' => 'woocommerce' ) ) );
		$this->assertSame( 0, $http->calls );

		$info = $updater->onPluginsApi( false, 'plugin_information', (object) array( 'slug' => 'doorman-ai' ) );

		$this->assertInstanceOf( \stdClass::class, $info );
		$this->assertSame( 'Doorman.ai', $info->name );
		$this->assertSame( '0.3.11', $info->version );
		$this->assertSame( 'https://github.com/drmn-ai/wp-doorman-ai/', $info->homepage );
		$this->assertSame( $this->zip(), $info->download_link );
		$this->assertStringContainsString( 'Arnaud Budkiewicz', $info->author );
		$this->assertStringContainsString( 'href="https://drmn.ai/docs"', $info->sections['changelog'] );
		$this->assertStringNotContainsString( '<script>', $info->sections['changelog'] );
		$this->assertStringContainsString( '&lt;script&gt;', $info->sections['changelog'] );
		$updater->onPluginsApi( false, 'plugin_information', (object) array( 'slug' => 'doorman-ai' ) );
		$this->assertSame( 1, $http->calls );

		[ $quiet ] = $this->pair( static fn(): ?array => null );
		$quiet_info = $quiet->onPluginsApi( false, 'plugin_information', (object) array( 'slug' => 'doorman-ai' ) );
		$this->assertInstanceOf( \stdClass::class, $quiet_info );
		$this->assertSame( '0.3.10', $quiet_info->version );
		$this->assertObjectNotHasProperty( 'download_link', $quiet_info );
	}

	public function testUpgradeAndCheckAgainClearTheCache(): void {
		[ $updater, $cache, $http ] = $this->pair( fn(): array => array( 'status' => 200, 'body' => $this->body() ) );
		$updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );

		$updater->onUpgraded( null, array( 'action' => 'update', 'type' => 'plugin', 'plugins' => array( 'akismet/akismet.php' ) ) );
		$this->assertArrayHasKey( GithubUpdater::TRANSIENT, $cache->values );
		$updater->onUpgraded( null, array( 'action' => 'update', 'type' => 'plugin', 'plugins' => array( GithubUpdater::PLUGIN_FILE ) ) );
		$this->assertArrayNotHasKey( GithubUpdater::TRANSIENT, $cache->values );
		$updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );
		$this->assertSame( 2, $http->calls );

		[ $forced, $forced_cache, $forced_http ] = $this->pair( static fn(): array => array( 'status' => 500, 'body' => '' ) );
		$forced->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );
		$this->assertFalse( $forced->prepareForceCheck( array( '1' ), true, true ) );
		$this->assertFalse( $forced->prepareForceCheck( '1', false, true ) );
		$this->assertFalse( $forced->prepareForceCheck( '1', true, false ) );
		$this->assertFalse( $forced->prepareForceCheck( '1', true, true, 'POST' ) );
		$this->assertArrayHasKey( GithubUpdater::TRANSIENT, $forced_cache->values );
		$this->assertTrue( $forced->prepareForceCheck( '1', true, true, 'GET' ) );
		$this->assertArrayNotHasKey( GithubUpdater::TRANSIENT, $forced_cache->values );
		$forced->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );
		$this->assertSame( 2, $forced_http->calls );
	}

	public function testRefreshDuringLookupDoesNotRestoreTheCache(): void {
		$box = new \stdClass();
		[ $updater, $cache, $http ] = $this->pair(
			function () use ( $box ): array {
				$box->updater->forget();
				return array( 'status' => 200, 'body' => $this->body() );
			}
		);
		$box->updater = $updater;

		$offer = $updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );

		$this->assertFalse( $offer );
		$this->assertArrayNotHasKey( GithubUpdater::TRANSIENT, $cache->values );
		$updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );
		$this->assertSame( 2, $http->calls );
	}

	public function testOverlappingRefreshesAndNumericGenerationsStayDistinct(): void {
		$this->assertSame( '1', GithubUpdater::generationId( 1 ) );
		$this->assertSame( GithubUpdater::generationId( 1 ), GithubUpdater::generationId( '1' ) );
		$this->assertNotSame( GithubUpdater::freshGeneration(), GithubUpdater::freshGeneration() );

		$store = new class() {
			/** @var array<string,mixed> */
			public array $values = array();
			/** @var array<int,string> */
			public array $writes = array();
			public function get( string $key ): mixed {
				if ( ! array_key_exists( $key, $this->values ) ) {
					return null;
				}
				$value = $this->values[ $key ];
				return is_int( $value ) ? (string) $value : $value;
			}
			/** @param mixed $value */
			public function set( string $key, $value, int $ttl ): void {
				unset( $ttl );
				if ( GithubUpdater::GENERATION === $key ) {
					$this->writes[] = (string) $value;
				}
				$this->values[ $key ] = $value;
			}
			public function delete( string $key ): void {
				unset( $this->values[ $key ] );
			}
		};
		$updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10', $store, static fn(): array => array( 'status' => 500, 'body' => '' ), 'https://example.com/' );
		$updater->forget();
		$updater->forget();
		$this->assertCount( 2, $store->writes );
		$this->assertNotSame( $store->writes[0], $store->writes[1] );

		$store->values[ GithubUpdater::GENERATION ] = 1;
		$store->values[ GithubUpdater::TRANSIENT ]  = array(
			'hit'     => 1,
			'gen'     => 1,
			'release' => array(
				'version'   => '0.3.10',
				'package'   => 'https://github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.10/doorman-ai.zip',
				'url'       => 'https://github.com/drmn-ai/wp-doorman-ai/releases/tag/v0.3.10',
				'notes'     => '',
				'published' => '2026-12-11T22:30:55Z',
			),
		);
		$offer = $updater->onUpdate( false, array( 'Version' => '0.3.10' ), GithubUpdater::PLUGIN_FILE );
		$this->assertIsArray( $offer );
		$this->assertSame( '0.3.10', $offer['new_version'] );
	}

	public function testCronRegistersTheUpdaterAndAdminDoesNotOwnIt(): void {
		$this->assertTrue( GithubUpdater::runsInContext( false, true, false ) );
		$this->assertFalse( GithubUpdater::runsInContext( false, false, false ) );

		$GLOBALS['doorman_test_cron'] = true;
		$this->assertTrue( GithubUpdater::runsHere() );
		$GLOBALS['doorman_test_cron'] = false;
		$GLOBALS['doorman_test_is_admin'] = true;
		$this->assertTrue( GithubUpdater::runsHere() );
		$GLOBALS['doorman_test_is_admin'] = false;
		$this->assertFalse( GithubUpdater::runsHere() );

		$plugin = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/WordPress/Plugin.php' );
		$updater = strpos( $plugin, 'new GithubUpdater(' );
		$admin   = strpos( $plugin, 'if ( is_admin() )' );
		$this->assertIsInt( $updater );
		$this->assertIsInt( $admin );
		$this->assertLessThan( $admin, $updater );
		$this->assertStringContainsString( 'GithubUpdater::runsHere()', $plugin );
	}

	public function testWordPressHttpUsesSiteTransients(): void {
		$GLOBALS['doorman_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => $this->body(),
		);
		$updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10' );

		$offer = $updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );

		$this->assertIsArray( $offer );
		$this->assertSame( $this->zip(), $offer['package'] );
		$this->assertSame( GithubUpdater::API, $GLOBALS['doorman_http_log'][0]['url'] );
		$this->assertSame( 'application/vnd.github+json', $GLOBALS['doorman_http_log'][0]['args']['headers']['Accept'] );
		$this->assertSame( 5, $GLOBALS['doorman_http_log'][0]['args']['timeout'] );
		$this->assertTrue( $GLOBALS['doorman_http_log'][0]['args']['reject_unsafe_urls'] );
		$this->assertSame( GithubUpdater::SUCCESS_TTL, $GLOBALS['doorman_site_transient_ttl'][ GithubUpdater::TRANSIENT ] );
		$updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );
		$this->assertCount( 1, $GLOBALS['doorman_http_log'] );
	}

	public function testWordPressErrorIsNegativeCached(): void {
		$GLOBALS['doorman_http_response'] = new \DoormanTestWpError( 'down' );
		$updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10' );

		$this->assertFalse( $updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );
		$this->assertSame( GithubUpdater::FAILURE_TTL, $GLOBALS['doorman_site_transient_ttl'][ GithubUpdater::TRANSIENT ] );
		$updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );
		$this->assertCount( 1, $GLOBALS['doorman_http_log'] );
	}

	public function testUpdatesScreenClearsCacheOnlyForACleanCheckAgain(): void {
		set_site_transient( GithubUpdater::TRANSIENT, array( 'hit' => 1, 'release' => null ), 900 );
		$plugins               = new \stdClass();
		$plugins->last_checked = time();
		$plugins->response     = array( 'other/plugin.php' => 'keep-me' );
		set_site_transient( 'update_plugins', $plugins );
		$updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10' );
		$seen    = $plugins->last_checked;

		$_GET['force-check'] = array( '1' );
		$GLOBALS['doorman_test_is_admin'] = true;
		$GLOBALS['doorman_test_caps']['update_plugins'] = true;
		$updater->onUpdatesScreen();
		$this->assertNotFalse( get_site_transient( GithubUpdater::TRANSIENT ) );
		$this->assertSame( $seen, get_site_transient( 'update_plugins' )->last_checked );
		$this->assertSame( 'keep-me', get_site_transient( 'update_plugins' )->response['other/plugin.php'] );

		$_GET['force-check'] = '1';
		$_SERVER['REQUEST_METHOD'] = 'get';
		$updater->onUpdatesScreen();
		$this->assertFalse( get_site_transient( GithubUpdater::TRANSIENT ) );
		$left = get_site_transient( 'update_plugins' );
		$this->assertSame( 0, $left->last_checked );
		$this->assertSame( 'keep-me', $left->response['other/plugin.php'] );
	}

	public function testExternalObjectCacheKeepsTheGeneration(): void {
		$GLOBALS['doorman_ext_object_cache'] = true;
		$token = GithubUpdater::freshGeneration();
		set_site_transient( GithubUpdater::GENERATION, $token, 3600 );
		$GLOBALS['doorman_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => $this->body(),
		);
		$updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10' );

		$offer = $updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE );

		$this->assertIsArray( $offer );
		$this->assertSame( '0.3.11', $offer['new_version'] );
		$this->assertSame( $token, get_site_transient( GithubUpdater::GENERATION ) );
		$groups = array_column( $GLOBALS['doorman_cache_deleted'], 1 );
		$this->assertNotContains( 'site-transient', $groups );
	}

	public function testDatabaseCacheBustDoesNotTouchTheSiteTransientGroup(): void {
		$GLOBALS['doorman_ext_object_cache'] = false;
		set_site_transient( GithubUpdater::GENERATION, GithubUpdater::freshGeneration(), 3600 );
		$GLOBALS['doorman_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => $this->body(),
		);
		$updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10' );

		$this->assertIsArray( $updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );
		$deleted = $GLOBALS['doorman_cache_deleted'];
		$this->assertContains( array( 'alloptions', 'options' ), $deleted );
		$groups = array_column( $deleted, 1 );
		$this->assertNotContains( 'site-transient', $groups );
	}

	public function testStaleLocalCacheCannotReturnAnInvalidatedRelease(): void {
		$GLOBALS['doorman_ext_object_cache'] = true;
		$old = GithubUpdater::freshGeneration();
		$new = GithubUpdater::freshGeneration();
		set_site_transient( GithubUpdater::GENERATION, $old, 3600 );
		// Another request wrote a new token. This request's local cache still has the old one.
		$GLOBALS['doorman_site_transients'][ GithubUpdater::GENERATION ] = $new;
		$GLOBALS['doorman_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => $this->body(),
		);
		$updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10' );

		$this->assertFalse( $updater->onUpdate( false, $this->installed(), GithubUpdater::PLUGIN_FILE ) );
		$this->assertSame( $new, $GLOBALS['doorman_site_transients'][ GithubUpdater::GENERATION ] );
		$this->assertContains( array( GithubUpdater::GENERATION, 'site-transient', true ), $GLOBALS['doorman_cache_gets'] );
	}

	/** @return array<string,array{0:string}> */
	public static function rejectedPackageUrls(): array {
		return array(
			'plain http' => array( 'http://github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.10/doorman-ai.zip' ),
			'zipball'    => array( 'https://api.github.com/repos/drmn-ai/wp-doorman-ai/zipball/v0.3.10' ),
			'codeload'   => array( 'https://codeload.github.com/drmn-ai/wp-doorman-ai/zipball/v0.3.10/doorman-ai.zip' ),
			'other repo' => array( 'https://github.com/other/plugin/releases/download/v1/doorman-ai.zip' ),
			'other file' => array( 'https://github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.10/readme.txt' ),
		);
	}

	/** @dataProvider rejectedPackageUrls */
	public function testPackageUrlRejectsAnythingButTheReleaseAsset( string $url ): void {
		$this->assertNull( GithubUpdater::packageUrl( $url ) );
		$this->assertSame( $this->zip(), GithubUpdater::packageUrl( $this->zip() ) );
	}

	/**
	 * @param callable|null $responder
	 * @return array{0:GithubUpdater,1:object,2:object}
	 */
	private function pair( ?callable $responder = null ): array {
		$cache = new class() {
			/** @var array<string,mixed> */
			public array $values = array();
			/** @var array<string,int> */
			public array $ttls = array();

			public function get( string $key ): mixed {
				return array_key_exists( $key, $this->values ) ? $this->values[ $key ] : null;
			}

			/** @param mixed $value */
			public function set( string $key, $value, int $ttl ): void {
				$this->values[ $key ] = $value;
				$this->ttls[ $key ]   = $ttl;
			}

			public function delete( string $key ): void {
				unset( $this->values[ $key ], $this->ttls[ $key ] );
			}
		};
		$http = new class( $responder ) {
			public int $calls = 0;
			public string $url = '';
			/** @var array<string,mixed>|null */
			public ?array $args = null;

			public function __construct( private mixed $responder ) {}

			/** @param array<string,mixed> $args */
			public function __invoke( string $url, array $args ): mixed {
				++$this->calls;
				$this->url  = $url;
				$this->args = $args;
				if ( ! is_callable( $this->responder ) ) {
					return null;
				}
				return ( $this->responder )();
			}
		};
		$updater = new GithubUpdater( GithubUpdater::PLUGIN_FILE, '0.3.10', $cache, $http, 'https://example.com/' );
		return array( $updater, $cache, $http );
	}

	/** @param array<string,mixed> $over */
	private function body( array $over = array() ): string {
		$release = array(
			'tag_name'     => 'v0.3.11',
			'draft'        => false,
			'prerelease'   => false,
			'html_url'     => 'https://github.com/drmn-ai/wp-doorman-ai/releases/tag/v0.3.11',
			'body'         => "Hello\n\n- Fixed <script>alert(1)</script>\n\nSee [the docs](https://drmn.ai/docs).",
			'published_at' => '2026-12-11T22:30:55Z',
			'zipball_url'  => 'https://api.github.com/repos/drmn-ai/wp-doorman-ai/zipball/v0.3.11',
			'assets'       => array(
				array(
					'name'                 => 'doorman-ai.zip',
					'state'                => 'uploaded',
					'browser_download_url' => $this->zip(),
				),
			),
		);
		foreach ( $over as $key => $value ) {
			$release[ $key ] = $value;
		}
		return (string) json_encode( $release );
	}

	private function zip(): string {
		return 'https://github.com/drmn-ai/wp-doorman-ai/releases/download/v0.3.11/doorman-ai.zip';
	}

	/** @return array<string,string> */
	private function installed(): array {
		return array( 'Version' => '0.3.10' );
	}
}
