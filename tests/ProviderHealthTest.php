<?php
/**
 * Provider outage isolation, with no WordPress.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

use DoormanAi\Core\Voice;
use DoormanAi\WordPress\ProviderHealth;

$isolates = new ReflectionMethod( ProviderHealth::class, 'isolatesProvider' );
$isolates->setAccessible( true );

$blocked = static function ( string $provider, string $cap, string $host, array $caps ) use ( $isolates ): bool {
	return (bool) $isolates->invoke( null, $provider, $cap, $host, $caps );
};

check( $blocked( Voice::PROVIDER_DEEPGRAM, 'text', 'api.deepgram.com', array( 'voice' ) ), 'a chat reply leaves an active Deepgram voice outage alone' );
check( ! $blocked( Voice::PROVIDER_DEEPGRAM, 'text', 'api.deepgram.com', array() ), 'a chat reply can recover after voice was turned off' );
check( ! $blocked( Voice::PROVIDER_DEEPGRAM, 'text', 'api.deepgram.com', array( 'text', 'voice' ) ), 'a chat reply can clear chat when both capabilities are down' );
check( $blocked( Voice::PROVIDER_DEEPGRAM, 'voice', 'api.x.ai', array( 'text' ) ), 'a Deepgram grant does not clear a chat outage on another host' );
check( ! $blocked( Voice::PROVIDER_XAI, 'text', 'api.deepgram.com', array( 'voice' ) ), 'xAI still shares one key, so chat and voice recover together' );
