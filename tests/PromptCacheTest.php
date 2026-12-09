<?php
declare(strict_types=1);

use DoormanAi\Core\ChatBrain;
use DoormanAi\Core\Knowledge;

/** Finds one page for any question, named after it, so the request shows where per-question pages go. */
final class EchoKnowledge implements Knowledge {
	public function overview(): string {
		return 'A test shop with a long overview that stays the same.';
	}

	public function search( string $query, int $limit = 4 ): array {
		return array(
			array(
				'title'   => 'Page for ' . $query,
				'url'     => 'https://shop.test/' . rawurlencode( $query ),
				'excerpt' => 'About ' . $query,
			),
		);
	}
}

$answer = static fn( array $usage = array() ) => array(
	'status' => 200,
	'body'   => json_encode(
		array(
			'choices' => array( array( 'message' => array( 'content' => 'Sure.' ), 'finish_reason' => 'stop' ) ),
			'usage'   => $usage,
		)
	),
);
$counted = new \ArrayObject();
$cache   = static fn( FakeProvider $http, array $settings = array() ) => new ChatBrain(
	$http,
	new EchoKnowledge(),
	$settings + array( 'api_key' => 'k', 'model' => 'grok-4.7', 'base_url' => 'https://api.x.ai/v1', 'site_name' => 'Shop', 'requests' => true ),
	static function ( array $tokens ) use ( $counted ): void {
		$counted->append( $tokens );
	}
);

// The start of every request is the same: instructions and site information, whatever the question.
$http = new FakeProvider( array( $answer(), $answer() ) );
$b    = $cache( $http );
$b->reply( array( array( 'role' => 'user', 'content' => 'Hours?' ) ), array( 'channel' => 'web' ) );
$b->reply(
	array(
		array( 'role' => 'user', 'content' => 'Hours?' ),
		array( 'role' => 'assistant', 'content' => 'Sure.' ),
		array( 'role' => 'user', 'content' => 'Returns?' ),
	),
	array( 'channel' => 'web' )
);
$first  = $http->sent[0]['messages'];
$second = $http->sent[1]['messages'];
check( $first[0] === $second[0] && 'system' === $first[0]['role'], 'the instructions are the same message on every call' );
check( ! str_contains( $first[0]['content'], 'PAGE:' ), 'per-question pages are not in the instructions on xAI' );
check( str_ends_with( $first[0]['content'], "A test shop with a long overview that stays the same.\n\nReply in the language of the latest message." ), 'on the website chat, only the language line follows the site information' );
check( 'Hours?' === $second[1]['content'] && 'Sure.' === $second[2]['content'], 'earlier messages follow the instructions unchanged' );
check( 'Returns?' === $second[3]['content'] && 'system' === $second[4]['role'] && str_contains( $second[4]['content'], 'Page for Returns?' ), 'the pages for this question go after the latest message' );
check( 5 === count( $second ), 'nothing else is added' );
check( array_slice( $first, 0, 2 ) === array_slice( $second, 0, 2 ), 'the next turn repeats the last one up to its latest message' );

// Providers not known to take a late system message keep the pages inside the instructions.
$http = new FakeProvider( array( $answer() ) );
$cache( $http, array( 'base_url' => 'https://openrouter.ai/api/v1', 'model' => 'x/y' ) )->reply( array( array( 'role' => 'user', 'content' => 'Hours?' ) ), array( 'channel' => 'web' ) );
check( 2 === count( $http->sent[0]['messages'] ) && str_contains( $http->sent[0]['messages'][0]['content'], 'Page for Hours?' ), 'other providers get the pages in the instructions as before' );

// Per-conversation details come after the site information, so the shared start stays shared.
$b      = $cache( new FakeProvider( array() ) );
$agent  = array( 'channel' => 'agent', 'agent' => 'Poppy', 'context' => array( 'locale' => 'fr' ), 'scopes' => array( 'orders:read' => 'your orders' ), 'granted' => array() );
$one    = $b->system( $agent );
$two    = $b->system( array( 'agent' => 'Other agent', 'context' => array( 'locale' => 'en' ), 'granted' => array( 'orders:read' ), 'account' => 'Order 12' ) + $agent );
$common = strlen( $one );
for ( $i = 0; $i < min( strlen( $one ), strlen( $two ) ); $i++ ) {
	if ( $one[ $i ] !== $two[ $i ] ) {
		$common = $i;
		break;
	}
}
check( str_contains( substr( $one, 0, $common ), 'SITE INFORMATION' ), 'agent conversations share everything up to the site information' );
check( str_contains( $one, 'Poppy' ) && str_contains( $two, 'Other agent' ) && str_contains( $two, 'Order 12' ), 'the agent, the user and the account are still there, after it' );

// Conversation id header, on xAI only, and only a well-formed one.
$http = new FakeProvider( array( $answer(), $answer(), $answer() ) );
$b    = $cache( $http );
$b->reply( array( array( 'role' => 'user', 'content' => 'Hi' ) ), array( 'conversation' => 'web-0123456789abcdef' ) );
$b->reply( array( array( 'role' => 'user', 'content' => 'Hi' ) ), array( 'conversation' => "bad id\nx" ) );
$b->reply( array( array( 'role' => 'user', 'content' => 'Hi' ) ), array() );
check( 'web-0123456789abcdef' === ( $http->headers[0]['x-grok-conv-id'] ?? null ), 'xAI gets the conversation id header' );
check( ! isset( $http->headers[1]['x-grok-conv-id'] ) && ! isset( $http->headers[2]['x-grok-conv-id'] ), 'a malformed or missing id sends no header' );
$http = new FakeProvider( array( $answer() ) );
$cache( $http, array( 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-5' ) )->reply( array( array( 'role' => 'user', 'content' => 'Hi' ) ), array( 'conversation' => 'web-0123456789abcdef' ) );
check( array( 'Authorization' ) === array_keys( $http->headers[0] ), 'other providers get no xAI header' );

// Token counts reach the counter, cached tokens included.
$counted->exchangeArray( array() );
$http    = new FakeProvider(
	array(
		$answer(
			array(
				'prompt_tokens'             => 1200,
				'completion_tokens'         => 40,
				'prompt_tokens_details'     => array( 'cached_tokens' => 1024 ),
				'completion_tokens_details' => array( 'reasoning_tokens' => 12 ),
			)
		),
		array( 'status' => 200, 'body' => '{"choices":[{"message":{"content":"Ok."},"finish_reason":"stop"}]}' ),
	)
);
$b = $cache( $http );
$b->reply( array( array( 'role' => 'user', 'content' => 'Hi' ) ), array() );
$b->reply( array( array( 'role' => 'user', 'content' => 'Hi' ) ), array() );
check( array( array( 'prompt' => 1200, 'cached' => 1024, 'reply' => 40, 'reasoning' => 12 ) ) === $counted->getArrayCopy(), 'cached tokens are counted, and an answer without usage counts nothing' );
$throws = new ChatBrain( new FakeProvider( array( $answer( array( 'prompt_tokens' => 5 ) ) ) ), new EchoKnowledge(), array( 'api_key' => 'k', 'model' => 'm', 'base_url' => 'https://api.x.ai/v1' ), static function (): void {
	throw new \RuntimeException( 'storage down' );
} );
check( 'Sure.' === $throws->reply( array( array( 'role' => 'user', 'content' => 'Hi' ) ), array() ), 'a failing counter never costs the reply' );

// The conversation window moves in steps.
$msgs = range( 1, 16 );
check( $msgs === ChatBrain::window( $msgs, 16, 6 ), 'up to the limit, everything is kept' );
check( range( 7, 17 ) === ChatBrain::window( range( 1, 17 ), 16, 6 ), 'one past the limit drops a whole step' );
check( range( 7, 22 ) === ChatBrain::window( range( 1, 22 ), 16, 6 ), 'the start stays put until the window is full again' );
check( range( 13, 23 ) === ChatBrain::window( range( 1, 23 ), 16, 6 ), 'then it moves by another step' );
$starts = array();
for ( $n = 17; $n <= 22; $n++ ) {
	$starts[] = ChatBrain::window( range( 1, $n ), 16, 6 )[0];
}
check( array( 7 ) === array_values( array_unique( $starts ) ), 'six turns in a row share the same start' );
