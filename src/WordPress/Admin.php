<?php
/**
 * Settings → Open Concierge: one key to paste, a status checklist, and a log of agent conversations.
 *
 * @package OpenConcierge
 */

declare(strict_types=1);

namespace OpenConcierge\WordPress;

final class Admin {

	private const PAGE = 'open-concierge';

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'init' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OPEN_CONCIERGE_FILE ), array( $this, 'links' ) );
	}

	public function menu(): void {
		add_options_page( 'Open Concierge', 'Open Concierge', 'manage_options', self::PAGE, array( $this, 'page' ) );
	}

	/** @param array<int,string> $links */
	public function links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'open-concierge' ) . '</a>' );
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
			)
		);
		// Straight to the settings page after activation, so the key is the next click.
		if ( get_transient( 'open_concierge_activated' ) && current_user_can( 'manage_options' ) && ! isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			delete_transient( 'open_concierge_activated' );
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
		$base = isset( $input['base_url'] ) ? esc_url_raw( trim( (string) $input['base_url'] ), array( 'https' ) ) : '';
		$out['base_url'] = '' !== $base ? untrailingslashit( $base ) : Plugin::defaults()['base_url'];
		foreach ( array( 'model', 'voice_model', 'voice_name', 'assistant_name' ) as $field ) {
			$value         = isset( $input[ $field ] ) ? sanitize_text_field( (string) $input[ $field ] ) : '';
			$out[ $field ] = '' !== $value || 'assistant_name' === $field ? $value : Plugin::defaults()[ $field ];
		}
		foreach ( array( 'greeting', 'instructions', 'description', 'no_person', 'blocked_agents' ) as $field ) {
			$out[ $field ] = isset( $input[ $field ] ) ? mb_substr( sanitize_textarea_field( (string) $input[ $field ] ), 0, 4000 ) : '';
		}
		foreach ( array( 'agents_enabled', 'chat_enabled', 'voice_enabled' ) as $field ) {
			$out[ $field ] = empty( $input[ $field ] ) ? 0 : 1;
		}
		$out['color']         = sanitize_hex_color( (string) ( $input['color'] ?? '' ) ) ?: Plugin::defaults()['color'];
		$out['daily_replies'] = max( 0, min( 100000, (int) ( $input['daily_replies'] ?? 500 ) ) );
		$out['daily_voice']   = max( 0, min( 10000, (int) ( $input['daily_voice'] ?? 40 ) ) );
		$out['voice_minutes'] = max( 1, min( 25, (int) ( $input['voice_minutes'] ?? 5 ) ) );

		delete_transient( 'oc_overview' );
		delete_transient( 'open_concierge_provider_check' );
		return $out;
	}

	// ---------------------------------------------------------------- page

	public function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$p    = $this->plugin;
		$name = Plugin::OPTION;
		$key  = (string) $p->setting( 'api_key' );
		?>
		<div class="wrap">
			<h1>Open Concierge</h1>
			<p><?php esc_html_e( 'A chat and voice assistant for your visitors, and a Personal Agent Protocol endpoint for their AI agents.', 'open-concierge' ); ?></p>

			<h2><?php esc_html_e( 'Status', 'open-concierge' ); ?></h2>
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

			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<h2><?php esc_html_e( 'AI provider', 'open-concierge' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fd-key"><?php esc_html_e( 'API key', 'open-concierge' ); ?></label></th>
						<td>
							<?php if ( defined( 'OPEN_CONCIERGE_API_KEY' ) ) : ?>
								<p><?php esc_html_e( 'Set in wp-config.php with OPEN_CONCIERGE_API_KEY.', 'open-concierge' ); ?></p>
							<?php else : ?>
								<input id="fd-key" type="password" class="regular-text" autocomplete="off" name="<?php echo esc_attr( $name ); ?>[api_key]" value="<?php echo esc_attr( '' !== $key ? str_repeat( '•', 12 ) . substr( $key, -4 ) : '' ); ?>">
								<p class="description"><?php echo wp_kses( __( 'An xAI key from <a href="https://console.x.ai/" target="_blank">console.x.ai</a>. It powers chat and voice, and is billed to your xAI account. It is stored in this site\'s database.', 'open-concierge' ), array( 'a' => array( 'href' => array(), 'target' => array() ) ) ); ?></p>
								<?php if ( '' !== $key ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[forget_key]" value="1"> <?php esc_html_e( 'Remove the saved key', 'open-concierge' ); ?></label>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
					<?php
					$this->text( 'model', __( 'Chat model', 'open-concierge' ) );
					$this->text( 'base_url', __( 'API address', 'open-concierge' ), __( 'Any provider with an OpenAI-style chat completions API works for chat. Voice needs xAI.', 'open-concierge' ) );
					?>
				</table>

				<h2><?php esc_html_e( 'On your website', 'open-concierge' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$this->checkbox( 'chat_enabled', __( 'Chat', 'open-concierge' ), __( 'Show the chat assistant to visitors', 'open-concierge' ) );
					$this->checkbox( 'voice_enabled', __( 'Voice', 'open-concierge' ), __( 'Let visitors talk to the assistant', 'open-concierge' ) );
					$this->text( 'assistant_name', __( 'Assistant name', 'open-concierge' ), __( 'Optional. Shown in the widget and to personal agents.', 'open-concierge' ) );
					$this->text( 'greeting', __( 'Greeting', 'open-concierge' ), __( 'Optional first message in the widget.', 'open-concierge' ) );
					$this->textarea( 'instructions', __( 'Instructions', 'open-concierge' ), __( 'Optional. Tone, opening hours, what to recommend, what never to say. The assistant already answers from your pages, posts, and products.', 'open-concierge' ) );
					?>
					<tr>
						<th scope="row"><label for="fd-color"><?php esc_html_e( 'Color', 'open-concierge' ); ?></label></th>
						<td><input id="fd-color" type="color" name="<?php echo esc_attr( $name ); ?>[color]" value="<?php echo esc_attr( (string) $p->setting( 'color' ) ); ?>"></td>
					</tr>
					<?php
					$this->text( 'voice_name', __( 'Voice', 'open-concierge' ) );
					$this->text( 'voice_model', __( 'Voice model', 'open-concierge' ) );
					?>
				</table>

				<h2><?php esc_html_e( 'For personal AI agents', 'open-concierge' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$this->checkbox( 'agents_enabled', __( 'Personal Agent Protocol', 'open-concierge' ), __( 'Let people\'s AI agents find this site and ask its assistant questions', 'open-concierge' ) );
					$this->textarea( 'description', __( 'What the assistant can help with', 'open-concierge' ), __( 'Optional. Personal agents read this to decide whether to ask. Published in poppy.json.', 'open-concierge' ), 2 );
					$this->textarea( 'no_person', __( 'When an agent asks for a person', 'open-concierge' ), __( 'Optional. No live handoff yet, so the assistant says this instead. Add how to reach you and when.', 'open-concierge' ), 2 );
					$this->textarea( 'blocked_agents', __( 'Blocked agents', 'open-concierge' ), __( 'One host per line, such as agent.example. Requests from these personal agents are refused.', 'open-concierge' ), 2 );
					?>
				</table>

				<h2><?php esc_html_e( 'Spending limits', 'open-concierge' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$this->number( 'daily_replies', __( 'Replies per day', 'open-concierge' ), __( 'Chat and agent replies combined. After this, the assistant says it is done for the day.', 'open-concierge' ) );
					$this->number( 'daily_voice', __( 'Voice calls per day', 'open-concierge' ) );
					$this->number( 'voice_minutes', __( 'Minutes per voice call', 'open-concierge' ), __( 'The widget ends the call after this long.', 'open-concierge' ) );
					?>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Recent conversations with personal agents', 'open-concierge' ); ?></h2>
			<?php $this->conversations(); ?>
		</div>
		<?php
	}

	/** @return array<int,array{0:bool,1:string,2:string}> */
	private function status(): array {
		$p    = $this->plugin;
		$rows = array();

		$https  = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
		$rows[] = array( $https, 'HTTPS', $https ? __( 'Your site address uses HTTPS.', 'open-concierge' ) : __( 'Personal agents and voice need HTTPS. Change your site address to https:// in Settings → General.', 'open-concierge' ) );

		$pretty = '' !== (string) get_option( 'permalink_structure' );
		$rows[] = array( $pretty, __( 'Permalinks', 'open-concierge' ), $pretty ? __( 'Pretty permalinks are on.', 'open-concierge' ) : __( 'Choose any structure other than "Plain" in Settings → Permalinks.', 'open-concierge' ) );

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
				? __( 'Personal agents can find your site at', 'open-concierge' ) . ' ' . $link
				: ( $url !== $root
					? __( 'WordPress is installed in a subfolder, so it can\'t serve the file at the top of your domain. Add a rewrite from this address to WordPress:', 'open-concierge' ) . ' ' . $link
					: __( 'This address did not return the discovery file. If your server handles /.well-known/ itself, send it to WordPress:', 'open-concierge' ) . ' ' . $link );
			$rows[] = array( $found, __( 'Discovery file', 'open-concierge' ), $note );
		}

		$key = '' !== (string) $p->setting( 'api_key' );
		if ( ! $key ) {
			$rows[] = array( false, __( 'AI provider', 'open-concierge' ), __( 'Paste your API key below to turn the assistant on.', 'open-concierge' ) );
		} else {
			$check = get_transient( 'open_concierge_provider_check' );
			if ( ! is_array( $check ) ) {
				try {
					$p->chatBrain()->reply( array( array( 'role' => 'user', 'content' => 'Reply with the single word: ready' ) ), array( 'channel' => 'web' ) );
					$check = array( true, __( 'Connected. The assistant answered a test question.', 'open-concierge' ) );
				} catch ( \Throwable $e ) {
					/* translators: %s: error message */
					$check = array( false, sprintf( __( 'The test question failed: %s Check the key, the model name, and your provider balance.', 'open-concierge' ), $e->getMessage() ) );
				}
				set_transient( 'open_concierge_provider_check', $check, 10 * MINUTE_IN_SECONDS );
			}
			$rows[] = array( (bool) $check[0], __( 'AI provider', 'open-concierge' ), esc_html( (string) $check[1] ) );
		}

		if ( $p->setting( 'voice_enabled' ) && $key && ! $p->voiceReady() ) {
			$rows[] = array( false, __( 'Voice', 'open-concierge' ), __( 'Voice works with xAI only for now. Set the API address to https://api.x.ai/v1 or turn voice off.', 'open-concierge' ) );
		}
		$used   = $p->limits()->used( 'replies_' . gmdate( 'Ymd' ) );
		/* translators: 1: replies used, 2: daily limit */
		$rows[] = array( true, __( 'Today', 'open-concierge' ), sprintf( __( '%1$d of %2$d replies used.', 'open-concierge' ), $used, (int) $p->setting( 'daily_replies' ) ) );
		return $rows;
	}

	private function conversations(): void {
		$db   = $this->plugin->db();
		$rows = $db->all( 'SELECT id, client_name, client_id, closed, updated_at FROM ' . $db->prefix() . 'conversations ORDER BY updated_at DESC LIMIT 15' );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'None yet. They appear here when a personal agent talks to your site.', 'open-concierge' ) . '</p>';
			return;
		}
		foreach ( $rows as $row ) {
			$events = $db->all( 'SELECT body FROM ' . $db->prefix() . "events WHERE conversation_id = ? AND type = 'message' ORDER BY seq ASC LIMIT 40", array( (string) $row['id'] ) );
			echo '<details style="max-width:900px;background:#fff;border:1px solid #c3c4c7;padding:8px 12px;margin:6px 0"><summary><strong>' . esc_html( (string) $row['client_name'] ) . '</strong> · '
				. esc_html( (string) wp_parse_url( (string) $row['client_id'], PHP_URL_HOST ) ) . ' · '
				/* translators: %s: time difference */
				. esc_html( sprintf( __( '%s ago', 'open-concierge' ), human_time_diff( (int) $row['updated_at'] ) ) )
				. ( (int) $row['closed'] ? ' · ' . esc_html__( 'closed', 'open-concierge' ) : '' ) . '</summary>';
			foreach ( $events as $event ) {
				$message = json_decode( (string) $event['body'], true )['message'] ?? array();
				$who     = 'company' === ( $message['role'] ?? '' ) ? __( 'Your assistant', 'open-concierge' ) : ( 'human' === ( $message['author']['type'] ?? '' ) ? __( 'Their user', 'open-concierge' ) : __( 'Their agent', 'open-concierge' ) );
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

	// ---------------------------------------------------------------- fields

	private function text( string $key, string $label, string $help = '' ): void {
		printf(
			'<tr><th scope="row"><label for="fd-%1$s">%2$s</label></th><td><input id="fd-%1$s" type="text" class="regular-text" name="%3$s[%1$s]" value="%4$s">%5$s</td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( Plugin::OPTION ),
			esc_attr( (string) $this->plugin->setting( $key ) ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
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

	private function checkbox( string $key, string $label, string $text ): void {
		printf(
			'<tr><th scope="row">%2$s</th><td><label><input type="checkbox" name="%3$s[%1$s]" value="1" %4$s> %5$s</label></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( Plugin::OPTION ),
			checked( (bool) $this->plugin->setting( $key ), true, false ),
			esc_html( $text )
		);
	}
}
