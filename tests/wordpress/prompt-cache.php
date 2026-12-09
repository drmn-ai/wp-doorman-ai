<?php
/**
 * Checks prompt caching end to end on a throwaway WordPress with Doorman.ai active:
 * php tests/wordpress/prompt-cache.php /path/to/wordpress
 *
 * The AI provider is faked with pre_http_request, so no API key or credit is used. The test sets an
 * API key, turns the chat on and clears the token counts; use a site you don't mind changing.
 */

declare(strict_types=1);

use DoormanAi\WordPress\Plugin;
use DoormanAi\WordPress\Usage;

$wp_dir = $argv[1] ?? '';
if ( ! is_file( $wp_dir . '/wp-load.php' ) ) {
	fwrite( STDERR, "Usage: php tests/wordpress/prompt-cache.php /path/to/wordpress\n" );
	exit( 2 );
}
require $wp_dir . '/wp-load.php';
if ( ! class_exists( Usage::class ) ) {
	fwrite( STDERR, "Activate Doorman.ai 0.3.7 or later in that WordPress first.\n" );
	exit( 2 );
}

$failures = 0;
$count    = 0;
function check( bool $ok, string $name ): void {
	global $failures, $count;
	++$count;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
	if ( ! $ok ) {
		++$failures;
	}
}

$saved = get_option( Plugin::OPTION );
update_option( Plugin::OPTION, array_merge( (array) $saved, array( 'api_key' => 'test-key', 'base_url' => 'https://api.x.ai/v1', 'model' => 'grok-4.7', 'chat_enabled' => 1 ) ) );
delete_option( Usage::OPTION );
foreach ( array( 'chat_' . DoormanAi\WordPress\Limits::visitor(), 'replies_' . gmdate( 'Ymd' ) ) as $bucket ) {
	delete_transient( 'dai_lim_' . $bucket ); // Earlier runs may have used up the rate limits.
}

$calls = array();
$fake  = function ( $pre, $args, $url ) use ( &$calls ) {
	if ( ! str_contains( (string) $url, 'api.x.ai' ) ) {
		return $pre;
	}
	$calls[] = array(
		'headers' => (array) $args['headers'],
		'body'    => json_decode( (string) $args['body'], true ),
	);
	$turn = count( $calls );
	return array(
		'headers'  => array(),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'body'     => wp_json_encode(
			array(
				'choices' => array( array( 'message' => array( 'content' => "Answer {$turn}." ), 'finish_reason' => 'stop' ) ),
				'usage'   => array(
					'prompt_tokens'         => 1000 + 50 * $turn,
					'completion_tokens'     => 20,
					'prompt_tokens_details' => array( 'cached_tokens' => 1 === $turn ? 0 : 960 ),
				),
			)
		),
	);
};
add_filter( 'pre_http_request', $fake, 10, 3 );

$chat = function ( array $messages, ?string $id ) {
	$request = new WP_REST_Request( 'POST', '/' . Plugin::NAMESPACE . '/chat' );
	$request->set_header( 'Content-Type', 'application/json' );
	$body = array( 'messages' => $messages );
	if ( null !== $id ) {
		$body['conversation'] = $id;
	}
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request );
};

$id      = wp_generate_uuid4();
$history = array( array( 'role' => 'user', 'content' => 'What are your opening hours?' ) );
$first   = $chat( $history, $id );
$history[] = array( 'role' => 'assistant', 'content' => (string) ( $first->get_data()['reply'] ?? '' ) );
$history[] = array( 'role' => 'user', 'content' => 'Do you ship to Canada?' );
$second    = $chat( $history, $id );
$chat( array( array( 'role' => 'user', 'content' => 'Hello' ) ), wp_generate_uuid4() );
$chat( array( array( 'role' => 'user', 'content' => 'Hello' ) ), 'not a valid id!' );

check( 'Answer 1.' === ( $first->get_data()['reply'] ?? null ) && 'Answer 2.' === ( $second->get_data()['reply'] ?? null ), 'the chat answers through the faked provider' );
check( 4 === count( $calls ), 'four requests reached the provider' );
$conv = array_map( fn( $c ) => $c['headers']['x-grok-conv-id'] ?? null, $calls );
check( is_string( $conv[0] ) && $conv[0] === $conv[1], 'both messages of one chat carry the same conversation id' );
check( 1 === preg_match( '/^web-[0-9a-f]{32}$/', (string) $conv[0] ) && ! str_contains( (string) $conv[0], $id ), 'it is a hash, not the id the browser sent' );
check( is_string( $conv[2] ) && $conv[2] !== $conv[0], 'another chat gets another id' );
check( null === $conv[3], 'a malformed id sends no header' );
$a = $calls[0]['body']['messages'];
$b = $calls[1]['body']['messages'];
check( $a[0] === $b[0] && 'system' === $a[0]['role'], 'the instructions are byte for byte the same on both turns' );
check( $a[0] === $calls[2]['body']['messages'][0], 'and the same in another chat' );
check( $b[1] === $history[0] && $b[2] === $history[1], 'the earlier turn follows unchanged' );

$week = Usage::total( 7 );
check( 4 === $week['requests'] && 4500 === $week['prompt'] && 2880 === $week['cached'] && 80 === $week['reply'], 'tokens and cached tokens are counted per day' );

// Days older than 30 calendar days are dropped, even when fewer than 30 days have data.
$days                                                     = (array) get_option( Usage::OPTION );
$days[ gmdate( 'Ymd', time() - 40 * DAY_IN_SECONDS ) ]    = array( 'requests' => 1, 'prompt' => 1, 'cached' => 0, 'reply' => 1, 'reasoning' => 0 );
$days[ gmdate( 'Ymd', time() - 29 * DAY_IN_SECONDS ) ]    = array( 'requests' => 1, 'prompt' => 1, 'cached' => 0, 'reply' => 1, 'reasoning' => 0 );
update_option( Usage::OPTION, $days, false );
Usage::record( array( 'prompt' => 0, 'cached' => 0, 'reply' => 0, 'reasoning' => 0 ) );
$kept = array_keys( (array) get_option( Usage::OPTION ) );
check( ! in_array( gmdate( 'Ymd', time() - 40 * DAY_IN_SECONDS ), $kept, false ) && in_array( gmdate( 'Ymd', time() - 29 * DAY_IN_SECONDS ), $kept, false ), 'counts older than 30 days are dropped, the 30th day is kept' );
$days = (array) get_option( Usage::OPTION );
unset( $days[ gmdate( 'Ymd', time() - 29 * DAY_IN_SECONDS ) ] );
$days[ gmdate( 'Ymd' ) ]['requests'] -= 1;
update_option( Usage::OPTION, $days, false );

// The settings page shows the counts.
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) ( $admins[0] ?? 1 ) );
$status = ( new ReflectionMethod( DoormanAi\WordPress\Admin::class, 'usageRow' ) );
$status->setAccessible( true );
$row = $status->invoke( new DoormanAi\WordPress\Admin( Plugin::instance() ) );
check( str_contains( $row[2], '64%' ) && str_contains( $row[2], '2,880' ), 'the Status table shows the share read from the cache' );

// Long chats keep the same start for several turns.
$long = array();
for ( $i = 1; $i <= 17; $i++ ) {
	$long[] = array( 'role' => 1 === $i % 2 ? 'user' : 'assistant', 'content' => "Message {$i}" );
}
$calls = array();
$chat( $long, $id );
$long[] = array( 'role' => 'assistant', 'content' => 'Message 18' );
$long[] = array( 'role' => 'user', 'content' => 'Message 19' );
$chat( $long, $id );
$m1 = array_column( array_slice( $calls[0]['body']['messages'], 1 ), 'content' );
$m2 = array_column( array_slice( $calls[1]['body']['messages'], 1 ), 'content' );
check( 'Message 7' === $m1[0] && 'Message 7' === $m2[0], 'a long chat starts at the same message on consecutive turns' );

remove_filter( 'pre_http_request', $fake, 10 );
update_option( Plugin::OPTION, $saved );
delete_option( Usage::OPTION );
echo "{$count} checks, {$failures} failed\n";
exit( $failures ? 1 : 0 );
