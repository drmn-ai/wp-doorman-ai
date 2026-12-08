<?php
declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/**
 * A request a website visitor asks the assistant to pass on to the site owner, such as
 * booking a consultation. The model writes it as a last line of the form
 * [[request: {"name":"…","contact":"…","topic":"…","when":"…","notes":"…"}]]
 * once the visitor has confirmed the details; the host sends it and strips the line.
 */
final class VisitorRequest {

	private const FIELDS = array(
		'name'    => 100,
		'contact' => 200,
		'topic'   => 500,
		'when'    => 300,
		'notes'   => 1000,
	);

	/**
	 * Splits a reply into the text for the visitor and the request, if it holds a valid one.
	 * Any request line is removed from the text, valid or not. `marker` says whether there was one,
	 * so a reply that promised to pass on a request it couldn't read can be corrected.
	 *
	 * @return array{text:string,request:?array<string,string>,marker:bool}
	 */
	public static function extract( string $reply ): array {
		$request = null;
		$marker  = false;
		$text    = preg_replace_callback(
			'/\[\[\s*request\s*:(.*?)\]\]/is',
			static function ( array $m ) use ( &$request, &$marker ): string {
				$marker = true;
				if ( null === $request ) {
					$request = self::clean( json_decode( trim( $m[1] ), true ) );
				}
				return '';
			},
			$reply
		);
		// A reply cut off by the length cap can stop inside a request line, with no closing brackets.
		$text = preg_replace_callback(
			'/\[\[\s*request\s*:.*$/is',
			static function () use ( &$marker ): string {
				$marker = true;
				return '';
			},
			(string) $text
		);
		return array(
			'text'    => trim( (string) $text ),
			'request' => $request,
			'marker'  => $marker,
		);
	}

	/**
	 * Keeps the known fields, trimmed and capped, and checks there is a name and a way to reply.
	 *
	 * @param mixed $data
	 * @return array<string,string>|null
	 */
	public static function clean( $data ): ?array {
		if ( ! is_array( $data ) ) {
			return null;
		}
		$out = array();
		foreach ( self::FIELDS as $field => $max ) {
			$value         = is_scalar( $data[ $field ] ?? null ) ? (string) $data[ $field ] : '';
			$value         = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value ) );
			$out[ $field ] = mb_substr( $value, 0, $max );
		}
		if ( '' === $out['name'] || ! self::contactable( $out['contact'] ) ) {
			return null;
		}
		return $out;
	}

	/** An email address, or a phone number of 7 to 15 digits. */
	public static function contactable( string $contact ): bool {
		if ( false !== filter_var( $contact, FILTER_VALIDATE_EMAIL ) ) {
			return true;
		}
		$digits = (string) preg_replace( '/\D+/', '', $contact );
		return (bool) preg_match( '/^\+?[\d\s().\-]+$/', $contact ) && strlen( $digits ) >= 7 && strlen( $digits ) <= 15;
	}

	/**
	 * The assistant's instructions for taking requests on the website chat.
	 *
	 * @param string $ask What the site owner wants asked; empty for the default.
	 * @return array<int,string>
	 */
	public static function instructions( string $ask ): array {
		$ask = '' !== trim( $ask ) ? trim( $ask ) : 'what it is about, whether they prefer to meet in person or online, and when suits them';
		return array(
			'You can pass a request from the visitor to the site owner, such as booking a consultation or asking to be contacted. You cannot book, confirm, or promise anything: the site owner replies to them directly.',
			"When a visitor wants that, help them in a short, friendly way. Ask one or two questions at a time for: their name, an email address or phone number to reply to, and {$ask}. Skip what they already told you.",
			'Then read the details back in one short message and ask them to confirm.',
			'Only after the visitor clearly confirms, reply with one short sentence saying you have passed it on and the site owner will get back to them, and end that reply with this exact line, filled in with their details as JSON: [[request: {"name":"","contact":"","topic":"","when":"","notes":""}]]',
			'Never write that line before they confirm, more than once for the same request, or for anything other than a request from this visitor.',
		);
	}
}
