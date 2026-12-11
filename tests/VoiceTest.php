<?php
/**
 * Voice provider selection, Deepgram token grants, and the widget session payload.
 */

declare(strict_types=1);

use DoormanAi\Core\ProviderError;
use DoormanAi\Core\Voice;

$tool = array(
	'type'        => 'function',
	'name'        => 'search_site',
	'description' => 'Search this website.',
	'parameters'  => array(
		'type'       => 'object',
		'properties' => array(
			'query' => array( 'type' => 'string' ),
		),
		'required'   => array( 'query' ),
	),
);

check( Voice::PROVIDER_XAI === Voice::provider( '' ), 'a missing voice provider is xAI' );
check( Voice::PROVIDER_XAI === Voice::provider( 'other' ), 'an unknown voice provider is xAI' );
check( Voice::PROVIDER_DEEPGRAM === Voice::provider( 'Deepgram' ), 'deepgram is recognized in any case' );

check( Voice::ready( 'xai', true, 'chat-key', 'api.x.ai', '' ), 'xAI voice is ready with its key and host' );
check( ! Voice::ready( 'xai', true, 'chat-key', 'api.openai.com', 'dg-key' ), 'xAI voice stays off on another chat host, even with a Deepgram key saved' );
check( ! Voice::ready( 'xai', true, '', 'api.x.ai', '' ), 'xAI voice needs the chat key' );
check( ! Voice::ready( 'xai', false, 'chat-key', 'api.x.ai', '' ), 'voice switched off is not ready' );
check( Voice::ready( '', true, 'chat-key', 'api.x.ai', '' ), 'an older install with no provider saved is still xAI voice' );
check( Voice::ready( 'deepgram', true, '', 'api.openai.com', 'dg-key' ), 'Deepgram voice needs only its own key, and chat can use another provider' );
check( ! Voice::ready( 'deepgram', true, 'chat-key', 'api.x.ai', '  ' ), 'Deepgram voice is not ready without its key' );

check( null === Voice::constantName(), 'the Deepgram constant is unset in this process' );
check( Voice::KEY_CONSTANT === 'DOORMAN_AI_DEEPGRAM_API_KEY', 'the wp-config.php constant has the documented name' );
check( 'stored' === Voice::apiKey( null, 'stored' ), 'without the constant, the saved Deepgram key is used' );
check( '' === Voice::apiKey( '', 'stored' ), 'an empty constant hides the saved key' );
check( 'from-config' === Voice::apiKey( 'from-config', 'stored' ), 'the constant overrides the saved key' );

$root = dirname( __DIR__ );
$constantFile = tempnam( sys_get_temp_dir(), 'dgvoice' );
file_put_contents(
	$constantFile,
	'<?php define("ABSPATH", ' . var_export( $root . '/', true ) . '); define("DOORMAN_AI_DEEPGRAM_API_KEY", "from-config"); require ' . var_export( $root . '/src/autoload.php', true ) . '; echo \\DoormanAi\\Core\\Voice::constantName(), "\\n", \\DoormanAi\\Core\\Voice::apiKey( (string) constant( \\DoormanAi\\Core\\Voice::constantName() ), "stored" );'
);
$constantOut = array();
$constantCode = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $constantFile ), $constantOut, $constantCode );
unlink( $constantFile );
check( 0 === $constantCode && array( 'DOORMAN_AI_DEEPGRAM_API_KEY', 'from-config' ) === $constantOut, 'defining DOORMAN_AI_DEEPGRAM_API_KEY in wp-config.php overrides the saved key' );

$grant = Voice::grantRequest( 'dg-secret' );
check( Voice::GRANT_URL === $grant['url'], 'the grant is requested from Deepgram auth' );
check( 'Token dg-secret' === $grant['headers']['Authorization'], 'the Deepgram key is sent as a Token header' );
check( array( 'ttl_seconds' => 30 ) === $grant['body'], 'the grant asks for the default 30 second token' );
check( ! str_contains( (string) json_encode( $grant['body'] ), 'dg-secret' ), 'the Deepgram key is not in the grant body' );

check( 'jwt-1' === Voice::grantToken( array( 'status' => 200, 'body' => '{"access_token":"jwt-1","expires_in":30}' ) ), 'a grant returns its access token' );
check( null === Voice::grantToken( array( 'status' => 200, 'body' => '{"expires_in":30}' ) ), 'a grant without an access token is refused' );
check( null === Voice::grantToken( array( 'status' => 200, 'body' => '{"access_token":""}' ) ), 'an empty access token is refused' );
check( null === Voice::grantToken( array( 'status' => 200, 'body' => '{"access_token":42}' ) ), 'a non-string access token is refused' );
check( null === Voice::grantToken( array( 'status' => 200, 'body' => 'not-json' ) ), 'a grant that is not JSON is refused' );
check( null === Voice::grantToken( null ), 'no grant response is refused' );
$denied = array( 'status' => 401, 'body' => '{"err_msg":"Invalid credentials"}' );
check( null === Voice::grantToken( $denied ), 'a refused grant has no token' );
$deniedError = new ProviderError( $denied['status'], $denied['body'], 'api.deepgram.com' );
check( 'key' === $deniedError->kind() && 'api.deepgram.com' === $deniedError->host(), 'a refused Deepgram grant is a bad key at api.deepgram.com' );
check( 'unreachable' === ( new ProviderError( null, '', 'api.deepgram.com' ) )->kind(), 'a grant with no response is unreachable' );

check( 'secret-value' === Voice::xaiToken( array( 'status' => 200, 'body' => '{"value":"secret-value"}' ) ), 'an xAI client secret is the value field' );
check( null === Voice::xaiToken( array( 'status' => 401, 'body' => '{"value":"nope"}' ) ), 'a refused xAI secret is not a token' );
check( null === Voice::xaiToken( array( 'status' => 200, 'body' => '{}' ) ), 'an xAI response without value is not a token' );

$xai = Voice::clientConfig(
	array(
		'provider'     => 'xai',
		'token'        => 'xai-token',
		'max_minutes'  => 5,
		'chat_host'    => 'api.x.ai',
		'voice_model'  => 'grok-voice-latest',
		'voice_name'   => 'eve',
		'instructions' => 'Be brief.',
		'tools'        => array( $tool ),
		'greeting'     => 'Hello',
		'chat_api_key' => 'chat-secret',
	)
);
check( array( 'url', 'token', 'max_seconds', 'session' ) === array_keys( $xai ), 'an xAI session keeps its original keys' );
check( 'wss://api.x.ai/v1/realtime?model=grok-voice-latest' === $xai['url'], 'the xAI socket URL is unchanged' );
check( 'xai-token' === $xai['token'] && 300 === $xai['max_seconds'], 'the xAI token and five minute cap are unchanged' );
check( 'eve' === $xai['session']['voice'] && 'Be brief.' === $xai['session']['instructions'], 'the xAI voice name and instructions are unchanged' );
check( array( 'type' => 'server_vad' ) === $xai['session']['turn_detection'], 'xAI still uses server voice activity detection' );
check( 24000 === $xai['session']['audio']['input']['format']['rate'] && 24000 === $xai['session']['audio']['output']['format']['rate'], 'xAI audio stays 24 kHz PCM' );
check( $tool === $xai['session']['tools'][0], 'xAI tools are passed through, including type' );
check( ! str_contains( (string) json_encode( $xai ), 'chat-secret' ), 'the chat key is not in an xAI voice session' );

$deepgram = Voice::clientConfig(
	array(
		'provider'       => 'deepgram',
		'token'          => 'jwt-1',
		'max_minutes'    => 5,
		'region'         => 'eu',
		'instructions'   => 'Be brief.',
		'tools'          => array( $tool ),
		'greeting'       => 'Hello there',
		'listen_model'   => 'nova-3',
		'think_provider' => 'open_ai',
		'think_model'    => 'gpt-4o-mini',
		'speak_model'    => 'aura-2-thalia-en',
		'chat_api_key'   => 'chat-secret',
	)
);
check( 'deepgram' === $deepgram['provider'], 'a Deepgram session names its provider' );
check( 'wss://api.eu.deepgram.com/v1/agent/converse' === $deepgram['url'], 'the EU region uses the EU Voice Agent socket' );
check( array( 'bearer', 'jwt-1' ) === $deepgram['protocols'], 'the browser connects with the bearer subprotocol and the short-lived token' );
check( 300 === $deepgram['max_seconds'] && ! isset( $deepgram['session'] ), 'Deepgram keeps the call cap and does not use an xAI session' );
$settings = $deepgram['settings'];
check( 'Settings' === $settings['type'], 'the Deepgram payload is a Settings message' );
check( 'linear16' === $settings['audio']['input']['encoding'] && 24000 === $settings['audio']['input']['sample_rate'], 'input audio matches the widget microphone' );
check( 'linear16' === $settings['audio']['output']['encoding'] && 24000 === $settings['audio']['output']['sample_rate'] && 'none' === $settings['audio']['output']['container'], 'output audio matches what the widget plays' );
check( array( 'type' => 'deepgram', 'model' => 'nova-3' ) === $settings['agent']['listen']['provider'], 'nova-3 is the default speech model and stays on the v1 API' );
check( array( 'type' => 'deepgram', 'model' => 'aura-2-thalia-en' ) === $settings['agent']['speak']['provider'], 'the default Aura voice stays on the v1 API' );
check( 'open_ai' === $settings['agent']['think']['provider']['type'] && 'gpt-4o-mini' === $settings['agent']['think']['provider']['model'], 'the default think model is Deepgram-managed OpenAI' );
check( ! isset( $settings['agent']['think']['endpoint'] ), 'a managed model has no custom endpoint' );
check( 'Be brief.' === $settings['agent']['think']['prompt'] && 'Hello there' === $settings['agent']['greeting'], 'the system prompt and greeting are sent' );
check( 'search_site' === $settings['agent']['think']['functions'][0]['name'] && ! isset( $settings['agent']['think']['functions'][0]['type'] ), 'tools become Deepgram functions, without the xAI type field' );
check( ! str_contains( (string) json_encode( $deepgram ), 'chat-secret' ), 'a managed Deepgram call does not include the chat API key' );

$flux = Voice::settings(
	array(
		'listen_model'   => 'flux-general-en',
		'speak_model'    => 'flux-kit-en',
		'think_provider' => 'deepgram',
		'think_model'    => 'think-fast',
		'think_endpoint' => 'https://api.example.com/v1/chat/completions',
		'think_key'      => 'think-secret',
		'instructions'   => 'Hi',
	)
);
check( 'v2' === $flux['agent']['listen']['provider']['version'] && 'v2' === $flux['agent']['speak']['provider']['version'], 'Flux speech and voice models use the v2 API' );
check( ! isset( $flux['agent']['think']['endpoint'] ), 'a Deepgram think provider does not send an endpoint' );
check( ! str_contains( (string) json_encode( $flux ), 'think-secret' ), 'ignoring a custom endpoint also leaves its key out' );

$custom = Voice::settings(
	array(
		'think_provider' => 'open_ai',
		'think_model'    => 'grok-4.7',
		'think_endpoint' => 'https://api.x.ai/v1/chat/completions',
		'think_key'      => 'think-secret',
		'instructions'   => 'Use the site.',
		'greeting'       => str_repeat( 'Hi ', 200 ),
	)
);
check( 'https://api.x.ai/v1/chat/completions' === $custom['agent']['think']['endpoint']['url'], 'a custom OpenAI-compatible address is the think endpoint' );
check( 'Bearer think-secret' === $custom['agent']['think']['endpoint']['headers']['authorization'], 'only the custom model key is sent for that address' );
check( ! str_contains( (string) json_encode( Voice::settings( array( 'think_endpoint' => 'https://api.x.ai/v1/chat/completions', 'chat_api_key' => 'chat-secret' ) ) ), 'chat-secret' ), 'the chat API key is not copied into a Deepgram session' );
check( 500 === mb_strlen( $custom['agent']['greeting'] ), 'a spoken greeting is capped' );

$long = str_repeat( 'a', Voice::PROMPT_LIMIT + 1 );
$capped = Voice::settings( array( 'instructions' => $long ) );
check( Voice::PROMPT_LIMIT === mb_strlen( $capped['agent']['think']['prompt'] ), 'a managed prompt is capped at Deepgram\'s limit' );
$with_note = Voice::settings( array( 'instructions' => $long . Voice::SEARCH_NOTE ) );
check( str_ends_with( $with_note['agent']['think']['prompt'], Voice::SEARCH_NOTE ) && mb_strlen( $with_note['agent']['think']['prompt'] ) <= Voice::PROMPT_LIMIT, 'a capped prompt keeps the site-search note' );
$uncapped = Voice::settings( array( 'instructions' => $long, 'think_endpoint' => 'https://llm.example/v1/chat/completions' ) );
check( Voice::PROMPT_LIMIT + 1 === mb_strlen( $uncapped['agent']['think']['prompt'] ), 'a custom endpoint keeps a longer prompt' );
check( ! isset( $uncapped['agent']['think']['endpoint']['headers'] ), 'a custom endpoint without a chat key sends no authorization header' );
check( ! isset( Voice::settings( array( 'greeting' => '   ' ) )['agent']['greeting'] ), 'a blank greeting is left out' );

check( Voice::REGIONS[''] === Voice::websocket( '' ), 'an empty region is the global Voice Agent socket' );
check( Voice::REGIONS['us'] === Voice::websocket( 'US' ), 'region codes are case-insensitive' );
check( Voice::REGIONS[''] === Voice::websocket( 'https://evil.example/socket' ), 'an unknown region cannot point the browser at another host' );
check( '' === Voice::region( 'mars' ), 'an unknown region is stored as global' );
check( 'https://api.openai.com/v1/chat/completions' === Voice::httpsUrl( 'https://api.openai.com/v1/chat/completions#frag' ), 'a custom model address keeps its path and drops a fragment' );
check( '' === Voice::httpsUrl( 'http://api.openai.com/v1/chat/completions' ), 'a custom model address must be HTTPS' );
check( '' === Voice::httpsUrl( 'https://user:pass@api.openai.com/v1/chat/completions' ), 'a custom model address cannot carry userinfo' );

check( 60 === Voice::clientConfig( array( 'provider' => 'deepgram', 'token' => 't', 'max_minutes' => 0 ) )['max_seconds'], 'a zero minute cap still ends the call after a minute' );
