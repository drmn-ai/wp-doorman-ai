<?php
/**
 * Passes each reply through, and tells ProviderHealth whether the AI provider answered.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\Brain;
use DoormanAi\Core\ProviderError;

final class WatchedBrain implements Brain {

	/** @param bool $connected False when no API key is set: the canned reply then says nothing about the provider. */
	public function __construct( private Brain $inner, private ProviderHealth $health, private bool $connected = true ) {}

	public function reply( array $messages, array $context ): string {
		$channel = (string) ( $context['channel'] ?? 'web' );
		try {
			$text = $this->inner->reply( $messages, $context );
		} catch ( ProviderError $e ) {
			$this->health->failed( $e, $channel );
			throw $e;
		}
		if ( $this->connected && '' !== trim( $text ) ) {
			$this->health->succeeded( $channel );
		}
		return $text;
	}
}
