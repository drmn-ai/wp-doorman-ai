<?php
declare(strict_types=1);

use DoormanAi\Core\ChatBrain;
use DoormanAi\Core\Conversations;
use DoormanAi\Core\Http;
use DoormanAi\Core\Knowledge;

/** Records each request and answers from a queue. */
final class FakeProvider implements Http {
	/** @var array<int,array<string,mixed>> */
	public array $sent = array();
	/** @var array<int,array<string,string>> */
	public array $headers = array();

	/** @param array<int,array{status:int,body:string}> $answers */
	public function __construct( public array $answers ) {}

	public function safeGet( string $url, int $max_bytes = 262144 ): ?array {
		return null;
	}

	public function postJson( string $url, array $headers, array $json, int $timeout = 40 ): ?array {
		$this->sent[]    = $json;
		$this->headers[] = $headers;
		return array_shift( $this->answers );
	}
}

final class NoKnowledge implements Knowledge {
	public function overview(): string {
		return 'A test shop.';
	}

	public function search( string $query, int $limit = 4 ): array {
		return array();
	}
}

$ok = static fn( string $text, string $finish = 'stop' ) => array(
	'status' => 200,
	'body'   => json_encode( array( 'choices' => array( array( 'message' => array( 'content' => $text ), 'finish_reason' => $finish ) ) ) ),
);
$brain = static fn( FakeProvider $http, array $settings ) => new ChatBrain( $http, new NoKnowledge(), $settings + array( 'api_key' => 'k', 'model' => 'grok-4.7', 'base_url' => 'https://api.x.ai/v1' ) );
$ask   = array( array( 'role' => 'user', 'content' => 'Hi' ) );

// Reply length cap (and low reasoning effort on xAI).
$http = new FakeProvider( array( $ok( 'Hello.' ) ) );
check( 'Hello.' === $brain( $http, array( 'max_reply_tokens' => 1500 ) )->reply( $ask, array() ), 'a capped reply comes back as written' );
check( 1500 === ( $http->sent[0]['max_tokens'] ?? null ), 'xAI gets the cap as max_tokens' );
check( 'low' === ( $http->sent[0]['reasoning_effort'] ?? null ), 'Grok on xAI reasons at low effort' );

$http = new FakeProvider( array( $ok( 'Hello.' ) ) );
$brain( $http, array( 'max_reply_tokens' => 800, 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-5' ) )->reply( $ask, array() );
check( 800 === ( $http->sent[0]['max_completion_tokens'] ?? null ) && ! isset( $http->sent[0]['max_tokens'] ), 'OpenAI gets the cap as max_completion_tokens' );
check( ! isset( $http->sent[0]['reasoning_effort'] ), 'other providers get no reasoning effort' );

$http = new FakeProvider( array( $ok( 'Hello.' ) ) );
$brain( $http, array( 'max_reply_tokens' => 0, 'base_url' => 'https://openrouter.ai/api/v1', 'model' => 'some/model' ) )->reply( $ask, array() );
check( array( 'model', 'messages' ) === array_keys( $http->sent[0] ), 'a cap of 0 and another provider send only the model and messages' );

$http  = new FakeProvider( array( array( 'status' => 400, 'body' => '{"error":"unknown field"}' ), $ok( 'Hello.' ) ) );
$reply = $brain( $http, array( 'max_reply_tokens' => 1500 ) )->reply( $ask, array() );
check( 'Hello.' === $reply && 2 === count( $http->sent ), 'a provider that refuses the cap is asked once more' );
check( ! isset( $http->sent[1]['max_tokens'] ) && ! isset( $http->sent[1]['reasoning_effort'] ), 'the second request leaves the cap out' );

$http = new FakeProvider( array( array( 'status' => 402, 'body' => '{}' ) ) );
try {
	$brain( $http, array( 'max_reply_tokens' => 1500 ) )->reply( $ask, array() );
	$threw = false;
} catch ( \RuntimeException $e ) {
	$threw = str_contains( $e->getMessage(), '402' );
}
check( $threw && 1 === count( $http->sent ), 'an out-of-credit answer is not retried' );

$http = new FakeProvider( array( $ok( 'A long answer that stops', 'length' ) ) );
check( 'A long answer that stops …' === $brain( $http, array( 'max_reply_tokens' => 10 ) )->reply( $ask, array() ), 'a reply cut off by the cap ends with an ellipsis' );
$http = new FakeProvider( array( $ok( '', 'length' ) ) );
check( '' === $brain( $http, array( 'max_reply_tokens' => 10 ) )->reply( $ask, array() ), 'a reply with nothing left after the cap is empty, so the site\'s fallback line is used' );

$http = new FakeProvider( array( array( 'status' => 200, 'body' => '{"choices":[]}' ) ) );
try {
	$brain( $http, array() )->reply( $ask, array() );
	$kind = '';
} catch ( \DoormanAi\Core\ProviderError $e ) {
	$kind = $e->kind();
}
check( 'request' === $kind, 'an answer with no text, not cut by the cap, is a provider failure' );

// The validator's test messages.
check( Conversations::isTestMessage( 'Validator test message. Please ignore.' ), 'the validator\'s test message is recognised' );
check( Conversations::isTestMessage( 'Validator test message, changed. Please ignore.' ), 'its edited test message is recognised' );
check( ! Conversations::isTestMessage( 'Where is my order? Validator test message. Please ignore.' ), 'a real question that quotes it is not' );
check( ! Conversations::isTestMessage( "Validator test message. Please ignore.\nAlso, what are your hours?" ), 'a test line followed by a question is not' );
check( ! Conversations::isTestMessage( 'Validator test message' ), 'the opening words alone are not' );
check( Conversations::isTestMessage( '', array( 'validator_test' => 'data only' ) ), 'a data-only message marked validator_test is recognised' );
check( ! Conversations::isTestMessage( '', array( 'order' => '1234' ) ), 'a data-only message without the mark is not' );
check( ! Conversations::isTestMessage( 'Where is order 1234?', array( 'validator_test' => true ) ), 'a real question with the mark in its data is not' );
