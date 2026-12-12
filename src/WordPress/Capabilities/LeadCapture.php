<?php
/**
 * Lead capture and human handoff.
 *
 * The assistant offers to take a visitor's name, email, and a short summary when it cannot
 * answer, or when the visitor asks for a person, a quote, or a follow-up. Leads are stored,
 * emailed, and handed to whatever else the site owner has pointed at them.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress\Capabilities;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\Lead;
use DoormanAi\WordPress\Limits;

final class LeadCapture extends PluginCapability {

	/** @var array<string,true> Email and summary already saved during this request. */
	private array $done = array();

	public function id(): string {
		return 'lead-capture';
	}

	public function title(): string {
		return __( 'Lead capture and human handoff', 'doorman-ai' );
	}

	public function description(): string {
		return __( 'When the assistant cannot answer, or a visitor asks for a person, a quote, or a follow-up, it offers to take their name, email, and a short summary. It sends the lead only after they confirm. Nothing is booked or promised.', 'doorman-ai' );
	}

	public function meta(): array {
		return array(
			'source' => 'bundled',
			'tier'   => 'core',
		);
	}

	public function defaultEnabled(): bool {
		return true;
	}

	public function fields(): array {
		return array(
			array(
				'key'   => 'recipient',
				'type'  => 'email',
				'label' => __( 'Send leads to', 'doorman-ai' ),
				/* translators: %s: the site's admin email address */
				'help'  => sprintf( __( 'Optional. Leave empty to use the admin email, %s.', 'doorman-ai' ), (string) get_option( 'admin_email' ) ),
			),
			array(
				'key'   => 'webhook',
				'type'  => 'url',
				'label' => __( 'Webhook', 'doorman-ai' ),
				'help'  => __( 'Optional. An https address. Each lead is posted there as JSON after it is saved.', 'doorman-ai' ),
			),
			array(
				'key'         => 'cf7',
				'type'        => 'text',
				'label'       => __( 'Contact Form 7 form', 'doorman-ai' ),
				'placeholder' => '4a448d5',
				'width'       => 9,
				'blank_zero'  => true,
				'help'        => __( 'Optional. Hash ids such as 4a448d5 and numeric ids both work. Fires doorman_ai_lead_forward_contact_form_7 with the lead. With Flamingo, the lead is also stored as an inbound message.', 'doorman-ai' ),
			),
			array(
				'key'   => 'wpforms',
				'type'  => 'number',
				'label' => __( 'WPForms form', 'doorman-ai' ),
				'help'  => __( 'Optional form id. Fires doorman_ai_lead_forward_wpforms. Map fields with the doorman_ai_lead_wpforms_fields filter to store an entry.', 'doorman-ai' ),
			),
			array(
				'key'   => 'gravity',
				'type'  => 'number',
				'label' => __( 'Gravity Forms form', 'doorman-ai' ),
				'help'  => __( 'Optional form id. Fires doorman_ai_lead_forward_gravity_forms. Map fields with doorman_ai_lead_gravity_entry to store an entry.', 'doorman-ai' ),
			),
			array(
				'key'   => 'fluent',
				'type'  => 'number',
				'label' => __( 'Fluent Forms form', 'doorman-ai' ),
				'help'  => __( 'Optional form id. Fires doorman_ai_lead_forward_fluent_forms. Map fields with doorman_ai_lead_fluent_response to store an entry.', 'doorman-ai' ),
			),
		);
	}

	public function sanitize( array $input, array $old ): array {
		$webhook = esc_url_raw( trim( (string) ( $input['webhook'] ?? '' ) ), array( 'https' ) );
		$out     = array(
			'enabled'   => empty( $input['enabled'] ) ? 0 : 1,
			'recipient' => sanitize_email( (string) ( $input['recipient'] ?? '' ) ),
			'webhook'   => is_string( $webhook ) ? $webhook : '',
		);
		$out['cf7'] = self::contactFormId( (string) ( $input['cf7'] ?? '' ) );
		foreach ( array( 'wpforms', 'gravity', 'fluent' ) as $key ) {
			$out[ $key ] = max( 0, min( 10000000, (int) ( $input[ $key ] ?? 0 ) ) );
		}
		return $out;
	}

	/**
	 * A Contact Form 7 id: a hash such as `4a448d5` or `0123456`, or a legacy numeric post id.
	 * Blank, zero, and anything other than those characters becomes an empty string.
	 * A hash is seven or more hex characters. An all-digit hash keeps a leading zero.
	 * A shorter numeric id stays inside the same 1..10000000 range as before.
	 */
	public static function contactFormId( string $value ): string {
		$value = strtolower( trim( $value ) );
		if ( '' === $value || 1 !== preg_match( '/^[0-9a-f]{1,64}$/', $value ) ) {
			return '';
		}
		if ( ! ctype_digit( $value ) ) {
			return $value;
		}
		// Contact Form 7 5.8+ hashes are seven hex characters. `0123456` is a hash, not post 123456.
		if ( strlen( $value ) >= 7 && str_starts_with( $value, '0' ) ) {
			return $value;
		}
		$number = (int) $value;
		if ( $number < 1 ) {
			return '';
		}
		return (string) min( 10000000, $number );
	}

	/**
	 * The form behind a hash id or a legacy numeric post id.
	 * A hash is tried with `wpcf7_get_contact_form_by_hash`. A missed hash is not
	 * looked up as a different post: `0123456` is not post 123456. A legacy numeric
	 * id is the post id, as before.
	 */
	public static function contactForm( string $id ): ?object {
		$id = self::contactFormId( $id );
		if ( '' === $id ) {
			return null;
		}
		if ( function_exists( 'wpcf7_get_contact_form_by_hash' ) ) {
			$form = wpcf7_get_contact_form_by_hash( $id );
			if ( is_object( $form ) ) {
				return $form;
			}
		}
		// A leading zero or a letter means the value was a hash. Casting it would select another post.
		if ( str_starts_with( $id, '0' ) || ! ctype_digit( $id ) || ! class_exists( '\WPCF7_ContactForm' ) ) {
			return null;
		}
		$form = \WPCF7_ContactForm::get_instance( (int) $id );
		return is_object( $form ) ? $form : null;
	}

	public function boot(): void {
		add_action( 'admin_post_doorman_ai_lead_delete', array( $this, 'deleteLead' ) );
		add_action( 'admin_post_doorman_ai_leads_export', array( $this, 'exportLeads' ) );
	}

	public function prompt( array $context ): array {
		return self::instructions( (string) ( $context['channel'] ?? 'web' ) );
	}

	/**
	 * @return array<int,string>
	 */
	public static function instructions( string $channel ): array {
		if ( 'voice' === $channel ) {
			return array(
				'When you cannot answer from the site information, or the visitor asks for a person, a quote, a callback, or any follow-up, offer to take their name, email address, and a one sentence summary for the team. You cannot promise that someone is free or when they will reply.',
				'After they confirm those details, call the capture_lead tool. Do not read JSON, brackets, or a web address aloud, and do not call the tool before they confirm or with an email they did not give you.',
			);
		}
		if ( 'web' !== $channel ) {
			return array();
		}
		return array(
			'When you cannot answer from the site information, or the visitor asks for a person, a quote, a callback, or any follow-up, offer to pass their details to the team. You cannot promise that someone is free or when they will reply. You can still point at the contact page.',
			'Collect their name, a valid email address, and a one or two sentence summary of what they need. The page they are on is added for you; do not ask them to dictate a URL. Skip anything they already told you.',
			'Read the name, email, and summary back in one short message and ask them to confirm.',
			'Only after they clearly confirm, either call the capture_lead tool or end your reply with this exact line, filled in as JSON: [[lead: {"name":"","email":"","summary":""}]]. Do not do both. Never write that line or call the tool before they confirm, more than once for the same details, or with an email they did not give you.',
		);
	}

	public function tools( array $context ): array {
		return array(
			array(
				'name'        => 'capture_lead',
				'description' => 'Pass a confirmed lead to the site owner: the visitor\'s name, email address, and a short summary of what they need. Call only after the visitor has confirmed the details.',
				'parameters'  => array(
					'type'       => 'object',
					'properties' => array(
						'name'    => array( 'type' => 'string', 'description' => 'The visitor\'s name' ),
						'email'   => array( 'type' => 'string', 'description' => 'The visitor\'s email address' ),
						'summary' => array( 'type' => 'string', 'description' => 'What they need, in one or two sentences' ),
					),
					'required'   => array( 'name', 'email', 'summary' ),
				),
				'channels'    => array( 'web', 'voice' ),
				'handle'      => array( $this, 'capture' ),
			),
		);
	}

	public function discovery(): array {
		return array(
			'title'       => $this->title(),
			'description' => __( 'Visitors can ask the assistant to pass their name, email, and a short summary of what they need to the site.', 'doorman-ai' ),
			'source'      => 'bundled',
			'tier'        => 'core',
		);
	}

	public function widget(): array {
		return array( 'leadCapture' => true );
	}

	/**
	 * Whether this visitor and the site are still under today's lead limits.
	 * `$day` is a UTC `Ymd`. The check reads both buckets before either one is incremented.
	 */
	public static function withinLimit( Limits $limits, string $visitor, ?string $day = null ): bool {
		$day = $day ?? gmdate( 'Ymd' );
		foreach ( Lead::buckets( $visitor, $day ) as $bucket ) {
			if ( $limits->used( $bucket[0] ) >= $bucket[1] ) {
				return false;
			}
		}
		foreach ( Lead::buckets( $visitor, $day ) as $bucket ) {
			if ( ! $limits->allow( $bucket[0], $bucket[1], 86400 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Saves a lead once per email and summary in this request.
	 *
	 * @param array<string,mixed> $lead
	 * @return string `ok`, `invalid`, `limit`, or `failed`.
	 */
	public function submit( array $lead ): string {
		$clean = Lead::clean( $lead );
		if ( null === $clean ) {
			return 'invalid';
		}
		$key = strtolower( $clean['email'] ) . "\0" . $clean['summary'];
		if ( isset( $this->done[ $key ] ) ) {
			return 'ok';
		}
		if ( ! self::withinLimit( $this->plugin->limits(), Limits::visitor() ) ) {
			return 'limit';
		}
		$id     = $this->insert( $clean );
		$mailed = $this->mail( $clean );
		if ( $id <= 0 && ! $mailed ) {
			return 'failed';
		}
		$this->done[ $key ] = true;
		$clean['id']        = $id;
		if ( $id > 0 && $mailed ) {
			$this->plugin->db()->run( 'UPDATE ' . $this->plugin->db()->prefix() . 'leads SET mailed = 1 WHERE id = ?', array( $id ) );
		}
		if ( $id > 0 ) {
			/**
			 * Fires when the lead row has been stored. `id` is that row.
			 *
			 * @param array{name:string,email:string,summary:string,page:string,channel:string,id:int} $clean
			 */
			try {
				do_action( 'doorman_ai_lead_captured', $clean );
			} catch ( \Throwable $e ) {
				// The row is already stored. A listener must not skip forwarding or the success result.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Doorman.ai: a doorman_ai_lead_captured listener failed: ' . $e->getMessage() );
			}
			$forward = $clean;
			$this->plugin->defer( function () use ( $forward ): void {
				$this->forward( $forward );
			} );
		}
		return 'ok';
	}

	public function captured(): bool {
		return array() !== $this->done;
	}

	/**
	 * Tool handler for capture_lead.
	 *
	 * @param array<string,mixed> $args
	 * @param array<string,mixed> $context
	 * @return array<string,string>
	 */
	public function capture( array $args, array $context ): array {
		$page = Lead::page( (string) ( $args['page'] ?? '' ) );
		if ( '' === $page ) {
			$page = Lead::page( (string) ( $context['page'] ?? '' ) );
		}
		// In chat, the address must be one the visitor typed. Voice has no typed text to compare with.
		if ( isset( $context['user_text'] ) && is_string( $context['user_text'] ) && ! Lead::emailWasGiven( (string) ( $args['email'] ?? '' ), $context['user_text'] ) ) {
			return array( 'message' => 'That email does not appear in the visitor\'s own words. Ask them to type it, and wait. Do not invent an email, and do not say it was passed on.' );
		}
		$result = $this->submit(
			array(
				'name'    => $args['name'] ?? '',
				'email'   => $args['email'] ?? '',
				'summary' => $args['summary'] ?? '',
				'page'    => $page,
				'channel' => (string) ( $context['channel'] ?? 'web' ),
			)
		);
		if ( 'ok' === $result ) {
			return array( 'message' => 'The lead was passed to the site owner. Tell the visitor the team will follow up by email. Do not ask for the same details again.' );
		}
		if ( 'limit' === $result ) {
			return array( 'message' => 'The lead was not saved because too many were sent today. Say they can use the contact page or try again tomorrow. Do not say it was passed on.' );
		}
		if ( 'invalid' === $result ) {
			return array( 'message' => 'The lead was not saved. A name, a valid email address, and a short summary are required. Ask for whatever is missing. Do not say it was passed on.' );
		}
		return array( 'message' => 'The lead could not be saved just now. Apologize and point them to the contact page. Do not say it was passed on.' );
	}

	public function adminAfter(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rows = $this->recent();
		if ( ! $rows && ! $this->wantsEnabled() ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recent leads', 'doorman-ai' ) . '</h2>';
		echo '<p>' . esc_html__( 'Name, email, and summary collected by the assistant after the visitor confirmed. At most 5 per visitor and 50 for the whole site each day.', 'doorman-ai' );
		if ( $rows ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=doorman_ai_leads_export' ), 'doorman_ai_leads_export' );
			echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Export CSV', 'doorman-ai' ) . '</a>';
		}
		echo '</p>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'None yet.', 'doorman-ai' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr>';
		foreach ( array( __( 'When', 'doorman-ai' ), __( 'Name', 'doorman-ai' ), __( 'Email', 'doorman-ai' ), __( 'Summary', 'doorman-ai' ), __( 'Page', 'doorman-ai' ), __( 'Emailed', 'doorman-ai' ), '' ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$at   = (int) ( $row['created_at'] ?? 0 );
			$page = Lead::page( (string) ( $row['page'] ?? '' ) );
			$id   = (int) ( $row['id'] ?? 0 );
			$drop = wp_nonce_url( admin_url( 'admin-post.php?action=doorman_ai_lead_delete&id=' . $id ), 'doorman_ai_lead_delete_' . $id );
			echo '<tr>';
			echo '<td>' . esc_html( $at ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at ) : '' ) . '</td>';
			echo '<td>' . esc_html( (string) ( $row['name'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $row['email'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $row['summary'] ?? '' ) ) . '</td>';
			echo '<td>' . ( '' !== $page ? '<a href="' . esc_url( $page ) . '">' . esc_html( $page ) . '</a>' : '' ) . '</td>';
			echo '<td>' . esc_html( '1' === (string) ( $row['mailed'] ?? '' ) ? __( 'Yes', 'doorman-ai' ) : __( 'No', 'doorman-ai' ) ) . '</td>';
			echo '<td><a href="' . esc_url( $drop ) . '">' . esc_html__( 'Delete', 'doorman-ai' ) . '</a></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	public function deleteLead(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'doorman-ai' ) );
		}
		// The id is part of the nonce action, so it is read first and the nonce then binds it.
		$id = isset( $_REQUEST['id'] ) ? absint( wp_unslash( $_REQUEST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		check_admin_referer( 'doorman_ai_lead_delete_' . $id );
		if ( $id > 0 ) {
			$this->plugin->db()->run( 'DELETE FROM ' . $this->plugin->db()->prefix() . 'leads WHERE id = ?', array( $id ) );
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=doorman-ai' ) );
		exit;
	}

	public function exportLeads(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'doorman-ai' ) );
		}
		check_admin_referer( 'doorman_ai_leads_export' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=doorman-ai-leads.csv' );
		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}
		fputcsv( $out, array( 'id', 'created_at', 'name', 'email', 'summary', 'page', 'channel', 'emailed' ) );
		foreach ( $this->plugin->db()->all( 'SELECT id, name, email, summary, page, channel, mailed, created_at FROM ' . $this->plugin->db()->prefix() . 'leads ORDER BY id DESC LIMIT 5000' ) as $row ) {
			$created = (int) ( $row['created_at'] ?? 0 );
			fputcsv(
				$out,
				array(
					(string) ( $row['id'] ?? '' ),
					$created ? gmdate( 'c', $created ) : '',
					self::csv( (string) ( $row['name'] ?? '' ) ),
					self::csv( (string) ( $row['email'] ?? '' ) ),
					self::csv( (string) ( $row['summary'] ?? '' ) ),
					self::csv( (string) ( $row['page'] ?? '' ) ),
					self::csv( (string) ( $row['channel'] ?? '' ) ),
					'1' === (string) ( $row['mailed'] ?? '' ) ? 'yes' : 'no',
				),
				',',
				'"',
				''
			);
		}
		fclose( $out );
		exit;
	}

	/** @return array<int,array<string,mixed>> */
	private function recent(): array {
		return $this->plugin->db()->all( 'SELECT id, name, email, summary, page, channel, mailed, created_at FROM ' . $this->plugin->db()->prefix() . 'leads ORDER BY id DESC LIMIT 50' );
	}

	/** @param array{name:string,email:string,summary:string,page:string,channel:string} $lead */
	private function insert( array $lead ): int {
		global $wpdb;
		$ok = $this->plugin->db()->run(
			'INSERT INTO ' . $this->plugin->db()->prefix() . 'leads (name, email, summary, page, channel, mailed, created_at) VALUES (?, ?, ?, ?, ?, 0, ?)',
			array( $lead['name'], $lead['email'], $lead['summary'], $lead['page'], $lead['channel'], time() )
		);
		if ( false === $ok || (int) $ok < 1 ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/** @param array{name:string,email:string,summary:string,page:string,channel:string} $lead */
	private function mail( array $lead ): bool {
		if ( ! apply_filters( 'doorman_ai_lead_email', true, $lead ) ) {
			return false;
		}
		$site = $this->plugin->siteName();
		/* translators: 1: visitor's name, 2: site name */
		$subject = sprintf( __( 'New lead from %1$s via the %2$s assistant', 'doorman-ai' ), $lead['name'], $site );
		$lines   = array(
			__( 'A visitor asked the website assistant to pass this on to you.', 'doorman-ai' ),
			'',
			__( 'Name', 'doorman-ai' ) . ': ' . $lead['name'],
			__( 'Email', 'doorman-ai' ) . ': ' . $lead['email'],
			__( 'Summary', 'doorman-ai' ) . ': ' . $lead['summary'],
		);
		if ( '' !== $lead['page'] ) {
			$lines[] = __( 'Page', 'doorman-ai' ) . ': ' . $lead['page'];
		}
		$lines[] = '';
		$lines[] = __( 'The visitor typed these details in the chat or on a call; they have not been checked. Reply to them directly.', 'doorman-ai' );
		$name    = str_replace( array( "\r", "\n", '<', '>', '"', ',' ), '', $lead['name'] );
		return (bool) wp_mail( $this->recipient(), $subject, implode( "\n", $lines ), array( 'Reply-To: ' . $name . ' <' . $lead['email'] . '>' ) );
	}

	public function recipient(): string {
		$to = sanitize_email( $this->stored( 'recipient' ) );
		return '' !== $to ? $to : (string) get_option( 'admin_email' );
	}

	/**
	 * Webhook and form-plugin hooks. Failures here do not undo the saved lead.
	 *
	 * @param array{name:string,email:string,summary:string,page:string,channel:string,id?:int} $lead
	 */
	private function forward( array $lead ): void {
		try {
			$this->webhook( $lead );
		} catch ( \Throwable $e ) {
			// A webhook failure must not skip the form integrations below.
		}
		$hooks = array(
			'cf7'     => 'doorman_ai_lead_forward_contact_form_7',
			'wpforms' => 'doorman_ai_lead_forward_wpforms',
			'gravity' => 'doorman_ai_lead_forward_gravity_forms',
			'fluent'  => 'doorman_ai_lead_forward_fluent_forms',
		);
		foreach ( $hooks as $key => $hook ) {
			$id = $this->hookId( $key );
			if ( null === $id ) {
				continue;
			}
			try {
				do_action( $hook, $lead, $id );
			} catch ( \Throwable $e ) {
				// A listener must not skip the form storage below. A hash id is a string, and an
				// older callback that requires an int would throw before Flamingo can store the lead.
			}
			try {
				$this->tryForm( $key, $lead, $id );
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}

	/**
	 * Form id passed to a forwarding hook, or null when that integration is unset.
	 * A Contact Form 7 hash such as `4a448d5` or `0123456` stays a string. A legacy numeric id stays an int.
	 * The other form plugins are always ints.
	 *
	 * @return int|string|null
	 */
	private function hookId( string $key ): int|string|null {
		if ( 'cf7' === $key ) {
			$id = self::contactFormId( $this->stored( $key ) );
			if ( '' === $id ) {
				return null;
			}
			// Casting `0123456` to int would drop the zero before hash lookup.
			if ( ctype_digit( $id ) && ! str_starts_with( $id, '0' ) ) {
				return (int) $id;
			}
			return $id;
		}
		$id = (int) $this->stored( $key );
		return $id > 0 ? $id : null;
	}

	/** @param array{name:string,email:string,summary:string,page:string,channel:string} $lead */
	private function webhook( array $lead ): void {
		$url = esc_url_raw( $this->stored( 'webhook' ), array( 'https' ) );
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}
		$payload = apply_filters(
			'doorman_ai_lead_webhook_payload',
			array(
				'name'       => $lead['name'],
				'email'      => $lead['email'],
				'summary'    => $lead['summary'],
				'page'       => $lead['page'],
				'channel'    => $lead['channel'],
				'created_at' => gmdate( 'c' ),
				'site'       => home_url( '/' ),
			),
			$lead
		);
		if ( ! is_array( $payload ) ) {
			return;
		}
		// No redirects: a 307 from the https address to a public http address would resend the body.
		// wp_safe_remote_post also refuses private and loopback addresses.
		wp_safe_remote_post(
			$url,
			array(
				'timeout'     => 8,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( $payload ),
			)
		);
	}

	/** @param array{name:string,email:string,summary:string,page:string,channel:string} $lead */
	private function tryForm( string $key, array $lead, int|string $id ): void {
		if ( 'cf7' === $key ) {
			if ( ! class_exists( '\WPCF7_ContactForm' ) || ! class_exists( '\Flamingo_Inbound_Message' ) ) {
				return;
			}
			$form = self::contactForm( (string) $id );
			if ( $form ) {
				\Flamingo_Inbound_Message::add(
					array(
						'channel'    => 'doorman-ai',
						'subject'    => mb_substr( $lead['summary'], 0, 200 ),
						'from'       => $lead['email'],
						'from_name'  => $lead['name'],
						'from_email' => $lead['email'],
						'fields'     => array(
							'your-name'    => $lead['name'],
							'your-email'   => $lead['email'],
							'your-message' => $lead['summary'],
						),
						'meta'       => array( 'doorman_ai_lead' => true ),
					)
				);
			}
			return;
		}
		$form_id = (int) $id;
		if ( $form_id <= 0 ) {
			return;
		}
		if ( 'wpforms' === $key && function_exists( 'wpforms' ) ) {
			$fields = apply_filters( 'doorman_ai_lead_wpforms_fields', array(), $lead, $form_id );
			if ( is_array( $fields ) && $fields && isset( wpforms()->entry ) ) {
				wpforms()->entry->add(
					array(
						'form_id' => $form_id,
						'fields'  => $fields,
					)
				);
			}
			return;
		}
		if ( 'gravity' === $key && class_exists( '\GFAPI' ) ) {
			$fields = apply_filters( 'doorman_ai_lead_gravity_entry', array(), $lead, $form_id );
			if ( is_array( $fields ) && $fields ) {
				\GFAPI::add_entry( array_merge( array( 'form_id' => $form_id ), $fields ) );
			}
			return;
		}
		if ( 'fluent' === $key && function_exists( 'wpFluent' ) ) {
			$fields = apply_filters( 'doorman_ai_lead_fluent_response', array(), $lead, $form_id );
			if ( is_array( $fields ) && $fields ) {
				wpFluent()->table( 'fluentform_submissions' )->insert(
					array(
						'form_id'    => $form_id,
						'response'   => wp_json_encode( $fields ),
						'source_url' => $lead['page'],
						'created_at' => current_time( 'mysql', true ),
						'updated_at' => current_time( 'mysql', true ),
					)
				);
			}
		}
	}

	/** Stops a cell that starts with =, +, -, or @ from being read as a formula. */
	private static function csv( string $value ): string {
		if ( preg_match( '/^[=+\-@]/', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
