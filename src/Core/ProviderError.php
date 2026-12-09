<?php
declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The AI provider refused or failed a request. Carries the HTTP status and a short piece of the body,
 * so the host can tell an empty balance from a bad key or a passing outage.
 */
final class ProviderError extends \RuntimeException {

	/** Every request fails until the site owner fixes something. */
	public const LASTING = array( 'credit', 'key', 'model' );

	private string $detail;
	private string $kind;

	public function __construct( private ?int $httpStatus, string $body = '', private string $host = '' ) {
		// Classified from the whole body: a long message can push the error code past the stored start.
		$this->kind   = self::classify( $httpStatus, $body );
		$this->detail = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $body ) ), 0, 300 );
		parent::__construct( 'The AI provider returned ' . ( $httpStatus ?? 'no response' ) . '.' );
	}

	public function httpStatus(): ?int {
		return $this->httpStatus;
	}

	/** The start of the provider's own error message, whitespace folded. It may be empty. */
	public function detail(): string {
		return $this->detail;
	}

	public function host(): string {
		return $this->host;
	}

	public function kind(): string {
		return $this->kind;
	}

	/**
	 * What kind of failure a provider response is:
	 * `credit` (out of credit or quota), `key` (key refused), `model` (model unknown),
	 * `rate` (too many requests), `server` (5xx), `unreachable` (no response), or `request` (any other refusal).
	 */
	public static function classify( ?int $status, string $body = '' ): string {
		if ( null === $status || 0 === $status ) {
			return 'unreachable';
		}
		$body = strtolower( $body );
		// OpenAI reports an empty balance as 429 insufficient_quota; others put it in a 403 or 400 body.
		if ( 402 === $status || ( $status >= 400 && $status < 500 && preg_match( '/insufficient[_ ]quota|credits?\b|\bbalance\b|billing|payment|spending limit|exceeded your (current )?quota/', $body ) ) ) {
			return 'credit';
		}
		if ( 401 === $status || 403 === $status ) {
			return 'key';
		}
		if ( 404 === $status || ( in_array( $status, array( 400, 422 ), true ) && preg_match( '/\bmodel\b[^\n]{0,80}?\b(not found|does not exist|doesn\'t exist|unknown|invalid|not available|not supported|deprecated|retired)|\b(unknown|invalid|no such) model\b/', $body ) ) ) {
			return 'model';
		}
		if ( 429 === $status ) {
			return 'rate';
		}
		if ( $status >= 500 ) {
			return 'server';
		}
		return 'request';
	}
}
