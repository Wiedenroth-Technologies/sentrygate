<?php
/**
 * Unit tests for bundled translation gap-fill.
 *
 * @package SentryGate
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * @covers SentryGate_i18n
 */
class I18nFallbackTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['sentrygate_test_loaded_textdomains'] = array();
		$GLOBALS['sentrygate_test_locale']             = 'de_DE';
	}

	public function test_merge_translation_gaps_keeps_pack_and_fills_missing(): void {
		$pack = array(
			'Security check' => 'Pack-Übersetzung',
			'Lock'           => 'Schloss (Pack)',
		);
		$bundled = array(
			'Security check' => 'Gebündelt überschreiben? Nein',
			'The security check had expired. Please choose the symbol again.' => 'Die Sicherheitsprüfung war abgelaufen. Bitte wähle das Symbol erneut.',
		);

		$merged = SentryGate_i18n::merge_translation_gaps( $pack, $bundled );

		$this->assertSame( 'Pack-Übersetzung', $merged['Security check'] );
		$this->assertSame( 'Schloss (Pack)', $merged['Lock'] );
		$this->assertSame(
			'Die Sicherheitsprüfung war abgelaufen. Bitte wähle das Symbol erneut.',
			$merged['The security check had expired. Please choose the symbol again.']
		);
	}

	public function test_bundled_file_for_locale_resolves_de_and_formal(): void {
		$i18n = new SentryGate_i18n();

		$de = $i18n->bundled_file_for_locale( 'de_DE' );
		$this->assertNotNull( $de );
		$this->assertFileExists( $de );
		$this->assertStringContainsString( 'de_DE', basename( $de ) );

		$formal = $i18n->bundled_file_for_locale( 'de_DE_formal' );
		$this->assertNotNull( $formal );
		$this->assertFileExists( $formal );
		$this->assertStringContainsString( 'de_DE_formal', basename( $formal ) );
	}

	public function test_load_textdomain_loads_bundled_fallback_after_pack(): void {
		$i18n = new SentryGate_i18n();
		$i18n->load_textdomain( 'de_DE' );

		$this->assertNotEmpty( $GLOBALS['sentrygate_test_loaded_textdomains'] );
		$last = end( $GLOBALS['sentrygate_test_loaded_textdomains'] );
		$this->assertSame( SentryGate_i18n::DOMAIN, $last['domain'] );
		$this->assertSame( 'de_DE', $last['locale'] );
		$this->assertFileExists( $last['mofile'] );
		$this->assertStringContainsString( '/languages/', $last['mofile'] );
	}
}
