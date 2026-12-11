<?php
/**
 * REST routes: the Personal Agent Protocol conversation endpoint, the OAuth token, revocation, and
 * device authorization endpoints, and the website widget's chat and voice.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\ActionList;
use DoormanAi\Core\Lead;
use DoormanAi\Core\PapError;
use DoormanAi\Core\ShopCatalog;
use DoormanAi\Core\ToolRunner;
use DoormanAi\Core\Voice;
use DoormanAi\WordPress\Capabilities\LeadCapture;
use DoormanAi\WordPress\Capabilities\WooShop;

final class Rest {

	private const ID = '(?P<id>[A-Za-z0-9_-]{1,256})';

	/** The most website chat messages sent to the AI, and how many it drops at a time past that (see ChatBrain::window). */
	public const CHAT_HISTORY = 16;
	public const CHAT_STEP    = 6;

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'shapeErrors' ), 10, 3 );
	}

	public function routes(): void {
		$open = array( 'permission_callback' => '__return_true' );
		$base = '/conversations';

		register_rest_route(
			Plugin::NAMESPACE,
			$base,
			$open + array(
				'methods'  => 'POST',
				'callback' => fn( \WP_REST_Request $r ) => $this->agent( $r, fn( $s ) => $this->plugin->conversations()->start( $s, $r->get_body(), $r->get_query_params() ) ),
			)
		);
		register_rest_route(
			Plugin::NAMESPACE,
			$base . '/' . self::ID . '/messages',
			$open + array(
				'methods'  => 'POST',
				'callback' => fn( \WP_REST_Request $r ) => $this->agent( $r, fn( $s ) => $this->plugin->conversations()->message( $s, (string) $r->get_url_params()['id'], $r->get_body(), $r->get_query_params() ) ),
			)
		);
		register_rest_route(
			Plugin::NAMESPACE,
			$base . '/' . self::ID . '/events',
			$open + array(
				'methods'  => 'GET',
				'callback' => fn( \WP_REST_Request $r ) => $this->agent( $r, fn( $s ) => $this->plugin->conversations()->events( $s, (string) $r->get_url_params()['id'], $r->get_query_params() ) ),
			)
		);
		foreach ( array(
			'handoff'        => 'handoff',
			'handoff/cancel' => 'cancel',
			'close'          => 'close',
		) as $path => $kind ) {
			register_rest_route(
				Plugin::NAMESPACE,
				$base . '/' . self::ID . '/' . $path,
				$open + array(
					'methods'  => 'POST',
					'callback' => fn( \WP_REST_Request $r ) => $this->agent( $r, fn( $s ) => $this->plugin->conversations()->action( $s, (string) $r->get_url_params()['id'], $kind, $r->get_body(), $r->get_query_params() ) ),
				)
			);
		}

		foreach ( array(
			'token'                => 'token',
			'revoke'               => 'revoke',
			'device_authorization' => 'device',
		) as $path => $kind ) {
			register_rest_route(
				Plugin::NAMESPACE,
				'/oauth/' . $path,
				$open + array(
					'methods'  => 'POST',
					'callback' => fn( \WP_REST_Request $r ) => $this->oauth( $r, $kind ),
				)
			);
		}

		register_rest_route(
			Plugin::NAMESPACE,
			'/chat',
			$open + array(
				'methods'  => 'POST',
				'callback' => array( $this, 'chat' ),
			)
		);
		register_rest_route(
			Plugin::NAMESPACE,
			'/voice/session',
			$open + array(
				'methods'  => 'POST',
				'callback' => array( $this, 'voiceSession' ),
			)
		);
		register_rest_route(
			Plugin::NAMESPACE,
			'/search',
			$open + array(
				'methods'  => 'GET',
				'callback' => array( $this, 'search' ),
			)
		);
		register_rest_route(
			Plugin::NAMESPACE,
			'/tool',
			$open + array(
				'methods'  => 'POST',
				'callback' => array( $this, 'tool' ),
			)
		);
		$this->plugin->capabilities()->registerRoutes();
	}

	// ---------------------------------------------------------------- Personal Agents

	/** Verifies the Session header, runs the handler, and turns protocol errors into their JSON form. */
	private function agent( \WP_REST_Request $request, callable $handler ): \WP_REST_Response {
		try {
			if ( ! $this->plugin->agentsReady() ) {
				throw new PapError( 'not_found', 404 );
			}
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 150 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			$session = $this->plugin->verifier()->verify(
				array(
					'session'       => $request->get_header( 'poppy_session' ),
					'version'       => $request->get_header( 'poppy_version' ),
					'authorization' => $request->get_header( 'authorization' ),
				),
				$request->get_method(),
				// The public URL comes from the site's configuration, never from the Host header.
				rest_url( ltrim( $request->get_route(), '/' ) )
			);
			$result   = $handler( $session );
			$response = new \WP_REST_Response( $result['body'], $result['status'] );
		} catch ( PapError $e ) {
			if ( $e->status() >= 500 ) {
				$this->plugin->databaseFailed();
			}
			$response = new \WP_REST_Response( $e->body(), $e->status() );
			foreach ( $e->headers() as $name => $value ) {
				$response->header( $name, $value );
			}
		} catch ( \Throwable $e ) {
			$response = new \WP_REST_Response( array( 'error' => 'server_error' ), 500 );
		}
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The OAuth endpoints. Parameters come form-encoded in the body (RFC 6749 section 3.2), never in the URL.
	 *
	 * @param string $kind `token`, `revoke`, or `device`.
	 */
	private function oauth( \WP_REST_Request $request, string $kind ): \WP_REST_Response {
		try {
			if ( ! $this->plugin->agentsReady() ) {
				throw new PapError( 'not_found', 404 );
			}
			$type = strtolower( trim( explode( ';', (string) $request->get_header( 'content_type' ) )[0] ) );
			if ( 'application/x-www-form-urlencoded' !== $type ) {
				throw PapError::invalidRequest( 'Send the parameters form-encoded in the request body.' );
			}
			$limits = $this->plugin->limits();
			// Generous: hosted agents can share one address, and every code and assertion is unguessable.
			if ( ! $limits->allow( 'oauth_' . Limits::visitor(), 600, 5 * MINUTE_IN_SECONDS ) ) {
				throw new PapError( 'rate_limited', 429, '', array(), array( 'Retry-After' => '60' ) );
			}
			$params = array();
			foreach ( (array) $request->get_body_params() as $name => $value ) {
				if ( is_string( $name ) && is_string( $value ) ) {
					$params[ $name ] = $value;
				}
			}
			$auth = $this->plugin->authServer();
			switch ( $kind ) {
				case 'token':
					$body   = $auth->token( $params );
					$status = 200;
					break;
				case 'revoke':
					$auth->revoke( $params );
					$body   = null;
					$status = 200;
					break;
				default:
					$body   = $auth->deviceAuthorization( $params, SignIn::url( SignIn::DEVICE ) );
					$status = 200;
			}
			$response = new \WP_REST_Response( $body, $status );
		} catch ( PapError $e ) {
			if ( $e->status() >= 500 ) {
				$this->plugin->databaseFailed();
			}
			$response = new \WP_REST_Response( $e->body(), $e->status() );
			foreach ( $e->headers() as $name => $value ) {
				$response->header( $name, $value );
			}
		} catch ( \Throwable $e ) {
			$response = new \WP_REST_Response( array( 'error' => 'server_error' ), 500 );
		}
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * WordPress rejects some malformed requests, such as invalid JSON, before the handler runs.
	 * Give those the protocol's error shape too.
	 *
	 * @param mixed $response
	 * @param mixed $server
	 * @return mixed
	 */
	public function shapeErrors( $response, $server, \WP_REST_Request $request ) {
		if ( $response instanceof \WP_REST_Response && $response->is_error()
			&& ( str_starts_with( $request->get_route(), '/' . Plugin::NAMESPACE . '/conversations' )
				|| str_starts_with( $request->get_route(), '/' . Plugin::NAMESPACE . '/oauth/' ) ) ) {
			$data = $response->get_data();
			if ( is_array( $data ) && ! isset( $data['error'] ) ) {
				$status = $response->get_status();
				$oauth  = str_starts_with( $request->get_route(), '/' . Plugin::NAMESPACE . '/oauth/' );
				$error  = 404 === $status && ! $oauth ? 'conversation_not_found' : ( $status >= 500 ? 'server_error' : 'invalid_request' );
				$response->set_data( array( 'error' => $error ) );
			}
		}
		return $response;
	}

	// ---------------------------------------------------------------- website visitors

	public function chat( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->plugin->setting( 'chat_enabled' ) ) {
			return $this->fail( 404, 'Chat is turned off.' );
		}
		if ( ! $this->sameSite( $request ) ) {
			return $this->fail( 403, 'This endpoint is for this website\'s own widget.' );
		}
		if ( ! $this->plugin->limits()->allow( 'chat_' . Limits::visitor(), 20, 5 * MINUTE_IN_SECONDS ) ) {
			return $this->fail( 429, __( 'You\'re sending messages quickly. Please wait a few minutes.', 'doorman-ai' ) );
		}
		$messages = array();
		foreach ( array_slice( (array) $request->get_param( 'messages' ), -40 ) as $message ) {
			$role    = is_array( $message ) ? ( $message['role'] ?? '' ) : '';
			$content = is_array( $message ) && is_string( $message['content'] ?? null ) ? trim( $message['content'] ) : '';
			if ( in_array( $role, array( 'user', 'assistant' ), true ) && '' !== $content ) {
				$messages[] = array(
					'role'    => $role,
					'content' => mb_substr( $content, 0, 2000 ),
				);
			}
		}
		if ( ! $messages || 'user' !== end( $messages )['role'] ) {
			return $this->fail( 400, 'Send at least one message from the visitor.' );
		}
		$messages = \DoormanAi\Core\ChatBrain::window( $messages, self::CHAT_HISTORY, self::CHAT_STEP );
		$actions = new ActionList();
		$context = array(
			'channel' => 'web',
			'actions' => $actions,
			'page'    => Lead::page( is_string( $request->get_param( 'page' ) ) ? (string) $request->get_param( 'page' ) : '' ),
		);
		$chat_id = $request->get_param( 'conversation' );
		if ( is_string( $chat_id ) && 1 === preg_match( '/^[A-Za-z0-9-]{16,64}$/', $chat_id ) ) {
			// The widget's random id for this chat, hashed so the provider never sees the visitor's own value.
			$context['conversation'] = 'web-' . substr( hash_hmac( 'sha256', $chat_id, wp_salt( 'auth' ) ), 0, 32 );
		}
		try {
			$reply = trim( $this->plugin->brain()->reply( $messages, $context ) );
		} catch ( \Throwable $e ) {
			$reply = '';
		}
		$lead_split = Lead::extract( $reply );
		$reply      = $lead_split['text'];
		$cart_split = ShopCatalog::extractCart( $reply );
		$reply      = $cart_split['text'];
		$sent       = false;
		$split      = \DoormanAi\Core\VisitorRequest::extract( $reply );
		$reply      = $split['text'];
		if ( null !== $split['request'] && $this->plugin->setting( 'requests_enabled' ) ) {
			$sent = ( new VisitorRequests( $this->plugin ) )->submit( $split['request'] );
			if ( ! $sent ) {
				$reply = __( 'Sorry, I couldn\'t pass that on just now. Please try again tomorrow, or use the site\'s contact page.', 'doorman-ai' );
			} elseif ( '' === $reply ) {
				$reply = __( 'Thanks, I\'ve passed your request on. You\'ll hear back directly.', 'doorman-ai' );
			}
		} elseif ( $split['marker'] && $this->plugin->setting( 'requests_enabled' ) ) {
			// The assistant wrote a request it got wrong, so whatever it told the visitor isn't true.
			$reply = __( 'Sorry, I couldn\'t pass that on yet. Please send your name and an email address or phone number where the site can reach you.', 'doorman-ai' );
		}
		$lead_sent = false;
		$lead_cap  = $this->plugin->capabilities()->get( 'lead-capture' );
		if ( $lead_cap instanceof LeadCapture && $lead_cap->enabled() ) {
			if ( null !== $lead_split['lead'] ) {
				$lead = $lead_split['lead'];
				if ( '' === $lead['page'] ) {
					$lead['page'] = (string) $context['page'];
				}
				$lead['channel'] = 'web';
				$result          = $lead_cap->submit( $lead );
				if ( 'ok' === $result ) {
					$lead_sent = true;
					if ( '' === $reply ) {
						$reply = __( 'Thanks, I\'ve passed that on. The team will follow up by email.', 'doorman-ai' );
					}
				} elseif ( 'limit' === $result ) {
					$reply = __( 'Sorry, I couldn\'t pass that on just now. Please try again tomorrow, or use the site\'s contact page.', 'doorman-ai' );
				} else {
					$reply = __( 'Sorry, I couldn\'t pass that on yet. Please send your name and an email address where the site can reach you.', 'doorman-ai' );
				}
			} elseif ( $lead_split['marker'] ) {
				$reply = __( 'Sorry, I couldn\'t pass that on yet. Please send your name and an email address where the site can reach you.', 'doorman-ai' );
			} elseif ( $lead_cap->captured() ) {
				$lead_sent = true;
			}
		}
		$shop = $this->plugin->capabilities()->get( 'woocommerce' );
		if ( $shop instanceof WooShop && $shop->enabled() ) {
			foreach ( $cart_split['items'] as $item ) {
				$action = $shop->actionFor( $item );
				if ( null !== $action ) {
					$actions->add( $action );
				}
			}
		}
		if ( '' === $reply ) {
			// The widget shows this but leaves it out of the conversation it sends back.
			return $this->ok(
				array(
					'reply'       => $this->plugin->unavailable(),
					'unavailable' => true,
				)
			);
		}
		$body = array( 'reply' => $reply );
		if ( $sent ) {
			$body['request'] = true;
		}
		if ( $lead_sent ) {
			$body['lead'] = true;
		}
		if ( $actions->all() ) {
			$body['actions'] = $actions->all();
		}
		return $this->ok( $body );
	}

	/** Gives the widget a short-lived token so the browser can open its own connection to the voice API. */
	public function voiceSession( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->plugin->voiceReady() ) {
			return $this->fail( 404, 'Voice is turned off.' );
		}
		if ( ! $this->sameSite( $request ) ) {
			return $this->fail( 403, 'This endpoint is for this website\'s own widget.' );
		}
		$limits = $this->plugin->limits();
		if ( ! $limits->allow( 'voice_' . Limits::visitor(), 4, 10 * MINUTE_IN_SECONDS )
			|| ! $limits->allow( 'voice_' . gmdate( 'Ymd' ), (int) $this->plugin->setting( 'daily_voice' ), DAY_IN_SECONDS ) ) {
			return $this->fail( 429, __( 'Voice isn\'t available right now. Please use the chat instead.', 'doorman-ai' ) );
		}
		$health = $this->plugin->health();
		$token  = $health->voiceToken();
		if ( null === $token ) {
			return $this->fail(
				502,
				$health->broken()
					? __( 'Sorry, the assistant is unavailable right now. Please try again later.', 'doorman-ai' )
					: __( 'Voice isn\'t available right now. Please use the chat instead.', 'doorman-ai' )
			);
		}
		$tools = array_merge(
			array(
				array(
					'type'        => 'function',
					'name'        => 'search_site',
					'description' => 'Search this website\'s pages, posts, and products. Returns the best matching pages with their text.',
					'parameters'  => array(
						'type'       => 'object',
						'properties' => array(
							'query' => array(
								'type'        => 'string',
								'description' => 'A few keywords',
							),
						),
						'required'   => array( 'query' ),
					),
				),
			),
			$this->plugin->capabilities()->voiceSchema( array( 'channel' => 'voice' ) )
		);
		$instructions = $this->plugin->chatBrain()->system( array( 'channel' => 'voice' ) )
			. "\n\nUse the search_site tool to look up anything the site information above doesn't answer.";
		$greeting = trim( (string) $this->plugin->setting( 'greeting' ) );
		if ( '' === $greeting ) {
			/* translators: %s: site name */
			$greeting = sprintf( __( 'Hi! How can I help you with %s?', 'doorman-ai' ), $this->plugin->siteName() );
		}
		return $this->ok(
			Voice::clientConfig(
				array(
					'provider'        => $this->plugin->voiceProvider(),
					'token'           => $token,
					'max_minutes'     => (int) $this->plugin->setting( 'voice_minutes' ),
					'chat_host'       => (string) wp_parse_url( (string) $this->plugin->setting( 'base_url' ), PHP_URL_HOST ),
					'voice_model'     => (string) $this->plugin->setting( 'voice_model' ),
					'voice_name'      => (string) $this->plugin->setting( 'voice_name' ),
					'instructions'    => $instructions,
					'tools'           => $tools,
					'region'          => (string) $this->plugin->setting( 'deepgram_region' ),
					'listen_model'    => (string) $this->plugin->setting( 'deepgram_listen_model' ),
					'think_provider'  => (string) $this->plugin->setting( 'deepgram_think_provider' ),
					'think_model'     => (string) $this->plugin->setting( 'deepgram_think_model' ),
					'speak_model'     => (string) $this->plugin->setting( 'deepgram_speak_model' ),
					'think_endpoint'  => (string) $this->plugin->setting( 'deepgram_think_endpoint' ),
					'chat_api_key'    => (string) $this->plugin->setting( 'api_key' ),
					'greeting'        => $greeting,
				)
			)
		);
	}

	/** Runs one capability tool for the voice agent (and for any widget that calls a tool directly). */
	public function tool( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->plugin->setting( 'chat_enabled' ) && ! $this->plugin->voiceReady() ) {
			return $this->fail( 404, 'The assistant is turned off.' );
		}
		if ( ! $this->browserOrigin( $request ) ) {
			return $this->fail( 403, 'This endpoint is for this website\'s own widget.' );
		}
		if ( ! $this->plugin->limits()->allow( 'tool_' . Limits::visitor(), 40, 10 * MINUTE_IN_SECONDS ) ) {
			return $this->fail( 429, 'Too many requests.' );
		}
		$channel = (string) $request->get_param( 'channel' );
		if ( ! in_array( $channel, array( 'web', 'voice' ), true ) ) {
			$channel = 'web';
		}
		$raw  = $request->get_param( 'arguments' );
		$args = ToolRunner::arguments( is_string( $raw ) ? $raw : (string) wp_json_encode( $raw ) );
		$name = (string) $request->get_param( 'name' );
		$context = array(
			'channel' => $channel,
			'page'    => Lead::page( is_string( $request->get_param( 'page' ) ) ? (string) $request->get_param( 'page' ) : '' ),
		);
		$actions = new ActionList();
		$result  = ToolRunner::call( $this->plugin->capabilities()->tools( $context ), $name, is_array( $args ) ? $args : array(), $context, $actions );
		if ( null === $result ) {
			return $this->fail( 404, 'Unknown tool.' );
		}
		if ( $actions->all() ) {
			$result['action'] = $actions->all()[0];
		}
		return $this->ok( $result );
	}

	/** Site search for the voice agent's tool. It returns only public content. */
	public function search( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->plugin->voiceReady() ) {
			return $this->fail( 404, 'Voice is turned off.' );
		}
		if ( ! $this->sameSite( $request ) ) {
			return $this->fail( 403, 'This endpoint is for this website\'s own widget.' );
		}
		if ( ! $this->plugin->limits()->allow( 'search_' . Limits::visitor(), 40, 10 * MINUTE_IN_SECONDS ) ) {
			return $this->fail( 429, 'Too many searches.' );
		}
		$query = mb_substr( trim( (string) $request->get_param( 'q' ) ), 0, 200 );
		return $this->ok( array( 'pages' => '' === $query ? array() : $this->plugin->knowledge()->search( $query, 3 ) ) );
	}

	/** A browser on this site. A cross-site fetch sends a different Origin and is refused. An empty Origin is refused too. */
	private function browserOrigin( \WP_REST_Request $request ): bool {
		$origin = (string) $request->get_header( 'origin' );
		return '' !== $origin && wp_parse_url( $origin, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/** True when the request comes from a page on this site. A cross-site fetch sends Origin; a missing Origin is this site. */
	private function sameSite( \WP_REST_Request $request ): bool {
		$origin = (string) $request->get_header( 'origin' );
		return '' === $origin || wp_parse_url( $origin, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/** @param array<string,mixed> $body */
	private function ok( array $body ): \WP_REST_Response {
		$response = new \WP_REST_Response( $body, 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private function fail( int $status, string $message ): \WP_REST_Response {
		$response = new \WP_REST_Response( array( 'message' => $message ), $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
