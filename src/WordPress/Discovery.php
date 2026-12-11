<?php
/**
 * Serves /.well-known/poppy.json (spec section 3), and the OAuth metadata that names the site's
 * authorization server (spec 3.2).
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\CanonicalHost;

final class Discovery {

	public const PATH          = '/.well-known/poppy.json';
	public const RESOURCE_PATH = '/.well-known/oauth-protected-resource';
	public const SERVER_PATH   = '/.well-known/oauth-authorization-server';

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		// Early, so no theme, redirect, or caching plugin handles the request first.
		add_action( 'init', array( $this, 'serve' ), 0 );
	}

	public function serve(): void {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		if ( ! in_array( $path, array( self::PATH, self::RESOURCE_PATH, self::SERVER_PATH ), true ) ) {
			return;
		}
		if ( ! $this->plugin->agentsReady() ) {
			if ( self::PATH === $path ) {
				$this->send( 404, array( 'error' => 'not_found' ) );
			}
			return; // Another plugin may publish OAuth metadata for the site.
		}
		// organization.domain must be the host that served the document (spec 3.1), so every
		// other host the site answers on, such as the bare domain of a www site, redirects there.
		// The metadata does too: its resource and issuer are on that host.
		$host     = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$location = CanonicalHost::redirect( $host, $this->plugin->domain(), $path );
		if ( null !== $location ) {
			$this->redirect( $location );
		}
		switch ( $path ) {
			case self::PATH:
				$this->send( 200, $this->document(), 300 );
				break;
			case self::RESOURCE_PATH:
				$this->send( 200, $this->resourceMetadata(), 300 );
				break;
			default:
				$this->send( 200, $this->serverMetadata(), 300 );
		}
	}

	/** Protected resource metadata (RFC 9728) for https://{organization.domain}, naming the issuer. */
	public function resourceMetadata(): array {
		$auth = $this->plugin->authServer();
		return array(
			'resource'                 => $auth->issuer(),
			'authorization_servers'    => array( $auth->issuer() ),
			'scopes_supported'         => array_keys( $auth->scopes() ),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => $this->plugin->siteName() ?: $this->plugin->domain(),
		);
	}

	/** Authorization server metadata (RFC 8414, spec 3.2). The issuer and the resource are the same URL. */
	public function serverMetadata(): array {
		$auth = $this->plugin->authServer();
		return array(
			'issuer'                                         => $auth->issuer(),
			'authorization_endpoint'                         => SignIn::url( SignIn::AUTHORIZE ),
			'device_authorization_endpoint'                  => rest_url( Plugin::NAMESPACE . '/oauth/device_authorization' ),
			'token_endpoint'                                 => rest_url( Plugin::NAMESPACE . '/oauth/token' ),
			'revocation_endpoint'                            => rest_url( Plugin::NAMESPACE . '/oauth/revoke' ),
			'grant_types_supported'                          => array( 'refresh_token', 'authorization_code', \DoormanAi\Core\AuthServer::DEVICE_GRANT ),
			'response_types_supported'                       => array( 'code' ),
			'code_challenge_methods_supported'               => array( 'S256' ),
			'authorization_response_iss_parameter_supported' => true,
			'token_endpoint_auth_methods_supported'          => array( 'private_key_jwt' ),
			'token_endpoint_auth_signing_alg_values_supported' => array( 'ES256', 'PS384' ),
			'revocation_endpoint_auth_methods_supported'     => array( 'private_key_jwt' ),
			'client_id_metadata_document_supported'          => true,
			'scopes_supported'                               => array_keys( $auth->scopes() ),
			'protected_resources'                            => array( $auth->issuer() ),
			'service_documentation'                          => SignIn::url( SignIn::CONNECTIONS ),
		);
	}

	/** @return array<string,mixed> */
	public function document(): array {
		$organization = array(
			'name'   => $this->plugin->siteName() ?: $this->plugin->domain(),
			'domain' => $this->plugin->domain(),
		);
		$icon         = get_site_icon_url( 512 );
		if ( $icon && str_starts_with( $icon, 'https://' ) ) {
			$organization['logo_uri'] = $icon;
		}
		$description = trim( (string) $this->plugin->setting( 'description' ) );
		if ( '' === $description ) {
			$description = $this->plugin->authServer()->enabled() && isset( $this->plugin->authServer()->scopes()['orders:read'] )
				/* translators: %s: site name */
				? sprintf( __( 'Questions about %s: its content, products, and services, and, once signed in, the status of your orders. It looks things up only and cannot change or place orders.', 'doorman-ai' ), $this->plugin->siteName() )
				/* translators: %s: site name */
				: sprintf( __( 'Questions about %s: its content, products, and services. It gives information only and cannot change accounts or place orders.', 'doorman-ai' ), $this->plugin->siteName() );
		}
		$auth   = $this->plugin->authServer();
		$scopes = array();
		$hints  = array();
		foreach ( $auth->scopes() as $name => $scope ) {
			$scopes[ $name ] = $scope['description'];
			$hints[ $name ]  = array(
				'changes'       => $scope['changes'],
				'personal_data' => (bool) $scope['personal_data'],
			);
		}
		$document = array(
			'protocol_version' => '1.0',
			'organization'     => $organization,
			'auth'             => $auth->enabled()
				? array(
					'scopes'      => $scopes,
					'scope_hints' => $hints,
				)
				: array( 'disabled' => true ),
			'agent'            => array(
				'protocols' => array(
					array(
						'type'        => 'poppy',
						'endpoint'    => self::endpoint(),
						'description' => $description,
					),
				),
			),
		);
		$capabilities = $this->plugin->capabilities()->discovery();
		if ( $capabilities ) {
			$document['capabilities'] = $capabilities;
		}
		return (array) apply_filters( 'doorman_ai_poppy_json', $document );
	}

	public static function endpoint(): string {
		return rest_url( Plugin::NAMESPACE . '/conversations' );
	}

	private function redirect( string $location ): void {
		status_header( 301 );
		header( 'Location: ' . $location );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Cache-Control: public, max-age=300' );
		exit;
	}

	/** @param array<string,mixed> $body */
	private function send( int $status, array $body, int $max_age = 0 ): void {
		status_header( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'X-Robots-Tag: noindex' );
		header( $max_age ? "Cache-Control: public, max-age={$max_age}" : 'Cache-Control: no-store' );
		echo wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		exit;
	}
}
