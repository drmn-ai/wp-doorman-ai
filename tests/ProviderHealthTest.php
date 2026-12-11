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

$retires = new ReflectionMethod( ProviderHealth::class, 'voiceOutageRetiresWithoutChat' );
$retires->setAccessible( true );
$retired = static function ( bool $ready, string $key, bool $broken, array $caps ) use ( $retires ): bool {
	return (bool) $retires->invoke( null, $ready, $key, $broken, $caps );
};

check( $retired( false, '', true, array( 'voice' ) ), 'turning Deepgram voice off closes a voice-only outage when chat has no key' );
check( ! $retired( true, '', true, array( 'voice' ) ), 'voice that is still offered keeps its outage' );
check( ! $retired( false, 'chat-key', true, array( 'voice' ) ), 'a chat key is left for the chat check to recover' );
check( ! $retired( false, '', true, array( 'text', 'voice' ) ), 'a chat outage stays when voice is only part of it' );
check( ! $retired( false, '', false, array( 'voice' ) ), 'a healthy assistant has nothing to retire' );
