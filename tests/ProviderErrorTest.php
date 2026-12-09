<?php
declare(strict_types=1);

use DoormanAi\Core\ChatBrain;
use DoormanAi\Core\ProviderError;

// What kind of failure each provider answer is, which decides whether admins are alerted at once.
check( 'credit' === ProviderError::classify( 402 ), '402 means out of credit' );
check( 'credit' === ProviderError::classify( 429, '{"error":{"code":"insufficient_quota"}}' ), 'a quota error is out of credit, not a rate limit' );
check( 'credit' === ProviderError::classify( 403, 'Your team has run out of credits' ), 'a 403 about credits is out of credit' );
check( 'key' === ProviderError::classify( 401 ), '401 means a bad key' );
check( 'key' === ProviderError::classify( 403, 'forbidden' ), '403 means a bad key' );
check( 'model' === ProviderError::classify( 404 ), '404 means the model is not there' );
check( 'model' === ProviderError::classify( 400, 'The model grok-9 does not exist' ), 'a 400 naming the model means the model is not there' );
check( 'request' === ProviderError::classify( 400, 'unknown field' ), 'any other 400 is a bad request' );
check( 'rate' === ProviderError::classify( 429, 'slow down' ), '429 is a rate limit' );
check( 'server' === ProviderError::classify( 503 ), '5xx is the provider having trouble' );
check( 'unreachable' === ProviderError::classify( null ), 'no answer means unreachable' );
check( in_array( ProviderError::classify( 402 ), ProviderError::LASTING, true ) && ! in_array( 'server', ProviderError::LASTING, true ), 'credit, key and model failures last; server trouble may pass' );

// ChatBrain says which provider failed and how.
$http = new FakeProvider( array( array( 'status' => 402, 'body' => "{\"error\":\n  \"Your team has no credits left\"}" ) ) );
try {
	( new ChatBrain( $http, new NoKnowledge(), array( 'api_key' => 'k', 'model' => 'grok-4.7', 'base_url' => 'https://api.x.ai/v1' ) ) )->reply( array( array( 'role' => 'user', 'content' => 'Hi' ) ), array() );
	check( false, 'a 402 throws a ProviderError' );
} catch ( ProviderError $e ) {
	check( 402 === $e->httpStatus() && 'credit' === $e->kind() && 'api.x.ai' === $e->host(), 'a 402 throws a ProviderError naming the host and the kind' );
	check( ! str_contains( $e->detail(), "\n" ) && str_contains( $e->detail(), 'no credits left' ), 'the provider\'s words are kept on one line' );
}
check( 'model' === ProviderError::classify( 400, 'The model grok-4.7 does not exist or your team does not have access to it.' ), 'a dotted model name is still a missing model' );
$long = new ProviderError( 429, '{"error":{"message":"' . str_repeat( 'Please try again in a little while. ', 20 ) . '","code":"insufficient_quota"}}', 'api.openai.com' );
check( 'credit' === $long->kind() && mb_strlen( $long->detail() ) <= 300, 'a quota code after a long message is still out of credit, and the kept text stays short' );
