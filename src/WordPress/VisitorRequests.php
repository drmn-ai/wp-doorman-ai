<?php
/**
 * Keeps and emails the requests visitors ask the assistant to pass on, such as booking a consultation.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

final class VisitorRequests {

	public const OPTION = 'doorman_ai_visitor_requests';
	private const KEEP  = 50;

	public function __construct( private Plugin $plugin ) {}

	/** Where requests go: the address in the settings, or the site's admin email. */
	public function recipient(): string {
		$to = sanitize_email( (string) $this->plugin->setting( 'requests_email' ) );
		return '' !== $to ? $to : (string) get_option( 'admin_email' );
	}

	/**
	 * Keeps the request and emails it to the site owner.
	 *
	 * @param array<string,string> $request Cleaned by VisitorRequest::clean().
	 * @return bool False when the visitor or the site sent too many requests today, or the request could be
	 *              neither emailed nor kept.
	 */
	public function submit( array $request ): bool {
		$limits = $this->plugin->limits();
		if ( ! $limits->allow( 'vreq_' . gmdate( 'Ymd' ) . '_' . Limits::visitor(), 3, DAY_IN_SECONDS )
			|| ! $limits->allow( 'vreq_' . gmdate( 'Ymd' ), 30, DAY_IN_SECONDS ) ) {
			return false;
		}
		$request['at']     = gmdate( 'c' );
		$request['mailed'] = $this->mail( $request ) ? '1' : '0';

		$all = (array) get_option( self::OPTION, array() );
		array_unshift( $all, $request );
		$kept = update_option( self::OPTION, array_slice( $all, 0, self::KEEP ), false );
		return $kept || '1' === $request['mailed']; // Kept nowhere: don't tell the visitor it was passed on.
	}

	/** @return array<int,array<string,string>> Newest first. */
	public function recent(): array {
		return array_values( array_filter( (array) get_option( self::OPTION, array() ), 'is_array' ) );
	}

	/** @param array<string,string> $r */
	private function mail( array $r ): bool {
		$site = $this->plugin->siteName();
		/* translators: 1: visitor's name, 2: site name */
		$subject = sprintf( __( 'New request from %1$s via the %2$s assistant', 'doorman-ai' ), $r['name'], $site );
		$lines   = array(
			__( 'A visitor asked the website assistant to pass this on to you.', 'doorman-ai' ),
			'',
			__( 'Name', 'doorman-ai' ) . ': ' . $r['name'],
			__( 'Contact', 'doorman-ai' ) . ': ' . $r['contact'],
			__( 'About', 'doorman-ai' ) . ': ' . $r['topic'],
			__( 'When', 'doorman-ai' ) . ': ' . $r['when'],
		);
		if ( '' !== $r['notes'] ) {
			$lines[] = __( 'Notes', 'doorman-ai' ) . ': ' . $r['notes'];
		}
		$lines[] = '';
		$lines[] = __( 'The visitor typed these details in the chat; they haven\'t been checked. Reply to them directly.', 'doorman-ai' );
		$headers = array();
		if ( is_email( $r['contact'] ) ) {
			$headers[] = 'Reply-To: ' . str_replace( array( "\r", "\n", '<', '>', '"', ',' ), '', $r['name'] ) . ' <' . $r['contact'] . '>';
		}
		return (bool) wp_mail( $this->recipient(), $subject, implode( "\n", $lines ), $headers );
	}
}
