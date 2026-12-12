<?php
/**
 * Contact Form 7 ids: hash and legacy numeric, in settings and when a lead is forwarded.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 */

declare(strict_types=1);

namespace {
	if ( ! function_exists( 'wpcf7_get_contact_form_by_hash' ) ) {
		/**
		 * @return object|null
		 */
		function wpcf7_get_contact_form_by_hash( $hash ) {
			$GLOBALS['doorman_cf7_hash'][] = $hash;
			if ( '0000001' === $hash ) {
				return null;
			}
			return is_string( $hash ) && 1 === preg_match( '/^[0-9a-f]{7,}$/', $hash ) ? new stdClass() : null;
		}
	}

	if ( ! class_exists( 'WPCF7_ContactForm', false ) ) {
		class WPCF7_ContactForm {
			/** @return object|null */
			public static function get_instance( $post ) {
				$GLOBALS['doorman_cf7_post'] = $post;
				return is_int( $post ) && $post > 0 ? new stdClass() : null;
			}
		}
	}
}

namespace DoormanAi\Tests {

	use DoormanAi\WordPress\Admin;
	use DoormanAi\WordPress\Capabilities\LeadCapture;
	use DoormanAi\WordPress\Plugin;
	use PHPUnit\Framework\TestCase;
	use ReflectionMethod;

	final class LeadCaptureFormIdTest extends TestCase {

		protected function setUp(): void {
			$GLOBALS['doorman_test_options'] = array();
			$GLOBALS['doorman_cf7_hash']     = array();
			$GLOBALS['doorman_cf7_post']     = null;
		}

		public function testSanitizeKeepsHashAndNumericIdsAndDropsInvalidOnes(): void {
			$lead = new LeadCapture( new Plugin() );
			$out  = $lead->sanitize(
				array(
					'enabled' => '1',
					'cf7'     => '  4A448D5 ',
					'wpforms' => '15',
					'gravity' => '4a448d5',
					'fluent'  => 'nope',
				),
				array()
			);

			$this->assertSame( '4a448d5', $out['cf7'] );
			$this->assertNotSame( 44485, $out['cf7'] );
			$this->assertNotSame( 4, $out['cf7'] );
			$this->assertSame( 15, $out['wpforms'] );
			$this->assertSame( 4, $out['gravity'] );
			$this->assertSame( 0, $out['fluent'] );

			$numeric = $lead->sanitize( array( 'cf7' => ' 0042 ' ), array() );
			$this->assertSame( '42', $numeric['cf7'] );

			$empty = $lead->sanitize( array( 'cf7' => '   ' ), array() );
			$this->assertSame( '', $empty['cf7'] );

			$invalid = $lead->sanitize( array( 'cf7' => '4a448d5!' ), array() );
			$this->assertSame( '', $invalid['cf7'] );

			$zero = $lead->sanitize( array( 'cf7' => '0' ), array() );
			$this->assertSame( '', $zero['cf7'] );

			$digits = $lead->sanitize( array( 'cf7' => ' 0123456 ' ), array() );
			$this->assertSame( '0123456', $digits['cf7'] );
			$this->assertNotSame( '123456', $digits['cf7'] );
		}

		public function testForwardingPassesAHashThroughAndKeepsANumericIdAsAnInt(): void {
			$this->save(
				array(
					'capabilities' => array(
						'lead-capture' => array(
							'cf7'     => '4a448d5',
							'wpforms' => 15,
						),
					),
				)
			);
			$lead = new LeadCapture( new Plugin() );

			$this->assertSame( '4a448d5', $this->hookId( $lead, 'cf7' ) );
			$this->assertSame( 15, $this->hookId( $lead, 'wpforms' ) );

			$this->save(
				array(
					'capabilities' => array(
						'lead-capture' => array(
							'cf7'     => 42,
							'wpforms' => '4a448d5',
						),
					),
				)
			);
			$again = new LeadCapture( new Plugin() );
			$this->assertSame( 42, $this->hookId( $again, 'cf7' ) );
			$this->assertSame( 4, $this->hookId( $again, 'wpforms' ) );

			$this->save(
				array(
					'capabilities' => array(
						'lead-capture' => array( 'cf7' => '  4A448D5 ' ),
					),
				)
			);
			$this->assertSame( '4a448d5', $this->hookId( new LeadCapture( new Plugin() ), 'cf7' ) );

			$this->save(
				array(
					'capabilities' => array(
						'lead-capture' => array( 'cf7' => '4a448d5!' ),
					),
				)
			);
			$this->assertNull( $this->hookId( new LeadCapture( new Plugin() ), 'cf7' ) );

			$this->save(
				array(
					'capabilities' => array(
						'lead-capture' => array( 'cf7' => '0123456' ),
					),
				)
			);
			$this->assertSame( '0123456', $this->hookId( new LeadCapture( new Plugin() ), 'cf7' ) );
		}

		public function testContactFormLookupTriesTheHashBeforeThePostId(): void {
			$this->assertInstanceOf( \stdClass::class, LeadCapture::contactForm( '  4A448D5 ' ) );
			$this->assertSame( array( '4a448d5' ), $GLOBALS['doorman_cf7_hash'] );
			$this->assertNull( $GLOBALS['doorman_cf7_post'] );

			$GLOBALS['doorman_cf7_hash'] = array();
			$GLOBALS['doorman_cf7_post'] = null;
			$this->assertInstanceOf( \stdClass::class, LeadCapture::contactForm( '0123456' ) );
			$this->assertSame( array( '0123456' ), $GLOBALS['doorman_cf7_hash'] );
			$this->assertNull( $GLOBALS['doorman_cf7_post'] );

			$GLOBALS['doorman_cf7_hash'] = array();
			$this->assertInstanceOf( \stdClass::class, LeadCapture::contactForm( '42' ) );
			$this->assertSame( array( '42' ), $GLOBALS['doorman_cf7_hash'] );
			$this->assertSame( 42, $GLOBALS['doorman_cf7_post'] );

			$this->assertNull( LeadCapture::contactForm( 'nope' ) );
			$this->assertNull( LeadCapture::contactForm( '0' ) );

			$GLOBALS['doorman_cf7_hash'] = array();
			$GLOBALS['doorman_cf7_post'] = null;
			$this->assertNull( LeadCapture::contactForm( '0000001' ) );
			$this->assertSame( array( '0000001' ), $GLOBALS['doorman_cf7_hash'] );
			$this->assertNull( $GLOBALS['doorman_cf7_post'] );
		}

		public function testSettingsFieldAcceptsAHashAndLeavesOtherFormsNumeric(): void {
			$html = $this->formHtml(
				array(
					'capabilities' => array(
						'lead-capture' => array(
							'cf7'     => '4a448d5',
							'wpforms' => 15,
							'gravity' => 0,
						),
					),
				)
			);

			$this->assertMatchesRegularExpression(
				'/id="fd-cap-lead-capture-cf7" type="text"[^>]*value="4a448d5" placeholder="4a448d5" style="width:9em"/',
				$html
			);
			$this->assertStringContainsString( 'Hash ids such as 4a448d5 and numeric ids both work.', $html );
			$this->assertMatchesRegularExpression(
				'/id="fd-cap-lead-capture-wpforms" type="number"[^>]*value="15"/',
				$html
			);
			$this->assertDoesNotMatchRegularExpression( '/id="fd-cap-lead-capture-cf7"[^>]*type="number"/', $html );

			$blank = $this->formHtml(
				array(
					'capabilities' => array(
						'lead-capture' => array( 'cf7' => 0 ),
					),
				)
			);
			$this->assertMatchesRegularExpression( '/id="fd-cap-lead-capture-cf7" type="text"[^>]*value=""/', $blank );

			$legacy = $this->formHtml(
				array(
					'capabilities' => array(
						'lead-capture' => array( 'cf7' => 42 ),
					),
				)
			);
			$this->assertMatchesRegularExpression( '/id="fd-cap-lead-capture-cf7" type="text"[^>]*value="42"/', $legacy );
		}

		/** @param array<string,mixed> $settings */
		private function save( array $settings ): void {
			$GLOBALS['doorman_test_options'][ Plugin::OPTION ] = $settings;
		}

		private function hookId( LeadCapture $lead, string $key ): int|string|null {
			$method = new ReflectionMethod( LeadCapture::class, 'hookId' );
			$result = $method->invoke( $lead, $key );
			if ( null !== $result && ! is_int( $result ) && ! is_string( $result ) ) {
				$this->fail( 'hookId returned an unexpected type' );
			}
			return $result;
		}

		/** @param array<string,mixed> $settings */
		private function formHtml( array $settings ): string {
			$this->save( $settings );
			$admin = new Admin( new Plugin() );
			$form  = new ReflectionMethod( Admin::class, 'settingsForm' );
			ob_start();
			try {
				$form->invoke( $admin );
				return (string) ob_get_clean();
			} catch ( \Throwable $error ) {
				ob_end_clean();
				throw $error;
			}
		}
	}
}
