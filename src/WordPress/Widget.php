<?php
/**
 * The chat and voice widget on the public site.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

final class Widget {

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue(): void {
		$chat  = (bool) $this->plugin->setting( 'chat_enabled' );
		$voice = $this->plugin->voiceReady() && is_ssl();
		if ( ! $chat && ! $voice ) {
			return;
		}
		if ( ! apply_filters( 'doorman_ai_show_widget', true ) ) {
			return;
		}
		$base = plugin_dir_url( DOORMAN_AI_FILE ) . 'assets/';
		wp_enqueue_script( 'doorman-ai-widget', $base . 'widget.js', array(), DOORMAN_AI_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );

		$name     = trim( (string) $this->plugin->setting( 'assistant_name' ) );
		$greeting = trim( (string) $this->plugin->setting( 'greeting' ) );
		// The saved place, unless a theme moves it on this page. Unknown values stay bottom-right.
		$position = Plugin::widgetPosition( (string) $this->plugin->setting( 'widget_position' ) );
		$position = Plugin::widgetPosition( (string) apply_filters( 'doorman_ai_widget_position', $position ) );
		$config = array(
					'rest'     => esc_url_raw( rest_url( Plugin::NAMESPACE . '/' ) ),
					'worklet'  => $base . 'mic-worklet.js?ver=' . DOORMAN_AI_VERSION,
					'chat'     => $chat,
					'voice'    => $voice,
					'position' => $position,
					'askLinkText' => (bool) $this->plugin->setting( 'ask_link_text' ),
					'color'    => sanitize_hex_color( (string) $this->plugin->setting( 'color' ) ) ?: '#1f2937',
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'text'     => array(
						/* translators: %s: site name */
						'title'      => '' !== $name ? $name : sprintf( __( '%s assistant', 'doorman-ai' ), $this->plugin->siteName() ),
						'subtitle'   => __( 'AI assistant. Answers may contain mistakes.', 'doorman-ai' ),
						/* translators: %s: site name */
						'greeting'   => '' !== $greeting ? $greeting : sprintf( __( 'Hi! Ask me anything about %s.', 'doorman-ai' ), $this->plugin->siteName() ),
						'open'       => __( 'Open the assistant', 'doorman-ai' ),
						'close'      => __( 'Close', 'doorman-ai' ),
						'input'      => __( 'Type your question', 'doorman-ai' ),
						'send'       => __( 'Send', 'doorman-ai' ),
						'talk'       => __( 'Talk', 'doorman-ai' ),
						'stop'       => __( 'End call', 'doorman-ai' ),
						'connecting' => __( 'Connecting…', 'doorman-ai' ),
						'listening'  => __( 'Listening. Go ahead.', 'doorman-ai' ),
						'mic'        => __( 'Allow the microphone to talk with the assistant.', 'doorman-ai' ),
						'mute'       => __( 'Mute', 'doorman-ai' ),
						'unmute'     => __( 'Unmute', 'doorman-ai' ),
						'error'      => __( 'Something went wrong. Please try again.', 'doorman-ai' ),
						'ended'      => __( 'Call ended.', 'doorman-ai' ),
						'sent'       => __( 'Request sent.', 'doorman-ai' ),
						'lead'       => __( 'Passed on to the team.', 'doorman-ai' ),
						'addToCart'  => __( 'Add to cart', 'doorman-ai' ),
						'added'      => __( 'Added to your cart.', 'doorman-ai' ),
					),
		);
		$config = array_replace_recursive( $config, $this->plugin->capabilities()->widget() );
		wp_add_inline_script(
			'doorman-ai-widget',
			'window.DoormanAi = ' . wp_json_encode( $config ) . ';',
			'before'
		);
	}
}
