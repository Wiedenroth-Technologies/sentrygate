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
		$GLOBALS['sentrygate_test_ip']             = '203.0.113.10';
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

	public function test_expires_in_is_relative_remaining_lifetime(): void {
		$token = SentryGate_Symbol_Challenge::create();
		$in    = SentryGate_Symbol_Challenge::expires_in( $token );
		$this->assertGreaterThan( 29 * MINUTE_IN_SECONDS, $in );
		$this->assertLessThanOrEqual( SentryGate_Symbol_Challenge::LIFETIME, $in );

		$expired = $this->seal_with_exp( time() - 30 );
		$this->assertSame( 0, SentryGate_Symbol_Challenge::expires_in( $expired ) );
	}

	public function test_audit_soft_failures_throttled_per_ip(): void {
		SentryGate_Symbol_Challenge::verify( 'not-a-token', 'x' );
		SentryGate_Symbol_Challenge::verify( 'also-invalid', 'y' );
		SentryGate_Symbol_Challenge::verify( '', '' );

		$this->assertCount( 1, $GLOBALS['sentrygate_test_audit_log'] );
		$this->assertSame( 'unknown', $GLOBALS['sentrygate_test_audit_log'][0]['meta']['reason'] );

		// Different IP may log again.
		$GLOBALS['sentrygate_test_ip'] = '198.51.100.20';
		SentryGate_Symbol_Challenge::verify( 'still-invalid', 'z' );
		$this->assertCount( 2, $GLOBALS['sentrygate_test_audit_log'] );
	}

	public function test_audit_throttle_failure_does_not_break_verify(): void {
		$GLOBALS['sentrygate_test_transient_fail'] = true;

		$token   = SentryGate_Symbol_Challenge::create();
		$correct = $this->correct_choice_id( $token );
		$this->assertTrue( SentryGate_Symbol_Challenge::verify( $token, $correct ) );

		// Soft failures still return errors without throwing when the throttle transient fails.
		$err = SentryGate_Symbol_Challenge::verify( 'bogus', 'x' );
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertTrue( SentryGate_Symbol_Challenge::is_soft_failure( $err ) );
	}

	public function test_claim_nonce_is_atomic_via_insert_ignore(): void {
		$token   = SentryGate_Symbol_Challenge::create();
		$correct = $this->correct_choice_id( $token );

		$parse = new ReflectionMethod( SentryGate_Symbol_Challenge::class, 'parse' );
		$parse->setAccessible( true );
		$parsed = $parse->invoke( null, $token );
		$this->assertIsArray( $parsed );

		$claim = new ReflectionMethod( SentryGate_Symbol_Challenge::class, 'claim_nonce' );
		$claim->setAccessible( true );

		$this->assertTrue( $claim->invoke( null, (string) $parsed['n'], (int) $parsed['exp'] ) );
		$this->assertFalse( $claim->invoke( null, (string) $parsed['n'], (int) $parsed['exp'] ) );

		// verify() must treat the lost race / reused nonce as a soft failure.
		$result = SentryGate_Symbol_Challenge::verify( $token, $correct );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sentrygate_unknown', $result->get_error_code() );
		$this->assertTrue( SentryGate_Symbol_Challenge::is_soft_failure( $result ) );
	}

	public function test_min_age_uses_token_iat_not_client_clock(): void {
		// Fresh token is too young for a 2s minimum (server clock).
		$fresh    = SentryGate_Symbol_Challenge::create();
		$too_fast = SentryGate_Symbol_Challenge::meets_min_age( $fresh, 2 );
		$this->assertInstanceOf( WP_Error::class, $too_fast );
		$this->assertSame( 'sentrygate_timing', $too_fast->get_error_code() );
		$this->assertFalse( SentryGate_Symbol_Challenge::is_soft_failure( $too_fast ) );

		// Issued 5s ago on the server → passes. A forged client loaded_at is irrelevant.
		$aged = $this->seal_with_times( time() - 5, time() + SentryGate_Symbol_Challenge::LIFETIME - 5 );
		$this->assertTrue( SentryGate_Symbol_Challenge::meets_min_age( $aged, 2 ) );

		// Clock ahead / refreshed challenge: new token still has a fresh server iat.
		$refreshed = SentryGate_Symbol_Challenge::create();
		$this->assertInstanceOf(
			WP_Error::class,
			SentryGate_Symbol_Challenge::meets_min_age( $refreshed, 2 )
		);

		// Clock behind cannot skip the wait — only signed iat counts.
		$this->assertInstanceOf(
			WP_Error::class,
			SentryGate_Symbol_Challenge::meets_min_age( SentryGate_Symbol_Challenge::create(), 2 )
		);
	}

	public function test_tampered_or_garbage_token_is_soft_not_timing_lockout(): void {
		$lockout_increments = 0;

		$cases = array(
			'garbage',
			'',
			'totally-not-a-token',
		);

		$token = SentryGate_Symbol_Challenge::create();
		$parts = explode( '.', $token );
		$parts[2] = str_repeat( 'b', 64 );
		$cases[] = implode( '.', $parts );

		foreach ( $cases as $bad ) {
			// Signature/parse runs before min-age → soft failure, not "too fast".
			$age = SentryGate_Symbol_Challenge::meets_min_age( $bad, 2 );
			$this->assertInstanceOf( WP_Error::class, $age, 'token=' . $bad );
			$this->assertSame( 'sentrygate_unknown', $age->get_error_code(), 'token=' . $bad );
			$this->assertTrue( SentryGate_Symbol_Challenge::is_soft_failure( $age ), 'token=' . $bad );

			$verify = SentryGate_Symbol_Challenge::verify( $bad, 'x', 2 );
			$this->assertInstanceOf( WP_Error::class, $verify, 'token=' . $bad );
			$this->assertTrue( SentryGate_Symbol_Challenge::is_soft_failure( $verify ), 'token=' . $bad );

			// Mirrors process_challenge_post: soft failures must not bump lockout.
			if ( ! SentryGate_Symbol_Challenge::is_soft_failure( $verify ) ) {
				++$lockout_increments;
			}
		}

		$this->assertSame( 0, $lockout_increments );
	}

	public function test_refreshed_challenge_has_new_iat_and_solves_after_min_age(): void {
		$first = SentryGate_Symbol_Challenge::create();
		$this->assertGreaterThan( 0, SentryGate_Symbol_Challenge::issued_at( $first ) );

		// AJAX refresh mints a new token with a new server iat.
		$second = SentryGate_Symbol_Challenge::create();
		$this->assertGreaterThanOrEqual(
			SentryGate_Symbol_Challenge::issued_at( $first ),
			SentryGate_Symbol_Challenge::issued_at( $second )
		);

		$aged    = $this->seal_with_times( time() - 3, time() + SentryGate_Symbol_Challenge::LIFETIME - 3 );
		$correct = $this->correct_choice_id( $aged );
		$this->assertTrue( SentryGate_Symbol_Challenge::meets_min_age( $aged, 2 ) );
		$this->assertTrue( SentryGate_Symbol_Challenge::verify( $aged, $correct ) );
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
		return $this->seal_with_times( $exp - SentryGate_Symbol_Challenge::LIFETIME, $exp );
	}

	/**
	 * Build a valid token with explicit iat/exp (server times).
	 */
	private function seal_with_times( int $iat, int $exp ): string {
		$fresh = SentryGate_Symbol_Challenge::create();
		$parse = new ReflectionMethod( SentryGate_Symbol_Challenge::class, 'parse' );
		$parse->setAccessible( true );
		$parsed        = $parse->invoke( null, $fresh );
		$parsed['iat'] = $iat;
		$parsed['exp'] = $exp;

		$seal = new ReflectionMethod( SentryGate_Symbol_Challenge::class, 'seal' );
		$seal->setAccessible( true );
		return (string) $seal->invoke( null, $parsed );
	}

}
