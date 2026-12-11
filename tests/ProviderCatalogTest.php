<?php
/**
 * Provider catalog defaults, and the Custom escape hatch the settings screen stores.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 */

declare(strict_types=1);

use DoormanAi\Core\ProviderCatalog;
use DoormanAi\Core\Voice;
use DoormanAi\WordPress\Admin;
use DoormanAi\WordPress\Plugin;

check( ProviderCatalog::XAI_BASE === Plugin::defaults()['base_url'], 'the xAI address is still the saved default' );
check( ProviderCatalog::chatDefaultModel( 'xai' ) === Plugin::defaults()['model'], 'the xAI chat default is still grok-4.7' );
check( 'eve' === Plugin::defaults()['voice_name'] && array_key_exists( 'eve', ProviderCatalog::xaiVoices() ), 'eve stays the default xAI voice' );
check( 'grok-voice-latest' === Plugin::defaults()['voice_model'] && array_key_exists( 'grok-voice-latest', ProviderCatalog::xaiVoiceModels() ), 'grok-voice-latest stays the default voice model' );
check( Voice::DEFAULT_LISTEN === Plugin::defaults()['deepgram_listen_model'] && array_key_exists( Voice::DEFAULT_LISTEN, ProviderCatalog::listenModels() ), 'nova-3 stays the default speech model' );
check( Voice::DEFAULT_SPEAK === Plugin::defaults()['deepgram_speak_model'] && array_key_exists( Voice::DEFAULT_SPEAK, ProviderCatalog::speakVoices() ), 'the default Aura voice stays in the speak list' );
check( Voice::DEFAULT_THINK_MODEL === ProviderCatalog::thinkDefault( 'open_ai' ), 'OpenAI on Deepgram still defaults to gpt-4o-mini' );

foreach ( array( 'eve', 'ara', 'rex', 'sal', 'leo' ) as $voice ) {
	check( array_key_exists( $voice, ProviderCatalog::xaiVoices() ), "{$voice} is a documented xAI voice" );
}
foreach ( array( 'nova-3', 'nova-2', 'flux-general-en' ) as $listen ) {
	check( array_key_exists( $listen, ProviderCatalog::listenModels() ), "{$listen} is a documented speech model" );
}
foreach ( array( 'aura-2-thalia-en', 'aura-2-andromeda-en', 'aura-2-apollo-en', 'aura-2-orion-en', 'aura-2-arcas-en', 'aura-2-luna-en', 'aura-2-asteria-en', 'flux-kit-en' ) as $speak ) {
	check( array_key_exists( $speak, ProviderCatalog::speakVoices() ), "{$speak} is a documented speak voice" );
}

foreach ( Voice::THINK_PROVIDERS as $provider ) {
	$models = ProviderCatalog::thinkModels( $provider );
	$default = ProviderCatalog::thinkDefault( $provider );
	check( isset( $models[ $default ] ) && '' !== $default, "{$provider} has a documented default model" );
}
check( 'gpt-4o-mini' === ProviderCatalog::thinkDefault( 'nope' ), 'an unknown think provider falls back to OpenAI' );

check( 'xai' === ProviderCatalog::chatProviderId( 'https://api.x.ai/v1/' ), 'a trailing slash is still the xAI preset' );
check( 'openai' === ProviderCatalog::chatProviderId( 'HTTPS://api.openai.com/v1' ), 'the OpenAI preset ignores case' );
check( 'custom' === ProviderCatalog::chatProviderId( 'https://api.x.ai/v2' ), 'a different path is not the xAI preset' );
check( 'custom' === ProviderCatalog::chatProviderId( 'https://llm.example/v1' ), 'another host is a custom provider' );
check( 'gpt-5.5' === ProviderCatalog::chatDefaultModel( 'openai' ), 'OpenAI selects its documented flagship' );
check( array() === ProviderCatalog::chatModels( 'custom' ), 'a custom chat provider has no preset models' );

$known = ProviderCatalog::match( 'grok-4.7', ProviderCatalog::chatModels( 'xai' ) );
check( 'grok-4.7' === $known['choice'] && '' === $known['custom'], 'a saved preset model selects that option' );
$custom = ProviderCatalog::match( 'grok-3', ProviderCatalog::chatModels( 'xai' ) );
check( ProviderCatalog::CUSTOM === $custom['choice'] && 'grok-3' === $custom['custom'], 'a model that is not in the list is kept as Custom' );

check( 'grok-4.7' === ProviderCatalog::resolvePosted( 'grok-4.7', 'ignored', null, 'grok-4.7', false ), 'a preset choice wins over the custom text' );
check( 'my-voice' === ProviderCatalog::resolvePosted( ProviderCatalog::CUSTOM, 'my-voice', 'eve', 'eve', false ), 'Custom stores the typed voice' );
check( 'eve' === ProviderCatalog::resolvePosted( ProviderCatalog::CUSTOM, '', null, 'eve', false ), 'an empty custom voice falls back to the default' );
check( 'hand-edited' === ProviderCatalog::resolvePosted( 'hand-edited', null, null, 'grok-4.7', false ), 'a choice outside the catalog is stored unchanged' );
check( 'legacy-model' === ProviderCatalog::resolvePosted( null, null, 'legacy-model', 'grok-4.7', false ), 'the old plain text field still saves' );
check( null === ProviderCatalog::resolvePosted( null, null, null, 'nova-3', false ), 'a missing deepgram field is left for the caller to keep' );
check( '' === ProviderCatalog::resolvePosted( null, null, '', '', true ), 'an empty assistant name is allowed' );

$script = ProviderCatalog::clientCatalog();
check( ProviderCatalog::CUSTOM === $script['custom'], 'the script and the form share the Custom sentinel' );
check( 'grok-4.7' === $script['chat']['xai']['defaultModel'], 'the script offers the xAI default' );
check( 'gpt-4o-mini' === $script['think']['open_ai']['defaultModel'], 'the script offers the OpenAI think default' );
$speak_ids = array_column( $script['speak'], 'id' );
check( in_array( 'flux-kit-en', $speak_ids, true ) && in_array( 'aura-2-thalia-en', $speak_ids, true ), 'the script lists the default Aura voice and a Flux voice' );

check( array( 'assistant', 'chat', 'requests', 'alerts' ) === Admin::TAB_IDS, 'the settings page has the four tabs' );
$admin = (string) file_get_contents( dirname( __DIR__ ) . '/src/WordPress/Admin.php' );
check( str_contains( $admin, 'nav-tab-wrapper' ), 'the tabs use the WordPress nav' );
foreach ( array( 'Assistant & Widget', 'Chat & Voice', 'Requests & Agents', 'Alerts & Limits' ) as $label ) {
	check( str_contains( $admin, $label ), "the {$label} tab is rendered" );
}
check( str_contains( $admin, 'doorman_ai_tab' ), 'saving can return to the same tab' );
check( ! str_contains( $admin, 'style="display:none"' ), 'hidden provider rows are not removed for browsers without JavaScript' );
