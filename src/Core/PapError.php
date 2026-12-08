<?php
declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

/**
 * A protocol error that maps to an HTTP status and a JSON body with an `error` code.
 */
final class PapError extends \RuntimeException {

	/** @var array<string,mixed> */
	private array $extra;

	/** @var array<string,string> */
	private array $headers;

	/**
	 * @param array<string,mixed>  $extra   Extra body fields, such as `conversation_id`.
	 * @param array<string,string> $headers Extra response headers, such as `Retry-After`.
	 */
	public function __construct( string $error, private int $status = 400, string $description = '', array $extra = array(), array $headers = array() ) {
		parent::__construct( $description, 0 );
		$this->error   = $error;
		$this->extra   = $extra;
		$this->headers = $headers;
	}

	private string $error;

	public function error(): string {
		return $this->error;
	}

	public function status(): int {
		return $this->status;
	}

	/** @return array<string,string> */
	public function headers(): array {
		return $this->headers;
	}

	/** @return array<string,mixed> */
	public function body(): array {
		$body = array( 'error' => $this->error );
		if ( '' !== $this->getMessage() ) {
			$body['error_description'] = $this->getMessage();
		}
		return $body + $this->extra;
	}

	public static function invalidSession( string $why = '' ): self {
		return new self( 'invalid_session', 400, $why );
	}

	public static function invalidRequest( string $why = '' ): self {
		return new self( 'invalid_request', 400, $why );
	}

	/** The site failed, not the request, such as a database that refused a write. */
	public static function serverError( string $why = '' ): self {
		return new self( 'server_error', 500, $why );
	}

	public static function notFound(): self {
		return new self( 'conversation_not_found', 404 );
	}
}
