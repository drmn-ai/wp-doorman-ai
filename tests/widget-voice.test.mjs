// Deepgram and xAI voice protocol helpers in the widget: node tests/widget-voice.test.mjs
// The widget has no build step and no exports, so this reads the helpers out of its source.
import { readFileSync } from 'node:fs';

const source = readFileSync( new URL( '../assets/widget.js', import.meta.url ), 'utf8' );

function extract( name ) {
	const found = source.match( new RegExp( `\\tfunction ${ name }\\([\\s\\S]*?\\n\\t\\}\\n` ) );
	if ( ! found ) {
		console.error( `${ name }() not found in assets/widget.js` );
		process.exit( 2 );
	}
	return found[ 0 ];
}

function load( names, exportName ) {
	return new Function( `${ names.map( extract ).join( '\n' ) }\nreturn ${ exportName };` )();
}

const voiceProvider = load( [ 'voiceProvider' ], 'voiceProvider' );
const voiceProtocols = load( [ 'voiceProvider', 'voiceProtocols' ], 'voiceProtocols' );
const voiceAudioFrame = load( [ 'voiceAudioFrame' ], 'voiceAudioFrame' );
const voiceTextInput = load( [ 'voiceTextInput' ], 'voiceTextInput' );
const voiceKeepAlive = load( [ 'voiceKeepAlive' ], 'voiceKeepAlive' );
const voiceNeedsKeepAlive = load( [ 'voiceNeedsKeepAlive' ], 'voiceNeedsKeepAlive' );
const voiceFunctionResponse = load( [ 'voiceFunctionResponse' ], 'voiceFunctionResponse' );
const voiceCancelledIds = load( [ 'voiceCancelledIds' ], 'voiceCancelledIds' );
const voiceInterpret = load( [ 'voiceInterpret' ], 'voiceInterpret' );

const same = ( x, y ) => JSON.stringify( x ) === JSON.stringify( y );
let failed = 0;
function check( ok, name ) {
	failed += ok ? 0 : 1;
	console.log( `${ ok ? 'ok  ' : 'FAIL' } ${ name }` );
}

check( voiceProvider( {} ) === 'xai', 'a session with no provider is xAI' );
check( voiceProvider( { provider: 'xai' } ) === 'xai', 'an xAI session stays xAI' );
check( voiceProvider( { provider: 'deepgram' } ) === 'deepgram', 'a Deepgram session is selected from the provider field' );

check( same( voiceProtocols( { token: 'abc' } ), [ 'xai-client-secret.abc' ] ), 'xAI still connects with its client-secret subprotocol' );
check( same( voiceProtocols( { provider: 'deepgram', token: 'jwt' } ), [ 'bearer', 'jwt' ] ), 'Deepgram connects with bearer and the short-lived token' );
check( same( voiceProtocols( { provider: 'deepgram', token: 'jwt', protocols: [ 'bearer', 'from-server' ] } ), [ 'bearer', 'from-server' ] ), 'a protocols list from the server is used as given' );

const pcm = new Uint8Array( [ 1, 2 ] ).buffer;
const deepgramFrame = voiceAudioFrame( 'deepgram', pcm, '' );
check( deepgramFrame.binary === true && deepgramFrame.payload === pcm, 'Deepgram audio is the raw PCM frame' );
const xaiFrame = JSON.parse( voiceAudioFrame( 'xai', pcm, 'QQ==' ).payload );
check( xaiFrame.type === 'input_audio_buffer.append' && xaiFrame.audio === 'QQ==', 'xAI audio is still a base64 append message' );

check( same( voiceTextInput( 'xai', 'Hello' ), [
	{ type: 'conversation.item.create', item: { type: 'message', role: 'user', content: [ { type: 'input_text', text: 'Hello' } ] } },
	{ type: 'response.create' },
] ), 'typed text during an xAI call still creates a user item and a response' );
check( same( voiceTextInput( 'deepgram', 'Hello' ), [ { type: 'InjectUserMessage', content: 'Hello' } ] ), 'typed text during a Deepgram call is an InjectUserMessage' );

check( same( voiceKeepAlive(), { type: 'KeepAlive' } ), 'a quiet Deepgram call sends KeepAlive' );
check( voiceNeedsKeepAlive( 'deepgram', true, true ), 'KeepAlive is sent while a Deepgram call is muted' );
check( ! voiceNeedsKeepAlive( 'deepgram', true, false ), 'KeepAlive is not sent while microphone audio is streaming' );
check( ! voiceNeedsKeepAlive( 'deepgram', false, true ), 'KeepAlive waits until the Deepgram session is applied' );
check( ! voiceNeedsKeepAlive( 'xai', true, true ), 'muting an xAI call does not send a Deepgram KeepAlive' );

const xaiTool = voiceFunctionResponse( 'xai', { call_id: 'call-1', name: 'lookup_product' }, { price: '9', action: { type: 'add_to_cart' } } );
check( same( xaiTool, [
	{ type: 'conversation.item.create', item: { type: 'function_call_output', call_id: 'call-1', output: '{"price":"9"}' } },
	{ type: 'response.create' },
] ), 'an xAI tool result is a function output plus a response, without the widget action' );

const deepgramTool = voiceFunctionResponse( 'deepgram', { id: 'fc-1', name: 'lookup_product', thought_signature: 'sig' }, { price: '9', action: { type: 'add_to_cart' } } );
check( same( deepgramTool, [ { type: 'FunctionCallResponse', id: 'fc-1', name: 'lookup_product', content: '{"price":"9"}', thought_signature: 'sig' } ] ), 'a Deepgram tool result is a FunctionCallResponse' );

check( same( voiceCancelledIds( { functions: [ { id: 'fc-1', name: 'book' }, { name: 'skip' }, { id: 'fc-2' } ] } ), [ 'fc-1', 'fc-2' ] ), 'a cancelled function call is recorded by id' );

const step = ( provider, message, binary = false ) => voiceInterpret( provider, binary ? '' : JSON.stringify( message ), binary );
check( step( 'deepgram', { type: 'Welcome' } ).action === 'settings', 'Welcome is when Deepgram settings are sent' );
check( step( 'deepgram', { type: 'SettingsApplied' } ).action === 'listen', 'SettingsApplied is when microphone audio starts' );
check( step( 'deepgram', { type: 'UserStartedSpeaking' } ).action === 'barge', 'UserStartedSpeaking barges in' );
check( same( step( 'deepgram', { type: 'ConversationText', role: 'assistant', content: 'Sure.' } ), { action: 'transcript', role: 'assistant', content: 'Sure.' } ), 'an assistant transcript is shown' );
check( same( step( 'deepgram', { type: 'ConversationText', role: 'user', content: 'Hi' } ), { action: 'transcript', role: 'user', content: 'Hi' } ), 'a visitor transcript is shown' );
check( step( 'deepgram', { type: 'ConversationText', role: 'assistant', content: 'mm', conversational_behavior: 'backchannel' } ).action === 'ignore', 'a backchannel is not shown as a reply' );
const request = step( 'deepgram', { type: 'FunctionCallRequest', functions: [ { id: 'fc-1', name: 'search_site', client_side: true, arguments: '{}' } ] } );
check( request.action === 'tools' && request.functions[ 0 ].name === 'search_site', 'a client function call is handed to the widget tools' );
check( step( 'deepgram', { type: 'FunctionCallCancelled', functions: [ { id: 'fc-1' } ] } ).action === 'cancel', 'a cancelled function call is dropped' );
check( step( 'deepgram', { type: 'AgentAudioDone' } ).action === 'turn', 'AgentAudioDone ends the spoken turn' );
check( step( 'deepgram', { type: 'Error' } ).action === 'error', 'a Deepgram error is surfaced' );
check( step( 'deepgram', {}, true ).action === 'audio', 'a Deepgram binary frame is audio to play' );
check( step( 'xai', {}, true ).action === 'ignore', 'an unexpected binary frame is ignored for xAI' );

check( step( 'xai', { type: 'response.output_audio.delta', delta: 'QQ==' } ).action === 'audio', 'xAI audio deltas are still played' );
check( step( 'xai', { type: 'input_audio_buffer.speech_started' } ).action === 'barge', 'xAI speech_started still barges in' );
check( step( 'xai', { type: 'response.audio_transcript.delta', delta: 'Hi' } ).delta === 'Hi', 'xAI transcript deltas are still appended' );
check( step( 'xai', { type: 'response.done' } ).action === 'turn', 'xAI response.done still ends the turn' );
const xaiToolEvent = step( 'xai', { type: 'response.function_call_arguments.done', name: 'search_site', call_id: 'c1', arguments: '{}' } );
check( xaiToolEvent.action === 'tools' && xaiToolEvent.name === 'search_site' && xaiToolEvent.event.call_id === 'c1', 'an xAI function call still carries its name and call id' );
check( step( 'xai', { type: 'error' } ).action === 'error', 'an xAI error is still surfaced' );
check( step( 'xai', { type: 'response.created' } ).action === 'ignore', 'an unused xAI event is ignored' );

console.log( `${ failed ? failed + ' failed' : 'checks passed' }` );
process.exit( failed ? 1 : 0 );
