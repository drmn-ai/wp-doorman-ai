<?php
/**
 * Documented provider defaults and the Custom value the settings form stores.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 */

declare(strict_types=1);

namespace DoormanAi\Tests;

use DoormanAi\Core\ProviderCatalog;
use DoormanAi\Core\Voice;
use DoormanAi\WordPress\Plugin;
use PHPUnit\Framework\TestCase;

final class ProviderCatalogTest extends TestCase {

	public function testChatPresetsMatchTheSavedDefaults(): void {
		$this->assertSame( Plugin::defaults()['base_url'], ProviderCatalog::XAI_BASE );
		$this->assertSame( Plugin::defaults()['model'], ProviderCatalog::chatDefaultModel( ProviderCatalog::CHAT_XAI ) );
		$this->assertSame( 'grok-4.7', ProviderCatalog::chatDefaultModel( ProviderCatalog::CHAT_XAI ) );
		$this->assertSame( 'gpt-5.5', ProviderCatalog::chatDefaultModel( ProviderCatalog::CHAT_OPENAI ) );
		$this->assertSame( '', ProviderCatalog::chatDefaultModel( ProviderCatalog::CHAT_CUSTOM ) );
		$this->assertSame( array(), ProviderCatalog::chatModels( ProviderCatalog::CHAT_CUSTOM ) );
		$this->assertArrayHasKey( 'grok-4.7', ProviderCatalog::chatModels( ProviderCatalog::CHAT_XAI ) );
		$this->assertArrayHasKey( 'gpt-5.4-mini', ProviderCatalog::chatModels( ProviderCatalog::CHAT_OPENAI ) );
	}

	public function testChatProviderIdTreatsOnlyTheDocumentedAddressesAsPresets(): void {
		$this->assertSame( 'xai', ProviderCatalog::chatProviderId( 'https://api.x.ai/v1/' ) );
		$this->assertSame( 'openai', ProviderCatalog::chatProviderId( 'HTTPS://api.openai.com/v1' ) );
		$this->assertSame( 'custom', ProviderCatalog::chatProviderId( 'https://api.x.ai/v2' ) );
		$this->assertSame( 'custom', ProviderCatalog::chatProviderId( 'https://llm.example/v1' ) );
	}

	public function testVoiceAndSpeechDefaultsStayInTheLists(): void {
		$this->assertSame( 'eve', Plugin::defaults()['voice_name'] );
		$this->assertSame( 'grok-voice-latest', Plugin::defaults()['voice_model'] );
		foreach ( array( 'eve', 'ara', 'rex', 'sal', 'leo' ) as $voice ) {
			$this->assertArrayHasKey( $voice, ProviderCatalog::xaiVoices() );
		}
		$this->assertArrayHasKey( 'grok-voice-3.0', ProviderCatalog::xaiVoiceModels() );
		$this->assertArrayHasKey( Voice::DEFAULT_LISTEN, ProviderCatalog::listenModels() );
		$this->assertArrayHasKey( 'nova-2', ProviderCatalog::listenModels() );
		$this->assertArrayHasKey( 'flux-general-en', ProviderCatalog::listenModels() );
		foreach ( array( 'aura-2-thalia-en', 'aura-2-andromeda-en', 'aura-2-apollo-en', 'aura-2-orion-en', 'aura-2-arcas-en', 'aura-2-luna-en', 'aura-2-asteria-en', 'flux-kit-en', 'flux-alexis-en' ) as $voice ) {
			$this->assertArrayHasKey( $voice, ProviderCatalog::speakVoices() );
		}
		$this->assertSame( Voice::DEFAULT_SPEAK, 'aura-2-thalia-en' );
	}

	public function testEveryThinkProviderHasItsDocumentedDefault(): void {
		$this->assertSame( Voice::THINK_PROVIDERS, array_keys( ProviderCatalog::think() ) );
		$this->assertSame( Voice::DEFAULT_THINK_MODEL, ProviderCatalog::thinkDefault( 'open_ai' ) );
		$this->assertSame( 'claude-haiku-4-5', ProviderCatalog::thinkDefault( 'anthropic' ) );
		$this->assertSame( 'gemini-3.5-flash', ProviderCatalog::thinkDefault( 'google' ) );
		$this->assertSame( 'openai/gpt-oss-20b', ProviderCatalog::thinkDefault( 'groq' ) );
		$this->assertSame( 'nvidia/nemotron-3.5-lightning-30b-a3b', ProviderCatalog::thinkDefault( 'nvidia' ) );
		$this->assertSame( 'think-fast', ProviderCatalog::thinkDefault( 'deepgram' ) );
		foreach ( Voice::THINK_PROVIDERS as $provider ) {
			$default = ProviderCatalog::thinkDefault( $provider );
			$this->assertArrayHasKey( $default, ProviderCatalog::thinkModels( $provider ) );
		}
		$this->assertSame( 'gpt-4o-mini', ProviderCatalog::thinkDefault( 'not-a-provider' ) );
	}

	public function testSavedValuesMatchAPresetOrFallBackToCustom(): void {
		$preset = ProviderCatalog::match( 'nova-3', ProviderCatalog::listenModels() );
		$this->assertSame( array( 'choice' => 'nova-3', 'custom' => '' ), $preset );

		$custom = ProviderCatalog::match( 'nova-3-medical', ProviderCatalog::listenModels() );
		$this->assertSame( ProviderCatalog::CUSTOM, $custom['choice'] );
		$this->assertSame( 'nova-3-medical', $custom['custom'] );
	}

	public function testResolvePostedKeepsCustomAndLegacyValues(): void {
		$this->assertSame( 'grok-4.7', ProviderCatalog::resolvePosted( 'grok-4.7', 'other', null, 'grok-4.7', false ) );
		$this->assertSame( 'my-voice', ProviderCatalog::resolvePosted( ProviderCatalog::CUSTOM, 'my-voice', 'eve', 'eve', false ) );
		$this->assertSame( 'eve', ProviderCatalog::resolvePosted( ProviderCatalog::CUSTOM, '', null, 'eve', false ) );
		$this->assertSame( 'hand-edited', ProviderCatalog::resolvePosted( 'hand-edited', null, null, 'grok-4.7', false ) );
		$this->assertSame( 'legacy-model', ProviderCatalog::resolvePosted( null, null, 'legacy-model', 'grok-4.7', false ) );
		$this->assertSame( 'grok-4.7', ProviderCatalog::resolvePosted( null, null, '', 'grok-4.7', false ) );
		$this->assertNull( ProviderCatalog::resolvePosted( null, null, null, 'nova-3', false ) );
		$this->assertSame( '', ProviderCatalog::resolvePosted( null, null, '', 'unused', true ) );
	}

	public function testScriptCatalogUsesTheSameIds(): void {
		$script = ProviderCatalog::clientCatalog();
		$this->assertSame( ProviderCatalog::CUSTOM, $script['custom'] );
		$this->assertSame( ProviderCatalog::XAI_BASE, $script['xaiBase'] );
		$this->assertSame( 'grok-4.7', $script['chat']['xai']['defaultModel'] );
		$this->assertSame( 'https://console.x.ai/', $script['chat']['xai']['console'] );
		$this->assertSame( 'https://platform.openai.com/api-keys', $script['chat']['openai']['console'] );
		$this->assertSame( '', $script['chat']['custom']['console'] );
		$this->assertSame( 'gpt-4o-mini', $script['think']['open_ai']['defaultModel'] );
		$this->assertContains( 'flux-kit-en', array_column( $script['speak'], 'id' ) );
		$this->assertContains( 'eve', array_column( $script['xaiVoices'], 'id' ) );
	}
}
