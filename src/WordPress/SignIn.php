<?php
/**
 * The pages where a visitor connects their Personal Agent to their account on this site: Direct
 * Sign-In (spec 4.2), Device Sign-In (spec 4.3), and the list of connected agents.
 *
 * The pages follow RFC 10027 (BCP 247): they show which agent asks, its domain, the account, and
 * what it will see, ask for consent every time, never approve by opening a link, and email the
 * account holder after each connection with a way to undo it.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\AgentDirectory;
use DoormanAi\Core\PapError;

final class SignIn {

	public const AUTHORIZE   = 'authorize';
	public const DEVICE      = 'device';
	public const CONNECTIONS = 'connections';

	private const BASE        = 'doorman-ai';
	private const REQUEST_TTL = 600;

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		// After Discovery, before themes and redirect plugins act on the URL. The user is known by then.
		add_action( 'init', array( $this, 'serve' ), 1 );
		add_action( 'delete_user', array( $this, 'userDeleted' ) );
		add_action( 'show_user_profile', array( $this, 'profileLink' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'accountMenu' ), 40 );
		add_filter( 'woocommerce_get_endpoint_url', array( $this, 'accountMenuUrl' ), 10, 2 );
	}

	/** The public URL of a sign-in page. */
	public static function url( string $page ): string {
		return set_url_scheme( home_url( '/' . self::BASE . '/' . $page ), 'https' );
	}

	public function serve(): void {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		$page = null;
		foreach ( array( self::AUTHORIZE, self::DEVICE, self::CONNECTIONS ) as $candidate ) {
			$own = (string) wp_parse_url( self::url( $candidate ), PHP_URL_PATH );
			if ( $path === $own || $path === $own . '/' ) {
				$page = $candidate;
			}
		}
		if ( null === $page ) {
			return;
		}
		nocache_headers();
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'; form-action 'self' https: http://127.0.0.1:* http://[::1]:*" );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( ! $this->plugin->agentsReady() ) {
			$this->page( 404, __( 'Not available', 'doorman-ai' ), '<p>' . esc_html__( 'This site doesn\'t offer sign-in to AI agents.', 'doorman-ai' ) . '</p>' );
		}
		$post = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );
		switch ( $page ) {
			case self::AUTHORIZE:
				$post ? $this->authorizeDecision() : $this->authorize();
				break;
			case self::DEVICE:
				$post ? $this->deviceSubmit() : $this->device();
				break;
			default:
				$post ? $this->disconnect() : $this->connections();
		}
		exit;
	}

	// ---------------------------------------------------------------- Direct Sign-In

	private function authorize(): void {
		$auth = $this->plugin->authServer();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- an OAuth request from another site.
		$rid = isset( $_GET['request'] ) ? sanitize_key( wp_unslash( $_GET['request'] ) ) : '';
		if ( '' !== $rid ) {
			$request = $this->load( 'auth', $rid );
			if ( null === $request ) {
				$this->page( 400, __( 'This sign-in has expired', 'doorman-ai' ), '<p>' . esc_html__( 'Go back to your AI agent and start again.', 'doorman-ai' ) . '</p>' );
			}
			$this->requireLogin( self::url( self::AUTHORIZE ) . '?request=' . $rid );
			$this->consent( $request, $rid, self::url( self::AUTHORIZE ) );
		}
		$params = array();
		foreach ( array( 'response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'resource', 'request_uri' ) as $name ) {
			$value = $_GET[ $name ] ?? null;
			if ( is_string( $value ) ) {
				$params[ $name ] = wp_unslash( $value );
			}
		}
		// phpcs:enable

		// Until the client and its redirect URI are verified, errors are shown here, never sent on.
		try {
			$client = $auth->client( (string) ( $params['client_id'] ?? '' ) );
		} catch ( PapError $e ) {
			$this->page( 400, __( 'This sign-in link doesn\'t work', 'doorman-ai' ), '<p>' . esc_html__( 'The AI agent that sent you here couldn\'t be verified, or isn\'t accepted on this site.', 'doorman-ai' ) . '</p>' );
		}
		$redirect = (string) ( $params['redirect_uri'] ?? '' );
		if ( '' === $redirect || ! AgentDirectory::redirectMatches( $redirect, $client['redirect_uris'] ) ) {
			$this->page( 400, __( 'This sign-in link doesn\'t work', 'doorman-ai' ), '<p>' . esc_html__( 'The AI agent that sent you here gave a return address it hasn\'t registered.', 'doorman-ai' ) . '</p>' );
		}
		$state = isset( $params['state'] ) ? mb_substr( $params['state'], 0, 1024 ) : null;
		$fail  = function ( string $error, string $description = '' ) use ( $redirect, $state, $auth ): void {
			$this->sendBack( $redirect, array_filter( array( 'error' => $error, 'error_description' => $description ) ), $state, $auth->issuer(), 302 );
		};
		if ( isset( $params['request_uri'] ) ) {
			$fail( 'invalid_request', 'Pushed authorization requests are not supported.' );
		}
		if ( 'code' !== ( $params['response_type'] ?? '' ) ) {
			$fail( 'unsupported_response_type' );
		}
		if ( ! $auth->enabled() ) {
			$fail( 'access_denied', 'This site does not offer sign-in to Personal Agents right now.' );
		}
		$challenge = (string) ( $params['code_challenge'] ?? '' );
		if ( 'S256' !== ( $params['code_challenge_method'] ?? '' ) || ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $challenge ) ) {
			$fail( 'invalid_request', 'PKCE with code_challenge_method S256 is required.' );
		}
		if ( isset( $params['resource'] ) && $params['resource'] !== $auth->issuer() ) {
			$fail( 'invalid_target' );
		}
		try {
			$scopes = $auth->parseScopes( $params['scope'] ?? null );
		} catch ( PapError $e ) {
			$fail( 'invalid_scope', $e->getMessage() );
		}
		$rid = $this->store(
			'auth',
			array(
				'client_id'      => $client['client_id'],
				'name'           => $client['name'],
				'host'           => $client['host'],
				'logo_uri'       => $client['logo_uri'],
				'redirect_uri'   => $redirect,
				'state'          => $state,
				'code_challenge' => $challenge,
				'scopes'         => $scopes,
			)
		);
		// A short URL to come back to after signing in, so the login page needn't carry the request.
		wp_safe_redirect( self::url( self::AUTHORIZE ) . '?request=' . $rid, 302 );
		exit;
	}

	private function authorizeDecision(): void {
		$rid     = isset( $_POST['request'] ) ? sanitize_key( wp_unslash( $_POST['request'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		$request = '' !== $rid ? $this->load( 'auth', $rid ) : null;
		if ( null === $request ) {
			$this->page( 400, __( 'This sign-in has expired', 'doorman-ai' ), '<p>' . esc_html__( 'Go back to your AI agent and start again.', 'doorman-ai' ) . '</p>' );
		}
		$this->requireLogin( self::url( self::AUTHORIZE ) . '?request=' . $rid );
		$this->checkNonce( 'auth' . $rid );
		$this->forget( 'auth', $rid );
		$auth    = $this->plugin->authServer();
		$granted = $this->chosen( $request['scopes'] );
		if ( ! $granted || ! $auth->enabled() ) {
			$this->sendBack( $request['redirect_uri'], array( 'error' => 'access_denied' ), $request['state'], $auth->issuer(), 303 );
		}
		$user = wp_get_current_user();
		try {
			$code = $auth->issueCode( $request, (int) $user->ID, $granted );
		} catch ( PapError $e ) {
			$this->plugin->databaseFailed();
			$this->sendBack( $request['redirect_uri'], array( 'error' => 'server_error' ), $request['state'], $auth->issuer(), 303 );
		}
		$this->notify( $user, $request['name'], $request['host'], $granted );
		$this->sendBack( $request['redirect_uri'], array( 'code' => $code ), $request['state'], $auth->issuer(), 303 );
	}

	/**
	 * Sends the browser back to the agent's redirect URI, with the issuer in `iss` (RFC 9207).
	 *
	 * @param array<string,string> $params
	 */
	private function sendBack( string $redirect, array $params, ?string $state, string $issuer, int $status ): void {
		if ( null !== $state ) {
			$params['state'] = $state;
		}
		$params['iss'] = $issuer;
		$location      = $redirect . ( str_contains( $redirect, '?' ) ? '&' : '?' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		status_header( $status );
		header( 'Location: ' . $location );
		exit;
	}

	// ---------------------------------------------------------------- Device Sign-In

	private function device(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only prefills the form.
		$code = isset( $_GET['user_code'] ) ? strtoupper( preg_replace( '/[^A-Za-z-]/', '', (string) wp_unslash( $_GET['user_code'] ) ) ) : '';
		$code = substr( $code, 0, 12 );
		$this->requireLogin( self::url( self::DEVICE ) . ( '' !== $code ? '?user_code=' . rawurlencode( $code ) : '' ) );
		$this->deviceForm( $code, '' );
	}

	private function deviceForm( string $code, string $error ): void {
		$user = wp_get_current_user();
		$body = '<p>' . esc_html__( 'Enter the code your AI agent showed you. You\'ll see which agent asked, and what it will be able to see, before anything is connected.', 'doorman-ai' ) . '</p>'
			. ( '' !== $error ? '<p class="error" role="alert">' . esc_html( $error ) . '</p>' : '' )
			. '<form method="post" action="' . esc_url( self::url( self::DEVICE ) ) . '">'
			. wp_nonce_field( 'doorman_ai_device_code', '_wpnonce', false, false )
			. '<input type="hidden" name="step" value="code">'
			. '<label for="user_code">' . esc_html__( 'Code', 'doorman-ai' ) . '</label>'
			. '<input id="user_code" name="user_code" value="' . esc_attr( $code ) . '" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" maxlength="12" required placeholder="XXXX-XXXX" class="code">'
			. '<p class="buttons"><button type="submit" class="primary">' . esc_html__( 'Continue', 'doorman-ai' ) . '</button></p>'
			. '</form>'
			. $this->signedInAs( $user, self::url( self::DEVICE ) );
		$this->page( 200, __( 'Connect an AI agent', 'doorman-ai' ), $body );
	}

	private function deviceSubmit(): void {
		$this->requireLogin( self::url( self::DEVICE ) );
		$user = wp_get_current_user();
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		if ( 'code' === $step ) {
			$this->checkNonce( 'device_code' );
			$code = isset( $_POST['user_code'] ) ? substr( strtoupper( preg_replace( '/[^A-Za-z-]/', '', (string) wp_unslash( $_POST['user_code'] ) ) ), 0, 12 ) : '';
			// Codes are short, so wrong guesses are limited per account and per address.
			$limits = $this->plugin->limits();
			if ( $limits->used( 'device_miss_' . $user->ID ) >= 10 || $limits->used( 'device_miss_' . Limits::visitor() ) >= 20 ) {
				$this->deviceForm( $code, __( 'Too many wrong codes. Please wait 15 minutes and try again.', 'doorman-ai' ) );
			}
			$pending = '' !== $code ? $this->plugin->authServer()->pendingDevice( $code ) : null;
			if ( null === $pending ) {
				$limits->allow( 'device_miss_' . $user->ID, 10, 15 * MINUTE_IN_SECONDS );
				$limits->allow( 'device_miss_' . Limits::visitor(), 20, 15 * MINUTE_IN_SECONDS );
				$this->deviceForm( $code, __( 'That code isn\'t valid, or it has expired. Check it, or ask your AI agent for a new one.', 'doorman-ai' ) );
			}
			$rid = $this->store(
				'device',
				array(
					'ckey'    => $pending['ckey'],
					'user'    => (int) $user->ID,
					'name'    => (string) $pending['client_name'],
					'host'    => (string) AgentDirectory::httpsHost( (string) $pending['client_id'] ),
					'scopes'  => $pending['scopes'],
					'expires' => (int) $pending['expires'],
				)
			);
			$this->consent( $this->load( 'device', $rid ), $rid, self::url( self::DEVICE ) );
		}
		$rid     = isset( $_POST['request'] ) ? sanitize_key( wp_unslash( $_POST['request'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		$request = '' !== $rid ? $this->load( 'device', $rid ) : null;
		if ( null === $request || (int) $request['user'] !== (int) $user->ID ) {
			$this->deviceForm( '', __( 'This sign-in has expired. Ask your AI agent for a new code.', 'doorman-ai' ) );
		}
		$this->checkNonce( 'device' . $rid );
		$this->forget( 'device', $rid );
		$granted = $this->plugin->authServer()->enabled() ? $this->chosen( $request['scopes'] ) : array();
		if ( ! $this->plugin->authServer()->decideDevice( (string) $request['ckey'], (int) $user->ID, $granted ) ) {
			$this->deviceForm( '', __( 'This sign-in has expired. Ask your AI agent for a new code.', 'doorman-ai' ) );
		}
		if ( ! $granted ) {
			$this->page( 200, __( 'Not connected', 'doorman-ai' ), '<p>' . esc_html__( 'You declined, so the AI agent can\'t see your account. You can close this page.', 'doorman-ai' ) . '</p>' );
		}
		$this->notify( $user, (string) $request['name'], (string) $request['host'], $granted );
		$this->page(
			200,
			__( 'Connected', 'doorman-ai' ),
			/* translators: %s: the AI agent's name */
			'<p>' . esc_html( sprintf( __( '%s is connected to your account. Go back to it to carry on. You can close this page.', 'doorman-ai' ), $request['name'] ) ) . '</p>'
				. '<p><a href="' . esc_url( self::url( self::CONNECTIONS ) ) . '">' . esc_html__( 'See or disconnect your connected AI agents', 'doorman-ai' ) . '</a></p>'
		);
	}

	// ---------------------------------------------------------------- consent

	/**
	 * The consent page, shown for every sign-in (spec 4.2, 4.3 and 10.8).
	 *
	 * @param array<string,mixed> $request `name`, `host`, `scopes`.
	 */
	private function consent( array $request, string $rid, string $action ): void {
		$user   = wp_get_current_user();
		$site   = $this->plugin->siteName() ?: $this->plugin->domain();
		$offer  = $this->plugin->authServer()->scopes();
		$items  = '';
		foreach ( (array) $request['scopes'] as $scope ) {
			if ( ! isset( $offer[ $scope ] ) ) {
				continue;
			}
			$items .= '<li><label><input type="checkbox" name="scopes[]" value="' . esc_attr( $scope ) . '" checked> ' . esc_html( $offer[ $scope ]['description'] ) . '</label></li>';
		}
		$body = '<p class="agent"><strong>' . esc_html( (string) $request['name'] ) . '</strong> <span class="host">' . esc_html( (string) $request['host'] ) . '</span></p>'
			/* translators: 1: the site's name, 2: the user's display name */
			. '<p>' . esc_html( sprintf( __( 'This AI agent wants to connect to your account on %1$s, %2$s. It will be able to:', 'doorman-ai' ), $site, $user->display_name ) ) . '</p>'
			. '<form method="post" action="' . esc_url( $action ) . '">'
			. wp_nonce_field( 'doorman_ai_' . ( self::url( self::DEVICE ) === $action ? 'device' : 'auth' ) . $rid, '_wpnonce', false, false )
			. '<input type="hidden" name="request" value="' . esc_attr( $rid ) . '">'
			. '<ul class="scopes">' . $items . '</ul>'
			. '<p class="note">' . esc_html__( 'It can only look things up. It can\'t change your account, place orders, or cancel them. You can disconnect it at any time.', 'doorman-ai' ) . '</p>'
			. '<p class="warn">' . esc_html__( 'Only allow this if you started the sign-in yourself, from your own AI agent. If someone sent you this link or code, choose Don\'t allow.', 'doorman-ai' ) . '</p>'
			. '<p class="buttons"><button type="submit" name="decision" value="allow" class="primary">' . esc_html__( 'Allow', 'doorman-ai' ) . '</button> '
			. '<button type="submit" name="decision" value="deny">' . esc_html__( 'Don\'t allow', 'doorman-ai' ) . '</button></p>'
			. '</form>'
			. $this->signedInAs( $user, $action . ( self::url( self::AUTHORIZE ) === $action ? '?request=' . $rid : '' ) );
		$this->page( 200, __( 'Connect an AI agent?', 'doorman-ai' ), $body );
	}

	/**
	 * The scopes the User approved: those ticked, when they chose Allow.
	 *
	 * @param array<int,string> $requested
	 * @return array<int,string>
	 */
	private function chosen( array $requested ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by the caller.
		if ( 'allow' !== ( isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '' ) ) {
			return array();
		}
		$ticked = isset( $_POST['scopes'] ) ? array_map( 'strval', (array) wp_unslash( $_POST['scopes'] ) ) : array();
		// phpcs:enable
		return array_values( array_intersect( $requested, $ticked, array_keys( $this->plugin->authServer()->scopes() ) ) );
	}

	private function signedInAs( \WP_User $user, string $return ): string {
		/* translators: %s: the user's email address */
		return '<p class="who">' . esc_html( sprintf( __( 'Signed in as %s.', 'doorman-ai' ), $user->user_email ) )
			. ' <a href="' . esc_url( wp_logout_url( $return ) ) . '">' . esc_html__( 'Not you?', 'doorman-ai' ) . '</a></p>';
	}

	/**
	 * Emails the account holder about a new connection, so a sign-in someone else started doesn't go unnoticed.
	 *
	 * @param array<int,string> $scopes
	 */
	private function notify( \WP_User $user, string $name, string $host, array $scopes ): void {
		$site    = $this->plugin->siteName() ?: $this->plugin->domain();
		$offer   = $this->plugin->authServer()->scopes();
		$what    = implode( "\n", array_map( static fn( $s ) => '- ' . ( $offer[ $s ]['description'] ?? $s ), $scopes ) );
		/* translators: %s: site name */
		$subject = sprintf( __( 'An AI agent was connected to your %s account', 'doorman-ai' ), $site );
		$message = sprintf(
			/* translators: 1: user's name, 2: agent's name, 3: agent's domain, 4: site name, 5: list of access, 6: connections page URL */
			__( "Hi %1\$s,\n\n%2\$s (%3\$s) was just connected to your account on %4\$s. It can:\n%5\$s\n\nIt can't change your account or orders.\n\nIf this wasn't you, disconnect it here: %6\$s", 'doorman-ai' ),
			$user->display_name,
			$name,
			$host,
			$site,
			$what,
			self::url( self::CONNECTIONS )
		);
		$mail = (array) apply_filters( 'doorman_ai_signin_email', array( 'subject' => $subject, 'message' => $message ), $user, $name, $host, $scopes );
		if ( ! empty( $mail['message'] ) ) {
			wp_mail( $user->user_email, (string) $mail['subject'], (string) $mail['message'] );
		}
	}

	// ---------------------------------------------------------------- connected agents

	private function connections( string $notice = '' ): void {
		$this->requireLogin( self::url( self::CONNECTIONS ) );
		$user   = wp_get_current_user();
		$offer  = $this->plugin->authServer()->scopes();
		$grants = $this->plugin->authServer()->grants( (int) $user->ID );
		$body   = '' !== $notice ? '<p class="notice" role="status">' . esc_html( $notice ) . '</p>' : '';
		if ( ! $grants ) {
			$body .= '<p>' . esc_html__( 'No AI agents are connected to your account.', 'doorman-ai' ) . '</p>';
		}
		foreach ( $grants as $grant ) {
			$what  = implode( '; ', array_map( static fn( $s ) => $offer[ $s ]['description'] ?? $s, $grant['scopes'] ) );
			$used  = (int) $grant['used_at'] > (int) $grant['created_at'] + 60
				/* translators: %s: a date */
				? sprintf( __( 'last used %s', 'doorman-ai' ), wp_date( get_option( 'date_format' ), (int) $grant['used_at'] ) )
				: __( 'not used since', 'doorman-ai' );
			$body .= '<div class="grant"><p><strong>' . esc_html( (string) $grant['client_name'] ) . '</strong> <span class="host">' . esc_html( (string) AgentDirectory::httpsHost( (string) $grant['client_id'] ) ) . '</span></p>'
				/* translators: 1: a date, 2: "last used …" */
				. '<p class="small">' . esc_html( sprintf( __( 'Connected %1$s, %2$s.', 'doorman-ai' ), wp_date( get_option( 'date_format' ), (int) $grant['created_at'] ), $used ) ) . '</p>'
				. '<p class="small">' . esc_html( $what ) . '</p>'
				. '<form method="post" action="' . esc_url( self::url( self::CONNECTIONS ) ) . '">'
				. wp_nonce_field( 'doorman_ai_disconnect', '_wpnonce', false, false )
				. '<input type="hidden" name="grant" value="' . esc_attr( (string) $grant['id'] ) . '">'
				. '<button type="submit">' . esc_html__( 'Disconnect', 'doorman-ai' ) . '</button></form></div>';
		}
		$body .= $this->signedInAs( $user, self::url( self::CONNECTIONS ) );
		$this->page( 200, __( 'Connected AI agents', 'doorman-ai' ), $body );
	}

	private function disconnect(): void {
		$this->requireLogin( self::url( self::CONNECTIONS ) );
		$this->checkNonce( 'disconnect' );
		$id = isset( $_POST['grant'] ) ? sanitize_key( wp_unslash( $_POST['grant'] ) ) : '';
		$ok = '' !== $id && $this->plugin->authServer()->revokeGrant( $id, (int) get_current_user_id() );
		$this->connections( $ok ? __( 'Disconnected. That AI agent can no longer see your account.', 'doorman-ai' ) : '' );
	}

	public function userDeleted( int $user_id ): void {
		try {
			$this->plugin->authServer()->revokeAccount( $user_id );
		} catch ( \Throwable $e ) {
			return; // The tables may not exist yet; the account's tokens stop working anyway once it is gone.
		}
	}

	public function profileLink(): void {
		if ( ! $this->plugin->agentsReady() ) {
			return;
		}
		echo '<h2>' . esc_html__( 'AI agents', 'doorman-ai' ) . '</h2><p><a href="' . esc_url( self::url( self::CONNECTIONS ) ) . '">'
			. esc_html__( 'See or disconnect the AI agents connected to your account', 'doorman-ai' ) . '</a></p>';
	}

	/**
	 * Adds the connected agents page to WooCommerce's My Account menu, before Log out.
	 *
	 * @param array<string,string> $items
	 * @return array<string,string>
	 */
	public function accountMenu( $items ) {
		if ( ! is_array( $items ) || ! $this->plugin->agentsReady() ) {
			return $items;
		}
		$logout = isset( $items['customer-logout'] ) ? array( 'customer-logout' => $items['customer-logout'] ) : array();
		unset( $items['customer-logout'] );
		return $items + array( 'doorman-ai-connections' => __( 'AI agents', 'doorman-ai' ) ) + $logout;
	}

	/**
	 * @param mixed $url
	 * @param mixed $endpoint
	 * @return mixed
	 */
	public function accountMenuUrl( $url, $endpoint ) {
		return 'doorman-ai-connections' === $endpoint ? self::url( self::CONNECTIONS ) : $url;
	}

	// ---------------------------------------------------------------- helpers

	private function requireLogin( string $return ): void {
		if ( is_user_logged_in() ) {
			return;
		}
		wp_safe_redirect( wp_login_url( $return ), 302 );
		exit;
	}

	private function checkNonce( string $action ): void {
		if ( ! wp_verify_nonce( isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '', 'doorman_ai_' . $action ) ) {
			$this->page( 403, __( 'This page has expired', 'doorman-ai' ), '<p>' . esc_html__( 'Go back to your AI agent and start again.', 'doorman-ai' ) . '</p>' );
		}
	}

	/** @param array<string,mixed> $value */
	private function store( string $kind, array $value ): string {
		$rid = strtolower( wp_generate_password( 32, false, false ) );
		set_transient( 'dai_signin_' . $kind . '_' . $rid, $value, self::REQUEST_TTL );
		return $rid;
	}

	/** @return array<string,mixed>|null */
	private function load( string $kind, string $rid ): ?array {
		if ( ! preg_match( '/^[a-z0-9]{32}$/', $rid ) ) {
			return null;
		}
		$value = get_transient( 'dai_signin_' . $kind . '_' . $rid );
		return is_array( $value ) ? $value : null;
	}

	private function forget( string $kind, string $rid ): void {
		delete_transient( 'dai_signin_' . $kind . '_' . $rid );
	}

	/** Renders a page of the site's own, outside the theme, and stops. `$body` is HTML already escaped. */
	private function page( int $status, string $title, string $body ): void {
		status_header( $status );
		header( 'Content-Type: text/html; charset=utf-8' );
		$site = $this->plugin->siteName() ?: $this->plugin->domain();
		$icon = get_site_icon_url( 64 );
		$css  = 'body{margin:0;background:#f3f4f6;color:#111827;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}'
			. 'main{max-width:30rem;margin:3rem auto;padding:2rem;background:#fff;border-radius:12px;box-shadow:0 1px 3px rgba(0,0,0,.1)}'
			. '.site{display:flex;align-items:center;gap:.5rem;color:#4b5563;font-size:.9rem;margin-bottom:1rem}.site img{width:24px;height:24px;border-radius:4px}'
			. 'h1{font-size:1.4rem;margin:0 0 1rem}.host{color:#4b5563;font-size:.9rem}.agent{font-size:1.1rem}'
			. 'ul.scopes{list-style:none;padding:0}ul.scopes li{margin:.5rem 0}.note,.who,.small{color:#4b5563;font-size:.9rem}'
			. '.warn{background:#fef3c7;padding:.75rem;border-radius:8px;font-size:.9rem}.error{background:#fee2e2;padding:.75rem;border-radius:8px}'
			. '.notice{background:#d1fae5;padding:.75rem;border-radius:8px}.grant{border-top:1px solid #e5e7eb;padding-top:.75rem;margin-top:.75rem}'
			. 'label{display:block}input.code{font-size:1.4rem;letter-spacing:.15em;text-transform:uppercase;padding:.5rem;width:100%;box-sizing:border-box;margin:.5rem 0}'
			. 'button{font:inherit;padding:.6rem 1.2rem;border-radius:8px;border:1px solid #d1d5db;background:#fff;cursor:pointer}'
			. 'button.primary{background:' . ( sanitize_hex_color( (string) $this->plugin->setting( 'color' ) ) ?: '#1f2937' ) . ';color:#fff;border-color:transparent}'
			. '@media (max-width:34rem){main{margin:0;border-radius:0;min-height:100vh}}';
		echo '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
			. '<title>' . esc_html( $title . ' · ' . $site ) . '</title><style>' . $css . '</style></head><body><main>'
			. '<div class="site">' . ( $icon ? '<img src="' . esc_url( $icon ) . '" alt="">' : '' ) . esc_html( $site ) . '</div>'
			. '<h1>' . esc_html( $title ) . '</h1>' . $body // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			. '</main></body></html>';
		exit;
	}
}
