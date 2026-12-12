<?php
/**
 * Settings → Doorman.ai: a status checklist, tabbed settings, and a log of agent conversations.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\Capability;
use DoormanAi\Core\ProviderCatalog;
use DoormanAi\Core\Voice;

final class Admin {

	private const PAGE = 'doorman-ai';

	/** @var array<int,string> */
	public const TAB_IDS = array( 'assistant', 'chat', 'requests', 'alerts' );

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'init' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DOORMAN_AI_FILE ), array( $this, 'links' ) );
		add_filter( 'wp_redirect', array( $this, 'preserveTab' ) );
	}

	public function menu(): void {
		add_options_page( 'Doorman.ai', 'Doorman.ai', 'manage_options', self::PAGE, array( $this, 'page' ) );
	}

	/** @param array<int,string> $links */
	public function links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'doorman-ai' ) . '</a>' );
		return $links;
	}

	public function init(): void {
		register_setting(
			self::PAGE,
			Plugin::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
				'capability'        => 'manage_options',
				'show_in_rest'      => false,
			)
		);
		// Straight to the settings page after activation, so the key is the next click.
		if ( get_transient( 'doorman_ai_activated' ) && current_user_can( 'manage_options' ) && ! isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			delete_transient( 'doorman_ai_activated' );
			wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
			exit;
		}
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$old   = array_merge( Plugin::defaults(), (array) get_option( Plugin::OPTION, array() ) );
		$out   = $old;

		$key = isset( $input['api_key'] ) ? trim( sanitize_text_field( (string) $input['api_key'] ) ) : '';
		if ( '' !== $key && ! str_contains( $key, '•' ) ) {
			$out['api_key'] = $key; // An empty or masked field keeps the saved key.
		}
		if ( ! empty( $input['forget_key'] ) ) {
			$out['api_key'] = '';
		}
		$deepgram = isset( $input['deepgram_api_key'] ) ? trim( sanitize_text_field( (string) $input['deepgram_api_key'] ) ) : '';
		if ( '' !== $deepgram && ! str_contains( $deepgram, '•' ) ) {
			$out['deepgram_api_key'] = $deepgram; // An empty or masked field keeps the saved key.
		}
		if ( ! empty( $input['forget_deepgram_key'] ) ) {
			$out['deepgram_api_key'] = '';
		}
		if ( isset( $input['voice_provider'] ) ) {
			$out['voice_provider'] = Voice::provider( sanitize_text_field( (string) $input['voice_provider'] ) );
		}
		$base = isset( $input['base_url'] ) ? esc_url_raw( trim( (string) $input['base_url'] ), array( 'https' ) ) : '';
		$out['base_url'] = '' !== $base ? untrailingslashit( $base ) : Plugin::defaults()['base_url'];
		foreach ( array( 'model', 'voice_model', 'voice_name' ) as $field ) {
			$this->assignChoice( $input, $out, $field, (string) Plugin::defaults()[ $field ], false, false, 0 );
		}
		$this->applyChatProvider( $input, $old, $out );
		$this->assignChoice( $input, $out, 'assistant_name', '', false, true, 0 );
		foreach ( array( 'deepgram_listen_model', 'deepgram_think_model', 'deepgram_speak_model' ) as $field ) {
			$this->assignChoice( $input, $out, $field, (string) Plugin::defaults()[ $field ], true, false, 120 );
		}
		if ( isset( $input['deepgram_think_provider'] ) ) {
			$out['deepgram_think_provider'] = Voice::thinkProvider( sanitize_text_field( (string) $input['deepgram_think_provider'] ) );
		}
		if ( isset( $input['deepgram_region'] ) ) {
			$out['deepgram_region'] = Voice::region( sanitize_text_field( (string) $input['deepgram_region'] ) );
		}
		if ( isset( $input['deepgram_think_endpoint'] ) ) {
			$endpoint = esc_url_raw( trim( (string) $input['deepgram_think_endpoint'] ), array( 'https' ) );
			$out['deepgram_think_endpoint'] = Voice::httpsUrl( is_string( $endpoint ) ? $endpoint : '' );
		}
		$out['requests_email'] = sanitize_email( (string) ( $input['requests_email'] ?? '' ) );
		$out['alerts_email']   = sanitize_email( (string) ( $input['alerts_email'] ?? '' ) );
		foreach ( array( 'greeting', 'instructions', 'description', 'no_person', 'blocked_agents', 'requests_ask' ) as $field ) {
			$out[ $field ] = isset( $input[ $field ] ) ? mb_substr( sanitize_textarea_field( (string) $input[ $field ] ), 0, 4000 ) : '';
		}
		foreach ( array( 'agents_enabled', 'signin_enabled', 'chat_enabled', 'voice_enabled', 'ask_link_text', 'requests_enabled', 'alerts_enabled', 'alerts_all_admins' ) as $field ) {
			$out[ $field ] = empty( $input[ $field ] ) ? 0 : 1;
		}
		$out['color']         = sanitize_hex_color( (string) ( $input['color'] ?? '' ) ) ?: Plugin::defaults()['color'];
		$position               = isset( $input['widget_position'] ) ? (string) $input['widget_position'] : (string) ( $old['widget_position'] ?? '' );
		$out['widget_position'] = Plugin::widgetPosition( sanitize_text_field( $position ) );
		$out['daily_replies'] = max( 0, min( 100000, (int) ( $input['daily_replies'] ?? 500 ) ) );
		$out['daily_voice']   = max( 0, min( 10000, (int) ( $input['daily_voice'] ?? 40 ) ) );
		$out['voice_minutes'] = max( 1, min( 25, (int) ( $input['voice_minutes'] ?? 5 ) ) );
		$out['max_reply_tokens'] = max( 0, min( 16000, (int) ( $input['max_reply_tokens'] ?? 1500 ) ) );
		$previous                 = is_array( $old['capabilities'] ?? null ) ? $old['capabilities'] : array();
		$posted                   = is_array( $input['capabilities'] ?? null ) ? $input['capabilities'] : null;
		$out['capabilities']      = null === $posted ? $previous : $this->plugin->capabilities()->sanitize( $posted, $previous );

		delete_transient( 'dai_overview' );
		delete_transient( 'doorman_ai_provider_check' );
		delete_transient( 'doorman_ai_voice_check' );
		return $out;
	}

	/**
	 * Keeps the open tab in the URL after Save Changes. options.php has already checked the nonce.
	 */
	public function preserveTab( string $location ): string {
		if ( ! str_contains( $location, 'page=' . self::PAGE ) ) {
			return $location;
		}
		$raw = $_POST['doorman_ai_tab'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw = is_string( $raw ) ? sanitize_key( wp_unslash( $raw ) ) : '';
		if ( ! in_array( $raw, self::TAB_IDS, true ) ) {
			return $location;
		}
		return add_query_arg( 'tab', $raw, $location );
	}

	/**
	 * Applies a Chat provider choice when the browser did not rewrite the address and model.
	 * xAI and OpenAI fill their preset address and default model. A custom address typed in the
	 * same save, and a model typed under Custom…, are left as entered. The choice is not stored.
	 *
	 * @param array<string,mixed> $input
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $out
	 */
	private function applyChatProvider( array $input, array $old, array &$out ): void {
		if ( ! isset( $input['chat_provider'] ) ) {
			return;
		}
		$chosen = sanitize_key( (string) $input['chat_provider'] );
		if ( ProviderCatalog::CHAT_CUSTOM === $chosen || ! isset( ProviderCatalog::chatProviders()[ $chosen ] ) ) {
			return;
		}
		$spec        = ProviderCatalog::chatProviders()[ $chosen ];
		$posted_base = ProviderCatalog::normalizeBaseUrl( (string) $out['base_url'] );
		$old_base    = ProviderCatalog::normalizeBaseUrl( (string) ( $old['base_url'] ?? '' ) );
		$typed_address = '' !== $posted_base
			&& $posted_base !== $old_base
			&& ProviderCatalog::CHAT_CUSTOM === ProviderCatalog::chatProviderId( (string) $out['base_url'] );
		if ( $typed_address ) {
			return;
		}
		$out['base_url'] = $spec['base_url'];
		$typed_model     = isset( $input['model_choice'] )
			&& ProviderCatalog::CUSTOM === $this->cleanSetting( (string) $input['model_choice'], 0 )
			&& '' !== (string) $out['model'];
		if ( ! $typed_model && ! array_key_exists( (string) $out['model'], $spec['models'] ) ) {
			$out['model'] = $spec['default_model'];
		}
	}

	/**
	 * A posted preset, its Custom text, or the legacy plain field.
	 * Missing deepgram fields keep the saved value. Other missing fields use the default,
	 * and an empty assistant name stays empty, matching the previous text inputs.
	 *
	 * @param array<string,mixed> $input
	 * @param array<string,mixed> $out
	 */
	private function assignChoice( array $input, array &$out, string $field, string $fallback, bool $keepWhenMissing, bool $allowEmpty, int $max ): void {
		$resolved = ProviderCatalog::resolvePosted(
			$this->postedString( $input, $field . '_choice', $max ),
			$this->postedString( $input, $field . '_custom', $max ),
			$this->postedString( $input, $field, $max ),
			$fallback,
			$allowEmpty
		);
		if ( null === $resolved ) {
			if ( ! $keepWhenMissing ) {
				$out[ $field ] = $allowEmpty ? '' : $fallback;
			}
			return;
		}
		$out[ $field ] = $resolved;
	}

	/** @param array<string,mixed> $input */
	private function postedString( array $input, string $key, int $max ): ?string {
		if ( ! array_key_exists( $key, $input ) ) {
			return null;
		}
		$value = $input[ $key ];
		return $this->cleanSetting( is_scalar( $value ) ? (string) $value : '', $max );
	}

	private function cleanSetting( string $value, int $max ): string {
		$value = sanitize_text_field( $value );
		return $max > 0 ? mb_substr( $value, 0, $max ) : $value;
	}

	private function requestedTab(): string {
		$raw = $_GET['tab'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = is_string( $raw ) ? sanitize_key( wp_unslash( $raw ) ) : '';
		return in_array( $tab, self::TAB_IDS, true ) ? $tab : 'assistant';
	}

	private function tabLabel( string $id ): string {
		return match ( $id ) {
			'assistant' => __( 'Assistant & Widget', 'doorman-ai' ),
			'chat'      => __( 'Chat & Voice', 'doorman-ai' ),
			'requests'  => __( 'Requests & Agents', 'doorman-ai' ),
			'alerts'    => __( 'Alerts & Limits', 'doorman-ai' ),
			default     => $id,
		};
	}

	/** @return array{before:string,after:string} */
	private function keyCopy( string $provider ): array {
		if ( ProviderCatalog::CHAT_OPENAI === $provider ) {
			return array(
				'before' => __( 'An OpenAI key from ', 'doorman-ai' ),
				'after'  => __( '. It powers chat.', 'doorman-ai' ),
			);
		}
		if ( ProviderCatalog::CHAT_CUSTOM === $provider ) {
			return array(
				'before' => __( 'A key for the OpenAI-compatible API at the address under Advanced.', 'doorman-ai' ),
				'after'  => '',
			);
		}
		return array(
			'before' => __( 'An xAI key from ', 'doorman-ai' ),
			'after'  => __( '. It powers chat. When Voice provider is xAI, it powers voice too.', 'doorman-ai' ),
		);
	}

	/** @return array<string,mixed> */
	private function scriptCatalog(): array {
		$catalog = ProviderCatalog::clientCatalog();
		foreach ( array_keys( $catalog['chat'] ) as $id ) {
			$copy                                  = $this->keyCopy( (string) $id );
			$catalog['chat'][ $id ]['keyBefore']   = $copy['before'];
			$catalog['chat'][ $id ]['keyAfter']    = $copy['after'];
		}
		$catalog['customLabel'] = __( 'Custom…', 'doorman-ai' );
		$catalog['storedNote']  = __( 'It is stored in this site\'s database.', 'doorman-ai' );
		return $catalog;
	}

	private function settingsForm(): void {
		$p          = $this->plugin;
		$base       = (string) $p->setting( 'base_url' );
		$chat_id    = ProviderCatalog::chatProviderId( $base );
		$chat_on    = (bool) $p->setting( 'chat_enabled' );
		$voice_on   = (bool) $p->setting( 'voice_enabled' );
		$voice_id   = $p->voiceProvider();
		$think_id   = Voice::thinkProvider( (string) $p->setting( 'deepgram_think_provider' ) );
		$tab        = $this->requestedTab();
		$chat_class = 'doorman-chat' . ( $chat_on ? '' : ' is-off' );
		$voice_class = 'doorman-voice' . ( $voice_on ? '' : ' is-off' ) . ( Voice::PROVIDER_DEEPGRAM === $voice_id ? ' is-deepgram' : ' is-xai' );
		$name       = Plugin::OPTION;
		$this->tabBoot();
		echo '<form method="post" action="options.php">';
		settings_fields( self::PAGE );
		echo '<input type="hidden" name="doorman_ai_tab" id="doorman-ai-tab-input" value="' . esc_attr( $tab ) . '">';
		echo '<nav class="nav-tab-wrapper" id="doorman-ai-tabs" aria-label="' . esc_attr__( 'Doorman.ai settings', 'doorman-ai' ) . '">';
		foreach ( self::TAB_IDS as $id ) {
			$class = 'nav-tab' . ( $id === $tab ? ' nav-tab-active' : '' );
			echo '<a href="#' . esc_attr( $id ) . '" class="' . esc_attr( $class ) . '" data-tab="' . esc_attr( $id ) . '">' . esc_html( $this->tabLabel( $id ) ) . '</a>';
		}
		echo '</nav>';
		echo '<script>(function(){var id=document.documentElement.getAttribute("data-doorman-tab");if(!id){return;}document.querySelectorAll("#doorman-ai-tabs .nav-tab").forEach(function(link){var on=link.getAttribute("data-tab")===id;link.classList.toggle("nav-tab-active",on);});var input=document.getElementById("doorman-ai-tab-input");if(input){input.value=id;}})();</script>';

		echo '<div class="doorman-ai-panel doorman-ai-panel-assistant" id="doorman-panel-assistant">';
		echo '<h2>' . esc_html__( 'Assistant & Widget', 'doorman-ai' ) . '</h2>';
		echo '<table class="form-table" role="presentation">';
		$this->text( 'assistant_name', __( 'Assistant name', 'doorman-ai' ), __( 'Optional. Shown in the widget and to personal agents.', 'doorman-ai' ) );
		$this->text( 'greeting', __( 'Greeting', 'doorman-ai' ), __( 'Optional first message in the widget. Deepgram also speaks it at the start of a voice call.', 'doorman-ai' ) );
		$this->textarea( 'instructions', __( 'Instructions', 'doorman-ai' ), __( 'Optional. Tone, opening hours, what to recommend, what never to say. The assistant already answers from your pages, posts, and products.', 'doorman-ai' ) );
		echo '<tr><th scope="row"><label for="fd-color">' . esc_html__( 'Color', 'doorman-ai' ) . '</label></th><td><input id="fd-color" type="color" name="' . esc_attr( $name ) . '[color]" value="' . esc_attr( (string) $p->setting( 'color' ) ) . '"></td></tr>';
		$this->select(
			'widget_position',
			__( 'Widget position', 'doorman-ai' ),
			array(
				'bottom-right'  => __( 'Bottom right', 'doorman-ai' ),
				'bottom-left'   => __( 'Bottom left', 'doorman-ai' ),
				'bottom-center' => __( 'Bottom center', 'doorman-ai' ),
				'middle-right'  => __( 'Middle right', 'doorman-ai' ),
				'middle-left'   => __( 'Middle left', 'doorman-ai' ),
			),
			__( 'Move it away from other chat bubbles, such as WhatsApp or live chat.', 'doorman-ai' )
		);
		$this->checkbox( 'ask_link_text', __( 'Chat links', 'doorman-ai' ), __( 'When a #doorman-chat link has no question of its own, send its text as the visitor\'s first question. To give a link its own question, end it with #doorman-chat= and the question.', 'doorman-ai' ) );
		echo '</table></div>';

		echo '<div class="doorman-ai-panel doorman-ai-panel-chat" id="doorman-panel-chat">';
		echo '<h2>' . esc_html__( 'Chat & Voice', 'doorman-ai' ) . '</h2>';
		echo '<h3>' . esc_html__( 'Text Chat', 'doorman-ai' ) . '</h3>';
		echo '<div class="' . esc_attr( $chat_class ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->checkbox( 'chat_enabled', __( 'Enable chat', 'doorman-ai' ), __( 'Show the chat assistant to visitors', 'doorman-ai' ) );
		echo '</tbody><tbody class="doorman-chat-config">';
		echo '<tr><th scope="row"><label for="fd-chat_provider">' . esc_html__( 'Chat provider', 'doorman-ai' ) . '</label></th><td>';
		echo '<select id="fd-chat_provider" name="' . esc_attr( $name ) . '[chat_provider]">';
		foreach ( ProviderCatalog::chatProviders() as $id => $provider ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $chat_id, $id, false ) . '>' . esc_html( $this->chatProviderLabel( $id ) ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Fills the chat model and the API address. xAI defaults to grok-4.7 at https://api.x.ai/v1. OpenAI defaults to gpt-5.5 at https://api.openai.com/v1. Custom keeps any OpenAI-compatible address.', 'doorman-ai' ) . '</p>';
		echo '</td></tr>';
		$this->chatKey( $chat_id );
		$this->preset(
			'model',
			__( 'Chat model', 'doorman-ai' ),
			ProviderCatalog::chatModels( $chat_id ),
			__( 'Documented models for the selected provider. Custom keeps any other model id.', 'doorman-ai' )
		);
		echo '</tbody></table>';
		$advanced_open = ProviderCatalog::CHAT_CUSTOM === $chat_id ? ' open' : '';
		echo '<details id="fd-chat-advanced" class="doorman-advanced doorman-chat-config"' . $advanced_open . '>';
		echo '<summary>' . esc_html__( 'Advanced', 'doorman-ai' ) . '</summary>';
		echo '<table class="form-table" role="presentation">';
		$this->text( 'base_url', __( 'API address', 'doorman-ai' ), __( 'Filled in for xAI and OpenAI. For a custom provider, paste the OpenAI-style base URL. xAI voice needs https://api.x.ai/v1. HTTPS only. An empty address is saved as the xAI default.', 'doorman-ai' ) );
		echo '</table></details></div>';

		echo '<h3>' . esc_html__( 'Voice Calls', 'doorman-ai' ) . '</h3>';
		echo '<div class="' . esc_attr( $voice_class ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->checkbox( 'voice_enabled', __( 'Enable voice', 'doorman-ai' ), __( 'Let visitors talk to the assistant', 'doorman-ai' ) );
		echo '</tbody><tbody class="doorman-voice-config">';
		$this->select(
			'voice_provider',
			__( 'Voice provider', 'doorman-ai' ),
			array(
				'xai'      => __( 'xAI', 'doorman-ai' ),
				'deepgram' => __( 'Deepgram', 'doorman-ai' ),
			),
			__( 'xAI uses the API key and address from Text Chat. Deepgram uses its own key. Chat stays on the provider above either way.', 'doorman-ai' )
		);
		$xai_base_ok = ProviderCatalog::CHAT_XAI === ProviderCatalog::chatProviderId( $base );
		echo '<tr' . $this->voiceAttr( 'xai' ) . '><th scope="row">' . esc_html__( 'xAI voice', 'doorman-ai' ) . '</th><td>';
		echo '<p class="description">' . esc_html__( 'Uses the xAI API key and address from Text Chat above.', 'doorman-ai' ) . '</p>';
		echo '<p id="fd-xai-base-warning" class="doorman-xai-warning"' . ( $xai_base_ok ? ' hidden' : '' ) . '>' . esc_html__( 'xAI voice calls need the Text Chat API address to be https://api.x.ai/v1. The address above is different, so voice will not connect until Text Chat points at xAI.', 'doorman-ai' ) . '</p>';
		echo '</td></tr>';
		$this->preset(
			'voice_name',
			__( 'Voice', 'doorman-ai' ),
			ProviderCatalog::xaiVoices(),
			__( 'Documented xAI voices. eve is the default.', 'doorman-ai' ),
			'xai'
		);
		$this->preset(
			'voice_model',
			__( 'Voice model', 'doorman-ai' ),
			ProviderCatalog::xaiVoiceModels(),
			__( 'grok-voice-latest is the default and tracks the current voice model.', 'doorman-ai' ),
			'xai'
		);
		$this->deepgramKey();
		$this->preset(
			'deepgram_listen_model',
			__( 'Speech model', 'doorman-ai' ),
			ProviderCatalog::listenModels(),
			__( 'Deepgram speech-to-text. nova-3 is the default. flux-general-en uses the v2 API.', 'doorman-ai' ),
			'deepgram'
		);
		$this->select(
			'deepgram_think_provider',
			__( 'Think provider', 'doorman-ai' ),
			array(
				'open_ai'   => __( 'OpenAI (Deepgram-managed)', 'doorman-ai' ),
				'anthropic' => __( 'Anthropic (Deepgram-managed)', 'doorman-ai' ),
				'google'    => __( 'Google (Deepgram-managed)', 'doorman-ai' ),
				'groq'      => __( 'Groq (Deepgram-managed)', 'doorman-ai' ),
				'nvidia'    => __( 'NVIDIA (Deepgram-managed)', 'doorman-ai' ),
				'deepgram'  => __( 'Deepgram', 'doorman-ai' ),
			),
			__( 'Who answers during the call. Changing this selects that provider\'s recommended model. Managed providers are billed to your Deepgram account.', 'doorman-ai' ),
			'deepgram'
		);
		$this->preset(
			'deepgram_think_model',
			__( 'Think model', 'doorman-ai' ),
			ProviderCatalog::thinkModels( $think_id ),
			__( 'Documented models for the think provider. The default for OpenAI is gpt-4o-mini. Custom keeps any other model id. Deepgram\'s think-fast model requires the Model Improvement Program.', 'doorman-ai' ),
			'deepgram'
		);
		$this->preset(
			'deepgram_speak_model',
			__( 'Speak voice', 'doorman-ai' ),
			ProviderCatalog::speakVoices(),
			__( 'Documented Aura-2 and Flux voices. aura-2-thalia-en is the default. A Flux voice such as flux-kit-en uses the v2 API. Any other Deepgram voice id can be entered as Custom.', 'doorman-ai' ),
			'deepgram'
		);
		$this->select(
			'deepgram_region',
			__( 'Voice region', 'doorman-ai' ),
			array(
				''   => __( 'Global', 'doorman-ai' ),
				'us' => __( 'United States', 'doorman-ai' ),
				'eu' => __( 'European Union', 'doorman-ai' ),
				'au' => __( 'Australia', 'doorman-ai' ),
				'in' => __( 'India', 'doorman-ai' ),
			),
			__( 'Where the voice call is processed. Global is wss://agent.deepgram.com.', 'doorman-ai' ),
			'deepgram'
		);
		echo '</tbody></table>';
		$endpoint_open = '' !== trim( (string) $p->setting( 'deepgram_think_endpoint' ) ) ? ' open' : '';
		echo '<details id="fd-deepgram-advanced" class="doorman-advanced doorman-voice-config doorman-voice-only doorman-voice-only-deepgram"' . $endpoint_open . '>';
		echo '<summary>' . esc_html__( 'Advanced', 'doorman-ai' ) . '</summary>';
		echo '<table class="form-table" role="presentation">';
		$this->text( 'deepgram_think_endpoint', __( 'Custom model address', 'doorman-ai' ), __( 'Optional. Leave empty to use the managed model above. If you paste an address, Deepgram calls it without your chat API key. Use a managed model when the address needs that key. A Deepgram think provider ignores this address.', 'doorman-ai' ) );
		echo '</table></details></div></div>';

		echo '<div class="doorman-ai-panel doorman-ai-panel-requests" id="doorman-panel-requests">';
		echo '<h2>' . esc_html__( 'Requests & Agents', 'doorman-ai' ) . '</h2>';
		echo '<h3>' . esc_html__( 'Requests from visitors', 'doorman-ai' ) . '</h3>';
		echo '<table class="form-table" role="presentation">';
		$this->checkbox( 'requests_enabled', __( 'Take requests', 'doorman-ai' ), __( 'In the chat, the assistant can take a visitor\'s request, such as booking a consultation, and email it to you. It asks for their details, reads them back, and sends only once they confirm. It never books or promises anything.', 'doorman-ai' ) );
		/* translators: %s: the site's admin email address */
		$this->text( 'requests_email', __( 'Send requests to', 'doorman-ai' ), sprintf( __( 'Optional. Leave empty to use the admin email, %s. Requests are also listed below this form, in case an email doesn\'t arrive.', 'doorman-ai' ), (string) get_option( 'admin_email' ) ) );
		$this->textarea( 'requests_ask', __( 'What to ask for', 'doorman-ai' ), __( 'Optional. Besides a name and an email or phone, which the assistant always asks for. For example: what the consultation is for, in person or online, and preferred days and times.', 'doorman-ai' ), 2 );
		echo '</table>';
		echo '<h3>' . esc_html__( 'For personal AI agents', 'doorman-ai' ) . '</h3>';
		echo '<table class="form-table" role="presentation">';
		$this->checkbox( 'agents_enabled', __( 'Personal Agent Protocol', 'doorman-ai' ), __( 'Let people\'s AI agents find this site and ask its assistant questions', 'doorman-ai' ) );
		$this->checkbox( 'signin_enabled', __( 'Account sign-in', 'doorman-ai' ), \DoormanAi\WordPress\WpAccounts::shop()
			? __( 'Let visitors connect their AI agent to their account, so the assistant can look up their own orders. Read-only: agents can\'t change or place orders.', 'doorman-ai' )
			: __( 'Let visitors connect their AI agent to their account, so the assistant can answer questions about it. Read-only.', 'doorman-ai' ) );
		$this->textarea( 'description', __( 'What the assistant can help with', 'doorman-ai' ), __( 'Optional. Personal agents read this to decide whether to ask. Published in poppy.json.', 'doorman-ai' ), 2 );
		$this->textarea( 'no_person', __( 'When an agent asks for a person', 'doorman-ai' ), __( 'Optional. No live handoff yet, so the assistant says this instead. Add how to reach you and when.', 'doorman-ai' ), 2 );
		$this->textarea( 'blocked_agents', __( 'Blocked agents', 'doorman-ai' ), __( 'One host per line, such as agent.example. Requests from these personal agents are refused.', 'doorman-ai' ), 2 );
		echo '</table>';
		$this->capabilities();
		echo '</div>';

		echo '<div class="doorman-ai-panel doorman-ai-panel-alerts" id="doorman-panel-alerts">';
		echo '<h2>' . esc_html__( 'Alerts & Limits', 'doorman-ai' ) . '</h2>';
		echo '<h3>' . esc_html__( 'Alerts', 'doorman-ai' ) . '</h3>';
		echo '<table class="form-table" role="presentation">';
		$this->checkbox( 'alerts_enabled', __( 'Email alerts', 'doorman-ai' ), __( 'Email me when the assistant stops answering because of the AI provider, such as when the account runs out of credit or the key is refused, and again when it answers again. At most one email per problem every 6 hours. A notice also shows on every wp-admin screen while it lasts, and alerts are listed below this form.', 'doorman-ai' ) );
		/* translators: %s: the site's admin email address */
		$this->text( 'alerts_email', __( 'Send alerts to', 'doorman-ai' ), sprintf( __( 'Optional. Leave empty to use the admin email, %s.', 'doorman-ai' ), (string) get_option( 'admin_email' ) ) );
		$this->checkbox( 'alerts_all_admins', __( 'All administrators', 'doorman-ai' ), __( 'Also email every administrator of this site', 'doorman-ai' ) );
		echo '</table>';
		echo '<h3>' . esc_html__( 'Spending limits', 'doorman-ai' ) . '</h3>';
		echo '<table class="form-table" role="presentation">';
		$this->number( 'daily_replies', __( 'Replies per day', 'doorman-ai' ), __( 'Chat and agent replies combined. After this, the assistant says it is done for the day.', 'doorman-ai' ) );
		$this->number( 'max_reply_tokens', __( 'Longest reply (tokens)', 'doorman-ai' ), __( 'Caps what one chat or agent reply can cost. About 750 words per 1,000 tokens. 0 means no cap. With xAI, the assistant also reasons at low effort, since reasoning is billed too.', 'doorman-ai' ) );
		$this->number( 'daily_voice', __( 'Voice calls per day', 'doorman-ai' ) );
		$this->number( 'voice_minutes', __( 'Minutes per voice call', 'doorman-ai' ), __( 'The widget ends the call after this long.', 'doorman-ai' ) );
		echo '</table></div>';
		submit_button();
		echo '</form>';
	}

	private function chatProviderLabel( string $id ): string {
		return match ( $id ) {
			ProviderCatalog::CHAT_XAI    => __( 'xAI (Grok)', 'doorman-ai' ),
			ProviderCatalog::CHAT_OPENAI => __( 'OpenAI', 'doorman-ai' ),
			ProviderCatalog::CHAT_CUSTOM => __( 'Custom OpenAI-compatible', 'doorman-ai' ),
			default                      => $id,
		};
	}

	private function tabBoot(): void {
		$ids = wp_json_encode( self::TAB_IDS );
		if ( ! is_string( $ids ) ) {
			$ids = '["assistant","chat","requests","alerts"]';
		}
		echo '<style>
.doorman-ai-js .doorman-ai-panel{display:none}
html[data-doorman-tab="assistant"] .doorman-ai-panel-assistant,
html[data-doorman-tab="chat"] .doorman-ai-panel-chat,
html[data-doorman-tab="requests"] .doorman-ai-panel-requests,
html[data-doorman-tab="alerts"] .doorman-ai-panel-alerts{display:block}
.doorman-ai-js tr[data-voice-for]{display:none}
.doorman-ai-js .doorman-voice.is-xai tr[data-voice-for="xai"],
.doorman-ai-js .doorman-voice.is-deepgram tr[data-voice-for="deepgram"]{display:table-row}
.doorman-ai-js .doorman-voice-only{display:none}
.doorman-ai-js .doorman-voice.is-deepgram .doorman-voice-only-deepgram{display:block}
.doorman-ai-js .doorman-chat.is-off .doorman-chat-config,
.doorman-ai-js .doorman-voice.is-off .doorman-voice-config{display:none}
.doorman-ai-js .doorman-custom{display:none}
.doorman-ai-js tr.is-custom .doorman-custom{display:inline-block;margin-left:6px}
.doorman-ai-settings .doorman-xai-warning{color:#b32d2e;font-weight:600}
.doorman-ai-settings .nav-tab-wrapper{margin-top:1.2em}
.doorman-ai-settings details.doorman-advanced{margin:0 0 1em}
.doorman-ai-settings details.doorman-advanced summary{cursor:pointer}
</style>';
		echo '<script>';
		echo 'document.documentElement.classList.add("doorman-ai-js");';
		echo '(function(){var tabs=' . $ids . ';var hash=(location.hash||"").replace(/^#/,"");var query=new URLSearchParams(location.search).get("tab")||"";var pick=tabs.indexOf(hash)!==-1?hash:(tabs.indexOf(query)!==-1?query:"assistant");document.documentElement.setAttribute("data-doorman-tab",pick);})();';
		echo '</script>';
	}

	/** @param array<string,string> $options */
	private function preset( string $key, string $label, array $options, string $help = '', string $provider = '' ): void {
		$current = (string) $this->plugin->setting( $key );
		$match   = ProviderCatalog::match( $current, $options );
		$name    = Plugin::OPTION;
		$class   = 'doorman-preset' . ( ProviderCatalog::CUSTOM === $match['choice'] ? ' is-custom' : '' );
		echo '<tr class="' . esc_attr( $class ) . '"' . ( '' !== $provider ? $this->voiceAttr( $provider ) : '' ) . '>';
		echo '<th scope="row"><label for="fd-' . esc_attr( $key ) . '-choice">' . esc_html( $label ) . '</label></th><td>';
		echo '<select id="fd-' . esc_attr( $key ) . '-choice" name="' . esc_attr( $name . '[' . $key . '_choice]' ) . '">';
		foreach ( $options as $value => $text ) {
			$value = (string) $value;
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $match['choice'], $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '<option value="' . esc_attr( ProviderCatalog::CUSTOM ) . '"' . selected( $match['choice'], ProviderCatalog::CUSTOM, false ) . '>' . esc_html__( 'Custom…', 'doorman-ai' ) . '</option>';
		echo '</select>';
		echo '<input type="hidden" class="doorman-preset-value" name="' . esc_attr( $name . '[' . $key . ']' ) . '" value="' . esc_attr( $current ) . '">';
		echo '<input id="fd-' . esc_attr( $key ) . '-custom" type="text" class="regular-text doorman-custom" autocomplete="off" name="' . esc_attr( $name . '[' . $key . '_custom]' ) . '" value="' . esc_attr( $match['custom'] ) . '" placeholder="' . esc_attr__( 'Custom value', 'doorman-ai' ) . '">';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	private function chatKey( string $provider ): void {
		$p    = $this->plugin;
		$name = Plugin::OPTION;
		$key  = (string) $p->setting( 'api_key' );
		$copy = $this->keyCopy( $provider );
		$chat = ProviderCatalog::chatProviders()[ $provider ] ?? ProviderCatalog::chatProviders()[ ProviderCatalog::CHAT_XAI ];
		echo '<tr class="doorman-chat-config"><th scope="row"><label for="fd-key">' . esc_html__( 'API key', 'doorman-ai' ) . '</label></th><td>';
		if ( null !== Plugin::apiKeyConstant() ) {
			/* translators: %s: constant name */
			echo '<p>' . esc_html( sprintf( __( 'Set in wp-config.php with %s.', 'doorman-ai' ), Plugin::apiKeyConstant() ) ) . '</p>';
		} else {
			echo '<input id="fd-key" type="password" class="regular-text" autocomplete="off" name="' . esc_attr( $name ) . '[api_key]" value="' . esc_attr( '' !== $key ? str_repeat( '•', 12 ) . substr( $key, -4 ) : '' ) . '">';
			echo '<p class="description" id="fd-key-note"><span id="fd-key-before">' . esc_html( $copy['before'] ) . '</span>';
			$hidden = '' === $chat['console'] ? ' hidden' : '';
			echo '<a id="fd-key-console" href="' . esc_url( '' !== $chat['console'] ? $chat['console'] : 'https://console.x.ai/' ) . '" target="_blank"' . $hidden . '>' . esc_html( $chat['console_label'] ) . '</a>';
			echo '<span id="fd-key-after">' . esc_html( $copy['after'] ) . '</span> ';
			echo '<span id="fd-key-stored">' . esc_html__( 'It is stored in this site\'s database.', 'doorman-ai' ) . '</span></p>';
			if ( '' !== $key ) {
				echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '[forget_key]" value="1"> ' . esc_html__( 'Remove the saved key', 'doorman-ai' ) . '</label>';
			}
		}
		echo '</td></tr>';
	}

	private function settingsScript(): void {
		$json = wp_json_encode( $this->scriptCatalog() );
		if ( ! is_string( $json ) ) {
			return;
		}
		echo '<script>var doormanAiCatalog = ' . $json . ";\n";
		echo <<<'JS'
( function () {
	var catalog = window.doormanAiCatalog || doormanAiCatalog;
	if ( ! catalog || ! catalog.chat ) { return; }

	function normalize( url ) {
		return String( url || '' ).trim().replace( /\/+$/, '' ).toLowerCase();
	}
	function isPresetBase( url ) {
		var value = normalize( url );
		return [ 'xai', 'openai' ].some( function ( id ) {
			return catalog.chat[ id ] && normalize( catalog.chat[ id ].baseUrl ) === value;
		} );
	}
	function syncCustom( select ) {
		var row = select && select.closest ? select.closest( 'tr' ) : null;
		if ( ! row ) { return; }
		row.classList.toggle( 'is-custom', select.value === catalog.custom );
	}
	function fillSelect( select, models, selectedId ) {
		if ( ! select ) { return; }
		var row = select.closest( 'tr' );
		var input = row ? row.querySelector( '.doorman-custom' ) : null;
		while ( select.firstChild ) { select.removeChild( select.firstChild ); }
		( models || [] ).forEach( function ( model ) {
			var opt = document.createElement( 'option' );
			opt.value = model.id;
			opt.textContent = model.label;
			select.appendChild( opt );
		} );
		var custom = document.createElement( 'option' );
		custom.value = catalog.custom;
		custom.textContent = catalog.customLabel || 'Custom…';
		select.appendChild( custom );
		var known = ( models || [] ).some( function ( model ) { return model.id === selectedId; } );
		if ( known ) {
			select.value = selectedId;
		} else {
			select.value = catalog.custom;
			if ( input && selectedId && selectedId !== catalog.custom ) { input.value = selectedId; }
		}
		syncCustom( select );
		mirrorChoice( select );
	}
	function mirrorChoice( select ) {
		var row = select && select.closest ? select.closest( 'tr' ) : null;
		var hidden = row ? row.querySelector( '.doorman-preset-value' ) : null;
		if ( hidden ) { hidden.value = currentChoice( select ); }
	}
	function currentChoice( select ) {
		if ( ! select ) { return ''; }
		if ( select.value === catalog.custom ) {
			var row = select.closest( 'tr' );
			var input = row ? row.querySelector( '.doorman-custom' ) : null;
			return input ? input.value : '';
		}
		return select.value;
	}
	function updateKeyNote( spec ) {
		var before = document.getElementById( 'fd-key-before' );
		var after = document.getElementById( 'fd-key-after' );
		var link = document.getElementById( 'fd-key-console' );
		if ( before ) { before.textContent = spec.keyBefore || ''; }
		if ( after ) { after.textContent = spec.keyAfter || ''; }
		if ( link ) {
			if ( spec.console ) {
				link.hidden = false;
				link.href = spec.console;
				link.textContent = spec.consoleLabel || spec.console;
			} else {
				link.hidden = true;
			}
		}
	}
	function updateXaiWarning() {
		var warn = document.getElementById( 'fd-xai-base-warning' );
		var base = document.getElementById( 'fd-base_url' );
		if ( ! warn || ! base ) { return; }
		warn.hidden = normalize( base.value ) === normalize( catalog.xaiBase );
	}

	var chatSelect = document.getElementById( 'fd-chat_provider' );
	var baseInput = document.getElementById( 'fd-base_url' );
	var modelSelect = document.getElementById( 'fd-model-choice' );
	var advanced = document.getElementById( 'fd-chat-advanced' );
	var rememberedBase = chatSelect && chatSelect.value === 'custom' && baseInput ? baseInput.value : '';
	var rememberedModel = chatSelect && chatSelect.value === 'custom' ? currentChoice( modelSelect ) : '';

	function applyChatProvider() {
		if ( ! chatSelect ) { return; }
		var spec = catalog.chat[ chatSelect.value ] || catalog.chat.xai;
		if ( chatSelect.value === 'custom' ) {
			if ( baseInput && isPresetBase( baseInput.value ) && rememberedBase ) { baseInput.value = rememberedBase; }
			if ( advanced ) { advanced.open = true; }
			fillSelect( modelSelect, [], rememberedModel || currentChoice( modelSelect ) );
		} else {
			if ( baseInput && ! isPresetBase( baseInput.value ) ) { rememberedBase = baseInput.value; }
			if ( modelSelect && modelSelect.value === catalog.custom ) { rememberedModel = currentChoice( modelSelect ); }
			if ( baseInput ) { baseInput.value = spec.baseUrl; }
			if ( advanced ) { advanced.open = false; }
			fillSelect( modelSelect, spec.models, spec.defaultModel );
		}
		updateKeyNote( spec );
		updateXaiWarning();
	}
	if ( chatSelect ) { chatSelect.addEventListener( 'change', applyChatProvider ); }
	if ( baseInput ) {
		baseInput.addEventListener( 'input', function () {
			if ( chatSelect && chatSelect.value === 'custom' ) { rememberedBase = baseInput.value; }
			updateXaiWarning();
		} );
	}
	var modelCustom = document.getElementById( 'fd-model-custom' );
	if ( modelCustom ) {
		modelCustom.addEventListener( 'input', function () {
			if ( chatSelect && chatSelect.value === 'custom' ) { rememberedModel = modelCustom.value; }
		} );
	}

	var thinkSelect = document.getElementById( 'fd-deepgram_think_provider' );
	var thinkModel = document.getElementById( 'fd-deepgram_think_model-choice' );
	if ( thinkSelect ) {
		thinkSelect.addEventListener( 'change', function () {
			var spec = catalog.think[ thinkSelect.value ] || catalog.think.open_ai;
			fillSelect( thinkModel, spec.models, spec.defaultModel );
		} );
	}

	document.querySelectorAll( '.doorman-preset select' ).forEach( function ( select ) {
		var row = select.closest( 'tr' );
		var input = row ? row.querySelector( '.doorman-custom' ) : null;
		syncCustom( select );
		mirrorChoice( select );
		select.addEventListener( 'change', function () { syncCustom( select ); mirrorChoice( select ); } );
		if ( input ) { input.addEventListener( 'input', function () { mirrorChoice( select ); } ); }
	} );
	var settingsForm = chatSelect ? chatSelect.form : null;
	if ( settingsForm ) {
		settingsForm.addEventListener( 'submit', function () {
			document.querySelectorAll( '.doorman-preset select' ).forEach( mirrorChoice );
		} );
	}

	function bindOff( boxId, selector ) {
		var box = document.getElementById( boxId );
		var root = document.querySelector( selector );
		if ( ! box || ! root ) { return; }
		var apply = function () { root.classList.toggle( 'is-off', ! box.checked ); };
		box.addEventListener( 'change', apply );
		apply();
	}
	bindOff( 'fd-chat_enabled', '.doorman-chat' );
	bindOff( 'fd-voice_enabled', '.doorman-voice' );

	var voiceSelect = document.getElementById( 'fd-voice_provider' );
	var voiceRoot = document.querySelector( '.doorman-voice' );
	function applyVoice() {
		if ( ! voiceRoot ) { return; }
		var deepgram = voiceSelect && voiceSelect.value === 'deepgram';
		voiceRoot.classList.toggle( 'is-deepgram', !! deepgram );
		voiceRoot.classList.toggle( 'is-xai', ! deepgram );
		updateXaiWarning();
	}
	if ( voiceSelect ) { voiceSelect.addEventListener( 'change', applyVoice ); }
	applyVoice();

	var tabs = [ 'assistant', 'chat', 'requests', 'alerts' ];
	var tabInput = document.getElementById( 'doorman-ai-tab-input' );
	function showTab( id, updateUrl ) {
		if ( tabs.indexOf( id ) === -1 ) { id = 'assistant'; }
		document.documentElement.setAttribute( 'data-doorman-tab', id );
		document.querySelectorAll( '#doorman-ai-tabs .nav-tab' ).forEach( function ( link ) {
			var on = link.getAttribute( 'data-tab' ) === id;
			link.classList.toggle( 'nav-tab-active', on );
			if ( on ) { link.setAttribute( 'aria-current', 'page' ); }
			else { link.removeAttribute( 'aria-current' ); }
		} );
		if ( tabInput ) { tabInput.value = id; }
		if ( updateUrl && window.history && history.replaceState ) {
			history.replaceState( null, '', location.pathname + location.search + '#' + id );
		}
	}
	document.querySelectorAll( '#doorman-ai-tabs .nav-tab' ).forEach( function ( link ) {
		link.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			showTab( link.getAttribute( 'data-tab' ) || 'assistant', true );
		} );
	} );
	showTab( document.documentElement.getAttribute( 'data-doorman-tab' ) || 'assistant', false );
	updateXaiWarning();
} )();
JS;
		echo '</script>';
	}

	// ---------------------------------------------------------------- page

	public function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap doorman-ai-settings">
			<h1>Doorman.ai</h1>
			<p><?php esc_html_e( 'A chat and voice assistant for your visitors, and a Personal Agent Protocol endpoint for their AI agents.', 'doorman-ai' ); ?></p>

			<h2><?php esc_html_e( 'Status', 'doorman-ai' ); ?></h2>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
				<?php foreach ( $this->status() as $row ) : ?>
					<tr>
						<td style="width:28px"><span class="dashicons dashicons-<?php echo esc_attr( $row[0] ? 'yes-alt' : 'warning' ); ?>" style="color:<?php echo esc_attr( $row[0] ? '#008a20' : '#b32d2e' ); ?>"></span></td>
						<td style="width:220px"><strong><?php echo esc_html( $row[1] ); ?></strong></td>
						<td><?php echo wp_kses( $row[2], array( 'a' => array( 'href' => array(), 'target' => array() ), 'code' => array() ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php $this->settingsForm(); ?>


			<?php $this->visitorRequests(); ?>

			<?php
			foreach ( $this->plugin->capabilities()->all() as $capability ) {
				$capability->adminAfter();
			}
			?>

			<?php $this->alerts(); ?>

			<h2><?php esc_html_e( 'Recent conversations with personal agents', 'doorman-ai' ); ?></h2>
			<?php $this->conversations(); ?>
		</div>
		<?php
		$this->settingsScript();
	}

	/** @return array<int,array{0:bool,1:string,2:string}> */
	private function status(): array {
		$p    = $this->plugin;
		$rows = array();

		$https  = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
		$rows[] = array( $https, 'HTTPS', $https ? __( 'Your site address uses HTTPS.', 'doorman-ai' ) : __( 'Personal agents and voice need HTTPS. Change your site address to https:// in Settings → General.', 'doorman-ai' ) );

		$pretty = '' !== (string) get_option( 'permalink_structure' );
		$rows[] = array( $pretty, __( 'Permalinks', 'doorman-ai' ), $pretty ? __( 'Pretty permalinks are on.', 'doorman-ai' ) : __( 'Choose any structure other than "Plain" in Settings → Permalinks.', 'doorman-ai' ) );

		if ( $p->setting( 'agents_enabled' ) ) {
			$url   = set_url_scheme( home_url( '/.well-known/poppy.json' ), 'https' );
			$root  = 'https://' . $p->domain() . '/.well-known/poppy.json';
			$link  = '<a href="' . esc_url( $root ) . '" target="_blank"><code>' . esc_html( $root ) . '</code></a>';
			$found = false;
			if ( $p->agentsReady() ) {
				$response = wp_remote_get( $root, array( 'timeout' => 5 ) );
				$document = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
				$found    = is_array( $document ) && ( $document['organization']['domain'] ?? '' ) === $p->domain();
			}
			$note = $found
				? __( 'Personal agents can find your site at', 'doorman-ai' ) . ' ' . $link
				: ( $url !== $root
					? __( 'WordPress is installed in a subfolder, so it can\'t serve the file at the top of your domain. Add a rewrite from this address to WordPress:', 'doorman-ai' ) . ' ' . $link
					: __( 'This address did not return the discovery file. If your server handles /.well-known/ itself, send it to WordPress:', 'doorman-ai' ) . ' ' . $link );
			$rows[] = array( $found, __( 'Discovery file', 'doorman-ai' ), $note );
		}

		$key = '' !== (string) $p->setting( 'api_key' );
		if ( ! $key ) {
			$note = __( 'Paste your API key below to turn the assistant on.', 'doorman-ai' );
			if ( Voice::PROVIDER_DEEPGRAM === $p->voiceProvider() && '' !== (string) $p->setting( 'deepgram_api_key' ) ) {
				$note = __( 'Paste an API key below for chat. Voice uses the Deepgram key.', 'doorman-ai' );
			}
			$rows[] = array( false, __( 'AI provider', 'doorman-ai' ), $note );
		} else {
			$health = $p->health();
			$check  = get_transient( 'doorman_ai_provider_check' );
			if ( ! is_array( $check ) ) {
				$check = $health->check( 'test' );
			}
			$state = $health->state();
			if ( $state['broken'] ) {
				$check = array(
					false,
					/* translators: 1: time since, 2: what went wrong, 3: what to do */
					sprintf( __( 'Not answering visitors since %1$s ago. %2$s %3$s', 'doorman-ai' ), human_time_diff( $state['since'] ), ProviderHealth::describe( $state['kind'], $state['status'], $state['channel'], $state['host'] ), ProviderHealth::todo( $state['kind'], (string) $p->setting( 'model' ), $state['host'] ) ),
				);
			}
			$rows[] = array( (bool) $check[0], __( 'AI provider', 'doorman-ai' ), esc_html( (string) $check[1] ) );
		}

		if ( $p->setting( 'voice_enabled' ) && Voice::PROVIDER_DEEPGRAM === $p->voiceProvider() ) {
			$rows[] = $this->deepgramVoiceRow();
		} elseif ( $p->setting( 'voice_enabled' ) && $key && ! $p->voiceReady() ) {
			$rows[] = array( false, __( 'Voice', 'doorman-ai' ), __( 'Voice works with xAI only at https://api.x.ai/v1, or choose Deepgram as the voice provider. Otherwise turn voice off.', 'doorman-ai' ) );
		}
		$rows[] = $this->tablesRow();

		$used   = $p->limits()->used( 'replies_' . gmdate( 'Ymd' ) );
		/* translators: 1: replies used, 2: daily limit */
		$rows[] = array( true, __( 'Today', 'doorman-ai' ), sprintf( __( '%1$d of %2$d replies used.', 'doorman-ai' ), $used, (int) $p->setting( 'daily_replies' ) ) );
		$rows[] = $this->usageRow();
		return $rows;
	}

	/**
	 * How many prompt tokens the AI provider read from its cache over the last 7 days. Cached tokens
	 * are billed at a lower rate, so a higher share means cheaper replies.
	 *
	 * @return array{0:bool,1:string,2:string}
	 */
	private function usageRow(): array {
		$label = __( 'Prompt cache', 'doorman-ai' );
		$week  = Usage::total( 7 );
		if ( ! $week['requests'] ) {
			return array( true, $label, esc_html__( 'No AI requests counted in the last 7 days. Counting started with version 0.3.7.', 'doorman-ai' ) );
		}
		$share = $week['prompt'] > 0 ? (int) round( 100 * $week['cached'] / $week['prompt'] ) : 0;
		$note  = sprintf(
			/* translators: 1: requests, 2: prompt tokens, 3: cached tokens, 4: percent cached, 5: reply tokens */
			_n(
				'Last 7 days: %1$s request, %2$s prompt tokens, of which %3$s (%4$d%%) came from the provider\'s cache and are billed at its lower cached rate. %5$s reply tokens.',
				'Last 7 days: %1$s requests, %2$s prompt tokens, of which %3$s (%4$d%%) came from the provider\'s cache and are billed at its lower cached rate. %5$s reply tokens.',
				$week['requests'],
				'doorman-ai'
			),
			number_format_i18n( $week['requests'] ),
			number_format_i18n( $week['prompt'] ),
			number_format_i18n( $week['cached'] ),
			$share,
			number_format_i18n( $week['reply'] )
		);
		if ( $week['reasoning'] ) {
			/* translators: %s: reasoning tokens */
			$note .= ' ' . sprintf( __( 'Reasoning tokens: %s.', 'doorman-ai' ), number_format_i18n( $week['reasoning'] ) );
		}
		return array( true, $label, esc_html( $note ) );
	}

	/** @return array{0:bool,1:string,2:string} */
	private function tablesRow(): array {
		$problems = Tables::problems();
		if ( $problems ) {
			$this->plugin->repairTables(); // Repairs now, while the owner is looking.
			$problems = Tables::problems();
		}
		$label = __( 'Database', 'doorman-ai' );
		if ( $problems ) {
			$names = array();
			foreach ( $problems as $table => $missing ) {
				$names[] = null === $missing ? $table : $table . ' (' . implode( ', ', $missing ) . ')';
			}
			/* translators: %s: table names */
			$note  = sprintf( __( 'These tables are missing or out of date and could not be repaired: %s.', 'doorman-ai' ), implode( '; ', $names ) );
			$error = get_option( Tables::ERROR_OPTION );
			if ( is_array( $error ) && '' !== (string) ( $error['error'] ?? '' ) ) {
				/* translators: %s: the database's own error message */
				$note .= ' ' . sprintf( __( 'The database said: %s', 'doorman-ai' ), trim( (string) strtok( (string) $error['error'], '|' ) ) );
				if ( false !== stripos( (string) $error['error'], 'command denied' ) ) {
					$note .= ' ' . __( 'The database user is not allowed to create or change tables. Give it full rights on this database, then reload this page: on OVH Web Cloud DB, set the user to Admin for this database under Users & grants. On shared hosting, a database over its size quota can also refuse this until space is freed.', 'doorman-ai' );
				}
			} elseif ( ! $this->plugin->lastRepairRan() ) {
				$note .= ' ' . __( 'The repair did not start because another page load was changing the tables. Reload this page in two minutes.', 'doorman-ai' );
			}
			return array( false, $label, esc_html( $note ) );
		}
		$note   = __( 'All tables are in place.', 'doorman-ai' );
		$report = get_option( Tables::REPORT_OPTION );
		if ( is_array( $report ) && isset( $report['time'], $report['notes'] ) && time() - (int) $report['time'] < 30 * DAY_IN_SECONDS ) {
			/* translators: 1: time difference, 2: what was repaired */
			$note .= ' ' . sprintf( __( 'Repaired %1$s ago: %2$s', 'doorman-ai' ), human_time_diff( (int) $report['time'] ), implode( ' ', (array) $report['notes'] ) );
		}
		return array( true, $label, esc_html( $note ) );
	}

	private function conversations(): void {
		$db   = $this->plugin->db();
		$rows = $db->all( 'SELECT id, client_name, client_id, closed, updated_at FROM ' . $db->prefix() . 'conversations ORDER BY updated_at DESC LIMIT 15' );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'None yet. They appear here when a personal agent talks to your site.', 'doorman-ai' ) . '</p>';
			return;
		}
		foreach ( $rows as $row ) {
			$events = $db->all( 'SELECT body FROM ' . $db->prefix() . "events WHERE conversation_id = ? AND type = 'message' ORDER BY seq ASC LIMIT 40", array( (string) $row['id'] ) );
			echo '<details style="max-width:900px;background:#fff;border:1px solid #c3c4c7;padding:8px 12px;margin:6px 0"><summary><strong>' . esc_html( (string) $row['client_name'] ) . '</strong> · '
				. esc_html( (string) wp_parse_url( (string) $row['client_id'], PHP_URL_HOST ) ) . ' · '
				/* translators: %s: time difference */
				. esc_html( sprintf( __( '%s ago', 'doorman-ai' ), human_time_diff( (int) $row['updated_at'] ) ) )
				. ( (int) $row['closed'] ? ' · ' . esc_html__( 'closed', 'doorman-ai' ) : '' ) . '</summary>';
			foreach ( $events as $event ) {
				$message = json_decode( (string) $event['body'], true )['message'] ?? array();
				$who     = 'company' === ( $message['role'] ?? '' ) ? __( 'Your assistant', 'doorman-ai' ) : ( 'human' === ( $message['author']['type'] ?? '' ) ? __( 'Their user', 'doorman-ai' ) : __( 'Their agent', 'doorman-ai' ) );
				$text    = (string) ( $message['text'] ?? '' );
				if ( isset( $message['data'] ) ) {
					$text .= ' ' . wp_json_encode( $message['data'] );
				}
				if ( '' !== trim( $text ) ) {
					echo '<p style="margin:6px 0"><strong>' . esc_html( $who ) . ':</strong> ' . esc_html( $text ) . '</p>';
				}
			}
			echo '</details>';
		}
	}

	// ---------------------------------------------------------------- capabilities

	private function capabilities(): void {
		$registry = $this->plugin->capabilities();
		if ( ! $registry->all() ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Capabilities', 'doorman-ai' ) . '</h2>';
		echo '<p>' . esc_html__( 'Each capability is its own module. Turn off any you do not want. An add-on plugin can add its own here, using the same interface, without changing Doorman.ai.', 'doorman-ai' ) . '</p>';
		$stored = $this->plugin->setting( 'capabilities' );
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( $registry->all() as $capability ) {
			$id  = $capability->id();
			$row = isset( $stored[ $id ] ) && is_array( $stored[ $id ] ) ? $stored[ $id ] : array();
			echo '<h3 style="margin-bottom:0">' . esc_html( $capability->title() ) . '</h3>';
			echo '<p class="description" style="margin-top:2px">' . esc_html( $this->capabilityMeta( $capability ) ) . '</p>';
			echo '<p style="max-width:900px">' . esc_html( $capability->description() ) . '</p>';
			if ( ! $capability->available() && '' !== $capability->requirement() ) {
				echo '<p class="description">' . esc_html( $capability->requirement() ) . '</p>';
			}
			echo '<table class="form-table" role="presentation">';
			$this->capabilityEnabled( $capability );
			if ( $capability->available() ) {
				foreach ( $capability->fields() as $field ) {
					$this->capabilityField( $id, $field, $row );
				}
			}
			echo '</table>';
		}
	}

	private function capabilityMeta( Capability $capability ): string {
		$meta       = $capability->meta();
		$source     = 'addon' === ( $meta['source'] ?? '' ) ? __( 'Add-on', 'doorman-ai' ) : __( 'Bundled', 'doorman-ai' );
		$tier       = (string) ( $meta['tier'] ?? '' );
		$tier_label = match ( $tier ) {
			'core'  => __( 'Core', 'doorman-ai' ),
			'pro'   => __( 'Pro', 'doorman-ai' ),
			default => $tier,
		};
		$bits = array( $source );
		if ( '' !== $tier_label ) {
			$bits[] = $tier_label;
		}
		return implode( ' · ', $bits );
	}

	private function capabilityEnabled( Capability $capability ): void {
		$id   = $capability->id();
		$name = Plugin::OPTION . '[capabilities][' . $id . '][enabled]';
		$on   = $capability->wantsEnabled();
		echo '<tr><th scope="row">' . esc_html__( 'Enabled', 'doorman-ai' ) . '</th><td>';
		if ( ! $capability->available() ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $on ? '1' : '0' ) . '">';
			echo '<label><input type="checkbox" disabled ' . checked( $on, true, false ) . '> ' . esc_html__( 'On', 'doorman-ai' ) . '</label>';
		} else {
			echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( $on, true, false ) . '> ' . esc_html__( 'On', 'doorman-ai' ) . '</label>';
		}
		echo '</td></tr>';
	}

	/**
	 * @param array{key?:string,type?:string,label?:string,help?:string,placeholder?:string,width?:int,blank_zero?:bool} $field
	 * @param array<string,mixed>                                                                                       $row
	 */
	private function capabilityField( string $id, array $field, array $row ): void {
		$key  = isset( $field['key'] ) ? (string) $field['key'] : '';
		$type = isset( $field['type'] ) ? (string) $field['type'] : 'text';
		if ( 1 !== preg_match( '/^[a-z0-9_]{1,40}$/', $key ) || ! in_array( $type, array( 'text', 'email', 'url', 'number', 'textarea' ), true ) ) {
			return;
		}
		$label       = isset( $field['label'] ) ? (string) $field['label'] : $key;
		$help        = isset( $field['help'] ) ? (string) $field['help'] : '';
		$placeholder = isset( $field['placeholder'] ) ? (string) $field['placeholder'] : '';
		$width       = isset( $field['width'] ) ? (int) $field['width'] : 0;
		$name        = Plugin::OPTION . '[capabilities][' . $id . '][' . $key . ']';
		$value       = isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ? (string) $row[ $key ] : '';
		if ( ! empty( $field['blank_zero'] ) && '0' === $value ) {
			$value = '';
		}
		echo '<tr><th scope="row"><label for="fd-cap-' . esc_attr( $id . '-' . $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( 'textarea' === $type ) {
			echo '<textarea id="fd-cap-' . esc_attr( $id . '-' . $key ) . '" class="large-text" rows="3" name="' . esc_attr( $name ) . '">' . esc_textarea( $value ) . '</textarea>';
		} elseif ( 'number' === $type ) {
			$shown = (int) $value > 0 ? (string) (int) $value : '';
			echo '<input id="fd-cap-' . esc_attr( $id . '-' . $key ) . '" type="number" min="0" class="small-text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $shown ) . '">';
		} else {
			$input = 'email' === $type || 'url' === $type ? $type : 'text';
			$extra = '';
			if ( '' !== $placeholder ) {
				$extra .= ' placeholder="' . esc_attr( $placeholder ) . '"';
			}
			if ( $width >= 4 && $width <= 24 ) {
				$extra .= ' style="width:' . $width . 'em"';
			}
			echo '<input id="fd-cap-' . esc_attr( $id . '-' . $key ) . '" type="' . esc_attr( $input ) . '" class="regular-text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $extra . '>';
		}
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	// ---------------------------------------------------------------- fields

	/** The Deepgram key, masked like the chat key, or a note when wp-config.php defines it. */
	private function deepgramKey(): void {
		$p    = $this->plugin;
		$name = Plugin::OPTION;
		$key  = (string) $p->setting( 'deepgram_api_key' );
		$attr = $this->voiceAttr( 'deepgram' );
		echo '<tr' . $attr . '><th scope="row"><label for="fd-deepgram-key">' . esc_html__( 'Deepgram API key', 'doorman-ai' ) . '</label></th><td>';
		if ( null !== Voice::constantName() ) {
			/* translators: %s: constant name */
			echo '<p>' . esc_html( sprintf( __( 'Set in wp-config.php with %s.', 'doorman-ai' ), Voice::KEY_CONSTANT ) ) . '</p>';
		} else {
			echo '<input id="fd-deepgram-key" type="password" class="regular-text" autocomplete="off" name="' . esc_attr( $name ) . '[deepgram_api_key]" value="' . esc_attr( '' !== $key ? str_repeat( '•', 12 ) . substr( $key, -4 ) : '' ) . '">';
			echo '<p class="description">' . wp_kses( __( 'A Deepgram key from <a href="https://console.deepgram.com/" target="_blank">console.deepgram.com</a>. The server uses it to mint a short-lived voice token. The key is not sent to the browser. It is stored in this site\'s database.', 'doorman-ai' ), array( 'a' => array( 'href' => array(), 'target' => array() ) ) ) . '</p>';
			if ( '' !== $key ) {
				echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '[forget_deepgram_key]" value="1"> ' . esc_html__( 'Remove the saved key', 'doorman-ai' ) . '</label>';
			}
		}
		echo '</td></tr>';
	}

	/**
	 * Voice readiness when Deepgram is selected. Mints a token at most once every 10 minutes,
	 * and only reuses a verdict for the key that was tested.
	 *
	 * @return array{0:bool,1:string,2:string}
	 */
	private function deepgramVoiceRow(): array {
		$p     = $this->plugin;
		$label = __( 'Voice', 'doorman-ai' );
		if ( ! $p->voiceReady() ) {
			/* translators: %s: constant name */
			return array( false, $label, esc_html( sprintf( __( 'Paste a Deepgram API key below, or define %s in wp-config.php.', 'doorman-ai' ), Voice::KEY_CONSTANT ) ) );
		}
		$mark  = $p->health()->voiceKeyMark();
		$check = get_transient( 'doorman_ai_voice_check' );
		if ( ! is_array( $check ) || ( $check['key'] ?? '' ) !== $mark ) {
			$p->health()->voiceToken();
			$check = get_transient( 'doorman_ai_voice_check' );
		}
		if ( ! is_array( $check ) || ( $check['key'] ?? '' ) !== $mark || empty( $check['ok'] ) ) {
			$note = is_array( $check ) && ( $check['key'] ?? '' ) === $mark ? (string) ( $check['message'] ?? '' ) : '';
			if ( '' === $note ) {
				$note = __( 'Deepgram did not grant a voice token.', 'doorman-ai' );
			}
			return array( false, $label, esc_html( $note ) );
		}
		$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
		if ( ! $https ) {
			return array( false, $label, esc_html__( 'Deepgram accepted the key, but voice needs HTTPS before visitors can use it. Change your site address to https:// in Settings → General.', 'doorman-ai' ) );
		}
		$endpoint = Voice::effectiveEndpoint( (string) $p->setting( 'deepgram_think_provider' ), (string) $p->setting( 'deepgram_think_endpoint' ) );
		if ( '' !== $endpoint ) {
			return array( true, $label, esc_html__( 'Deepgram granted a voice token and the site uses HTTPS. The custom model address is not tested, and Deepgram calls it without your chat API key. Use a managed model when that address needs the key.', 'doorman-ai' ) );
		}
		return array( true, $label, esc_html( (string) $check['message'] ) );
	}

	/** Marks a settings row so the voice-provider script can show it. No-JS leaves every row visible. */
	private function voiceAttr( string $provider ): string {
		return ' data-voice-for="' . esc_attr( $provider ) . '"';
	}

	private function text( string $key, string $label, string $help = '', string $provider = '' ): void {
		printf(
			'<tr%6$s><th scope="row"><label for="fd-%1$s">%2$s</label></th><td><input id="fd-%1$s" type="text" class="regular-text" name="%3$s[%1$s]" value="%4$s">%5$s</td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( Plugin::OPTION ),
			esc_attr( (string) $this->plugin->setting( $key ) ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : '',
			'' !== $provider ? $this->voiceAttr( $provider ) : ''
		);
	}

	/** The latest requests visitors passed on through the chat. */
	private function visitorRequests(): void {
		$rows = ( new VisitorRequests( $this->plugin ) )->recent();
		if ( ! $rows && ! $this->plugin->setting( 'requests_enabled' ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recent requests from visitors', 'doorman-ai' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'None yet.', 'doorman-ai' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr>';
		foreach ( array( __( 'When asked', 'doorman-ai' ), __( 'Name', 'doorman-ai' ), __( 'Contact', 'doorman-ai' ), __( 'About', 'doorman-ai' ), __( 'Preferred time', 'doorman-ai' ), __( 'Emailed', 'doorman-ai' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$at = strtotime( (string) ( $r['at'] ?? '' ) );
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $at ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at ) : '' ),
				esc_html( (string) ( $r['name'] ?? '' ) ),
				esc_html( (string) ( $r['contact'] ?? '' ) ),
				esc_html( trim( (string) ( $r['topic'] ?? '' ) . ( '' !== (string) ( $r['notes'] ?? '' ) ? ' (' . $r['notes'] . ')' : '' ) ) ),
				esc_html( (string) ( $r['when'] ?? '' ) ),
				'1' === ( $r['mailed'] ?? '' ) ? esc_html__( 'Yes', 'doorman-ai' ) : esc_html__( 'No: check your site\'s email sending', 'doorman-ai' )
			);
		}
		echo '</tbody></table>';
	}

	/** The latest times the AI provider stopped and started answering. */
	private function alerts(): void {
		$rows = $this->plugin->health()->recent();
		if ( ! $rows ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recent AI provider alerts', 'doorman-ai' ) . '</h2>';
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr>';
		foreach ( array( __( 'When', 'doorman-ai' ), __( 'What happened', 'doorman-ai' ), __( 'Emailed', 'doorman-ai' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$at     = strtotime( (string) ( $r['at'] ?? '' ) );
			$status = '' !== (string) ( $r['status'] ?? '' ) ? (int) $r['status'] : null;
			if ( 'up' === ( $r['type'] ?? '' ) ) {
				$since = (int) ( $r['since'] ?? 0 );
				/* translators: %s: how long it was down */
				$what = __( 'Answering again.', 'doorman-ai' ) . ( $since && $at ? ' ' . sprintf( __( 'It was down for %s.', 'doorman-ai' ), human_time_diff( $since, $at ) ) : '' );
			} else {
				$what = ProviderHealth::describe( (string) ( $r['kind'] ?? '' ), $status, (string) ( $r['channel'] ?? '' ), (string) ( $r['host'] ?? '' ) );
				if ( '' !== (string) ( $r['detail'] ?? '' ) ) {
					$what .= ' ' . __( 'The provider said:', 'doorman-ai' ) . ' ' . $r['detail'];
				}
			}
			$mailed = (string) ( $r['mailed'] ?? '' );
			printf(
				'<tr><td style="width:170px">%s</td><td>%s</td><td style="width:200px">%s</td></tr>',
				esc_html( $at ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at ) : '' ),
				esc_html( $what ),
				esc_html( '1' === $mailed ? __( 'Yes', 'doorman-ai' ) : ( '0' === $mailed ? __( 'No: check your site\'s email sending', 'doorman-ai' ) : __( 'No', 'doorman-ai' ) ) )
			);
		}
		echo '</tbody></table>';
	}

	private function number( string $key, string $label, string $help = '' ): void {
		printf(
			'<tr><th scope="row"><label for="fd-%1$s">%2$s</label></th><td><input id="fd-%1$s" type="number" min="0" class="small-text" name="%3$s[%1$s]" value="%4$d">%5$s</td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( Plugin::OPTION ),
			(int) $this->plugin->setting( $key ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
	}

	private function textarea( string $key, string $label, string $help = '', int $rows = 4 ): void {
		printf(
			'<tr><th scope="row"><label for="fd-%1$s">%2$s</label></th><td><textarea id="fd-%1$s" class="large-text" rows="%6$d" name="%3$s[%1$s]">%4$s</textarea>%5$s</td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( Plugin::OPTION ),
			esc_textarea( (string) $this->plugin->setting( $key ) ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : '',
			(int) $rows
		);
	}

	/**
	 * @param array<string,string> $choices Value => label.
	 */
	private function select( string $key, string $label, array $choices, string $help = '', string $provider = '' ): void {
		$current = (string) $this->plugin->setting( $key );
		echo '<tr' . ( '' !== $provider ? $this->voiceAttr( $provider ) : '' ) . '><th scope="row"><label for="fd-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<select id="fd-' . esc_attr( $key ) . '" name="' . esc_attr( Plugin::OPTION . '[' . $key . ']' ) . '">';
		foreach ( $choices as $value => $text ) {
			$value = (string) $value;
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select>';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	private function checkbox( string $key, string $label, string $text ): void {
		printf(
			'<tr><th scope="row">%2$s</th><td><label><input id="fd-%1$s" type="checkbox" name="%3$s[%1$s]" value="1" %4$s> %5$s</label></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( Plugin::OPTION ),
			checked( (bool) $this->plugin->setting( $key ), true, false ),
			esc_html( $text )
		);
	}
}
