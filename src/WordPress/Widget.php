<?php
/**
 * The chat and voice widget on the public site.
 *
 * @package OpenConcierge
 */

declare(strict_types=1);

namespace OpenConcierge\WordPress;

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
		if ( ! apply_filters( 'open_concierge_show_widget', true ) ) {
			return;
		}
		$base = plugin_dir_url( OPEN_CONCIERGE_FILE ) . 'assets/';
		wp_enqueue_script( 'open-concierge-widget', $base . 'widget.js', array(), OPEN_CONCIERGE_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );

		$name     = trim( (string) $this->plugin->setting( 'assistant_name' ) );
		$greeting = trim( (string) $this->plugin->setting( 'greeting' ) );
		wp_add_inline_script(
			'open-concierge-widget',
			'window.OpenConcierge = ' . wp_json_encode(
				array(
					'rest'    => esc_url_raw( rest_url( Plugin::NAMESPACE . '/' ) ),
					'worklet' => $base . 'mic-worklet.js?ver=' . OPEN_CONCIERGE_VERSION,
					'chat'    => $chat,
					'voice'   => $voice,
					'color'   => sanitize_hex_color( (string) $this->plugin->setting( 'color' ) ) ?: '#1f2937',
					'text'    => array(
						/* translators: %s: site name */
						'title'      => '' !== $name ? $name : sprintf( __( '%s assistant', 'open-concierge' ), $this->plugin->siteName() ),
						'subtitle'   => __( 'AI assistant. Answers may contain mistakes.', 'open-concierge' ),
						/* translators: %s: site name */
						'greeting'   => '' !== $greeting ? $greeting : sprintf( __( 'Hi! Ask me anything about %s.', 'open-concierge' ), $this->plugin->siteName() ),
						'open'       => __( 'Open the assistant', 'open-concierge' ),
						'close'      => __( 'Close', 'open-concierge' ),
						'input'      => __( 'Type your question', 'open-concierge' ),
						'send'       => __( 'Send', 'open-concierge' ),
						'talk'       => __( 'Talk', 'open-concierge' ),
						'stop'       => __( 'End call', 'open-concierge' ),
						'connecting' => __( 'Connecting…', 'open-concierge' ),
						'listening'  => __( 'Listening. Go ahead.', 'open-concierge' ),
						'mic'        => __( 'Allow the microphone to talk with the assistant.', 'open-concierge' ),
						'error'      => __( 'Something went wrong. Please try again.', 'open-concierge' ),
						'ended'      => __( 'Call ended.', 'open-concierge' ),
					),
				)
			) . ';',
			'before'
		);
	}
}
