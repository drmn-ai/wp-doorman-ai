<?php
/**
 * Serves /.well-known/poppy.json (spec section 3).
 *
 * @package OpenConcierge
 */

declare(strict_types=1);

namespace OpenConcierge\WordPress;

final class Discovery {

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		// Early, so no theme, redirect, or caching plugin handles the request first.
		add_action( 'init', array( $this, 'serve' ), 0 );
	}

	public function serve(): void {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		if ( '/.well-known/poppy.json' === $path ) {
			if ( ! $this->plugin->agentsReady() ) {
				$this->send( 404, array( 'error' => 'not_found' ) );
			}
			$this->send( 200, $this->document(), 300 );
		}
		if ( '/.well-known/oauth-protected-resource' === $path && $this->plugin->agentsReady() ) {
			// No sign-in is offered, so the site has no authorization server (spec 3.2).
			$this->send( 404, array( 'error' => 'not_found' ) );
		}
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
			/* translators: %s: site name */
			$description = sprintf( __( 'Questions about %s: its content, products, and services. It gives information only and cannot access accounts or place orders.', 'open-concierge' ), $this->plugin->siteName() );
		}
		$document = array(
			'protocol_version' => '1.0',
			'organization'     => $organization,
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
		return (array) apply_filters( 'open_concierge_poppy_json', $document );
	}

	public static function endpoint(): string {
		return rest_url( Plugin::NAMESPACE . '/conversations' );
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
