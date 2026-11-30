<?php
/**
 * Unit tests for HMAC-signed symbol challenges.
 *
 * @package SentryGate
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * @covers SentryGate_Symbol_Challenge
 */
class SymbolChallengeTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['sentrygate_test_options']        = array();
		$GLOBALS['sentrygate_test_transients']     = array();
		$GLOBALS['sentrygate_test_transient_fail'] = false;
		$GLOBALS['sentrygate_test_audit_log']      = array();
		$GLOBALS['sentrygate_test_siteurl']        = 'https://example.com/wp';
		$GLOBALS['sentrygate_test_home']           = 'https://example.com';
	}

	public function test_valid_solve(): void {
		$token  = SentryGate_Symbol_Challenge::create();
		$data   = SentryGate_Symbol_Challenge::get( $token );
		$this->assertIsArray( $data );
		$this->assertNotEmpty( $data['choices'] );

		$correct = $this->correct_choice_id( $token );
		$this->assertNotSame( '', $correct );

		$result = SentryGate_Symbol_Challenge::verify( $token, $correct );
		$this->assertTrue( $result );
	}

	public function test_expired_token_is_soft_failure(): void {
		$expired = $this->seal_with_exp( time() - 60 );
		$correct = $this->correct_choice_id( $expired );

		$result = SentryGate_Symbol_Challenge::verify( $expired, $correct );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sentrygate_expired', $result->get_error_code() );
		$this->assertTrue( SentryGate_Symbol_Challenge::is_soft_failure( $result ) );
		$this->assertStringContainsString( 'expired', strtolower( $result->get_error_message() ) );

		$reasons = array_column(
			array_map(
				static fn( array $row ): array => $row['meta'],
				$GLOBALS['sentrygate_test_audit_log']
			),
			'reason'
		);
		$this->assertContains( 'expired', $reasons );
	}

	public function test_reused_token_is_soft_failure(): void {
		$token   = SentryGate_Symbol_Challenge::create();
		$correct = $this->correct_choice_id( $token );

		$this->assertTrue( SentryGate_Symbol_Challenge::verify( $token, $correct ) );

		$again = SentryGate_Symbol_Challenge::verify( $token, $correct );
		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'sentrygate_unknown', $again->get_error_code() );
		$this->assertTrue( SentryGate_Symbol_Challenge::is_soft_failure( $again ) );
	}

	public function test_tampered_signature_is_unknown(): void {
		$token = SentryGate_Symbol_Challenge::create();
		$parts = explode( '.', $token );
		$this->assertCount( 3, $parts );
		$parts[2] = str_repeat( 'a', 64 );
		$tampered = implode( '.', $parts );

		$data = SentryGate_Symbol_Challenge::get( $tampered );
		$this->assertNull( $data );

		$result = SentryGate_Symbol_Challenge::verify( $tampered, 'deadbeef' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sentrygate_unknown', $result->get_error_code() );
		$this->assertTrue( SentryGate_Symbol_Challenge::is_soft_failure( $result ) );

		$reasons = array_column(
			array_map(
				static fn( array $row ): array => $row['meta'],
				$GLOBALS['sentrygate_test_audit_log']
			),
			'reason'
		);
		$this->assertContains( 'unknown', $reasons );
	}

	public function test_wrong_choice_is_hard_failure(): void {
		$token = SentryGate_Symbol_Challenge::create();
		$data  = SentryGate_Symbol_Challenge::get( $token );
		$this->assertIsArray( $data );

		$correct = $this->correct_choice_id( $token );
		$wrong   = '';
		foreach ( $data['choices'] as $choice ) {
			if ( $choice['id'] !== $correct ) {
				$wrong = $choice['id'];
				break;
			}
		}
		$this->assertNotSame( '', $wrong );

		$result = SentryGate_Symbol_Challenge::verify( $token, $wrong );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sentrygate_challenge', $result->get_error_code() );
		$this->assertFalse( SentryGate_Symbol_Challenge::is_soft_failure( $result ) );
	}

	public function test_works_when_transients_fail(): void {
		$GLOBALS['sentrygate_test_transient_fail'] = true;

		$token   = SentryGate_Symbol_Challenge::create();
		$data    = SentryGate_Symbol_Challenge::get( $token );
		$correct = $this->correct_choice_id( $token );

		$this->assertIsArray( $data );
		$this->assertTrue( SentryGate_Symbol_Challenge::verify( $token, $correct ) );

		// Confirm stub actually fails for transient APIs.
		$this->assertFalse( set_transient( 'probe', 'x', 60 ) );
		$this->assertFalse( get_transient( 'probe' ) );
	}

	public function test_lifetime_is_thirty_minutes(): void {
		$token = SentryGate_Symbol_Challenge::create();
		$exp   = SentryGate_Symbol_Challenge::expires_at( $token );
		$this->assertGreaterThan( time() + ( 29 * MINUTE_IN_SECONDS ), $exp );
		$this->assertLessThanOrEqual( time() + SentryGate_Symbol_Challenge::LIFETIME + 1, $exp );
		$this->assertSame( 30 * MINUTE_IN_SECONDS, SentryGate_Symbol_Challenge::LIFETIME );
	}

	public function test_subdirectory_install_urls(): void {
		$GLOBALS['sentrygate_test_siteurl'] = 'https://customer.example/wp';
		$GLOBALS['sentrygate_test_home']    = 'https://customer.example';

		$ajax = admin_url( 'admin-ajax.php' );
		$this->assertSame( 'https://customer.example/wp/wp-admin/admin-ajax.php', $ajax );

		$login_post = site_url( 'wp-login.php', 'login_post' );
		$this->assertSame( 'https://customer.example/wp/wp-login.php', $login_post );

		$hidden = home_url( '/portal/', 'login' );
		$this->assertSame( 'https://customer.example/portal/', $hidden );

		// Challenge still validates independently of URL layout.
		$token   = SentryGate_Symbol_Challenge::create();
		$correct = $this->correct_choice_id( $token );
		$this->assertTrue( SentryGate_Symbol_Challenge::verify( $token, $correct ) );
	}

	/**
	 * Discover the correct choice id by matching the embedded answer MAC.
	 */
	private function correct_choice_id( string $token ): string {
		$parse = new ReflectionMethod( SentryGate_Symbol_Challenge::class, 'parse' );
		$parse->setAccessible( true );
		$parsed = $parse->invoke( null, $token );
		$this->assertIsArray( $parsed );

		$mac = new ReflectionMethod( SentryGate_Symbol_Challenge::class, 'answer_mac' );
		$mac->setAccessible( true );

		foreach ( $parsed['c'] as $row ) {
			$id = (string) $row['i'];
			if ( hash_equals( (string) $parsed['a'], (string) $mac->invoke( null, $id ) ) ) {
				return $id;
			}
		}

		return '';
	}

	/**
	 * Build a valid token that is already expired.
	 */
	private function seal_with_exp( int $exp ): string {
		$fresh = SentryGate_Symbol_Challenge::create();
		$parse = new ReflectionMethod( SentryGate_Symbol_Challenge::class, 'parse' );
		$parse->setAccessible( true );
		$parsed         = $parse->invoke( null, $fresh );
		$parsed['exp']  = $exp;

		$seal = new ReflectionMethod( SentryGate_Symbol_Challenge::class, 'seal' );
		$seal->setAccessible( true );
		return (string) $seal->invoke( null, $parsed );
	}

}
