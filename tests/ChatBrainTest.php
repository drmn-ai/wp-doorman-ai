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

// Capability tools: the model calls one, the result goes back, the final text is the reply.
$tool_reply = static function ( string $name, string $arguments, string $id = 'call_1' ): array {
	return array(
		'status' => 200,
		'body'   => (string) json_encode(
			array(
				'choices' => array(
					array(
						'message'       => array(
							'content'    => '',
							'tool_calls' => array(
								array(
									'id'       => $id,
									'type'     => 'function',
									'function' => array( 'name' => $name, 'arguments' => $arguments ),
								),
							),
						),
						'finish_reason' => 'tool_calls',
					),
				),
			)
		),
	);
};
$seen    = array();
$tools   = array(
	array(
		'name'   => 'lookup_product',
		'handle' => static function ( array $args ) use ( &$seen ): array {
			$seen[] = $args;
			return array(
				'price'  => '20.00',
				'action' => array(
					'type'       => 'add_to_cart',
					'label'      => 'Add Shirt',
					'product_id' => 5,
					'url'        => 'https://shop.example/?add-to-cart=5',
				),
			);
		},
	),
);
$actions = new \DoormanAi\Core\ActionList();
$http    = new FakeProvider( array( $tool_reply( 'lookup_product', '{"query":"shirt"}' ), $ok( 'The shirt is 20.' ) ) );
$reply   = $brain( $http, array( 'capability_tools' => static fn(): array => $tools ) )->reply(
	$ask,
	array( 'channel' => 'web', 'actions' => $actions )
);
check( 'The shirt is 20.' === $reply, 'a tool call is followed by the final reply' );
check( 'shirt' === ( $seen[0]['query'] ?? '' ), 'the tool receives the arguments the model sent' );
check( 'tool' === ( $http->sent[1]['messages'][3]['role'] ?? '' ) && str_contains( (string) ( $http->sent[1]['messages'][3]['content'] ?? '' ), '20.00' ), 'the tool result is sent back to the model' );
check( 5 === ( $actions->all()[0]['product_id'] ?? 0 ), 'the tool action is collected for the widget' );

$http  = new FakeProvider( array( array( 'status' => 400, 'body' => '{"error":"cap"}' ), $ok( 'The shirt is 20.' ) ) );
$reply = $brain( $http, array( 'capability_tools' => static fn(): array => $tools, 'max_reply_tokens' => 1500 ) )->reply( $ask, array() );
check( 'The shirt is 20.' === $reply && isset( $http->sent[1]['tools'] ) && ! isset( $http->sent[1]['max_tokens'] ), 'a provider that refuses the cap is asked again with the tools kept' );

$http  = new FakeProvider( array( array( 'status' => 400, 'body' => '{"error":"both"}' ), array( 'status' => 400, 'body' => '{"error":"tools"}' ), $ok( 'Hello.' ) ) );
$reply = $brain( $http, array( 'capability_tools' => static fn(): array => $tools, 'max_reply_tokens' => 1500 ) )->reply( $ask, array() );
check( 'Hello.' === $reply && isset( $http->sent[1]['tools'] ) && ! isset( $http->sent[2]['tools'] ), 'tools are dropped only after a retry without the cap is also refused' );

$http = new FakeProvider( array( $tool_reply( 'missing_tool', '{}' ), $ok( 'I cannot do that.' ) ) );
check( 'I cannot do that.' === $brain( $http, array( 'capability_tools' => static fn(): array => $tools ) )->reply( $ask, array() ), 'an unknown tool does not stop the reply' );
check( str_contains( (string) ( $http->sent[1]['messages'][3]['content'] ?? '' ), 'Unknown tool' ), 'the model is told the tool is unknown' );

$throwing = $tools;
$throwing[0]['handle'] = static function (): void {
	throw new RuntimeException( 'boom' );
};
$http = new FakeProvider( array( $tool_reply( 'lookup_product', '{}' ), $ok( 'Sorry.' ) ) );
check( 'Sorry.' === $brain( $http, array( 'capability_tools' => static fn(): array => $throwing ) )->reply( $ask, array() ), 'a tool that throws does not fail the reply' );
check( str_contains( (string) ( $http->sent[1]['messages'][3]['content'] ?? '' ), 'The tool failed.' ), 'the model is told the tool failed' );

$prompted = $brain( new FakeProvider( array() ), array( 'capability_prompt' => static fn(): array => array( 'Offer a human handoff.' ) ) );
$system   = $prompted->system( array( 'channel' => 'web' ) );
check( str_contains( $system, 'Offer a human handoff.' ) && strpos( $system, 'Offer a human handoff.' ) < strpos( $system, 'SITE INFORMATION' ), 'capability instructions sit in the cached prefix, before the site information' );
check( str_ends_with( $system, 'Reply in the language of the latest message.' ), 'capability instructions do not move the language line' );
