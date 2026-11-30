<?php
/**
 * Gate / trusted cookie path and Set-Cookie count tests.
 *
 * @package SentryGate
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * @covers SentryGate_Cookie_Path
 * @covers SentryGate_Login_Challenge
 * @covers SentryGate_Security_Headers
 */
class GateCookieTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		SentryGate_Cookie_Path::$test_jar = array();
		unset( $_COOKIE['sentrygate_gate'], $_REQUEST['action'], $_POST['sentrygate_gate'] );
		$GLOBALS['sentrygate_test_options'] = array(
			'module_login_path'       => false,
			'header_x_frame_options'  => true,
			'header_x_frame_value'    => 'SAMEORIGIN',
			'header_x_content_type'   => true,
			'header_referrer_policy'  => true,
			'header_referrer_value'   => 'strict-origin-when-cross-origin',
			'header_hsts'             => false,
			'header_csp'              => true,
			'header_csp_policy'       => "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'self'",
			'header_csp_report_only'  => true,
		);
		$GLOBALS['sentrygate_test_is_ssl']    = false;
		$GLOBALS['sentrygate_headers_sent']   = false;
		$GLOBALS['sentrygate_test_logged_in'] = false;
		$GLOBALS['sentrygate_test_locked']    = false;
		$GLOBALS['pagenow']                   = 'index.php';
		SentryGate_Security_Headers::reset_sent_flag();
		SentryGate_Security_Headers::$test_headers     = array();
		SentryGate_Symbol_Challenge::$test_nocache_calls   = 0;
		SentryGate_Symbol_Challenge::$test_nocache_headers = array();
	}

	protected function tearDown(): void {
		SentryGate_Cookie_Path::$test_jar                      = null;
		SentryGate_Security_Headers::$test_headers             = null;
		SentryGate_Symbol_Challenge::$test_nocache_calls       = null;
		SentryGate_Symbol_Challenge::$test_nocache_headers     = null;
		unset( $_COOKIE['sentrygate_gate'], $_REQUEST['action'], $_POST['sentrygate_gate'] );
		parent::tearDown();
	}

	public function test_canonical_path_prefers_site_cookie_path(): void {
		$this->assertSame( '/wp/', SentryGate_Cookie_Path::for_auth_cookies() );
		$this->assertSame( '/', SentryGate_Cookie_Path::legacy_alternate_path( '/wp/' ) );
	}

	public function test_custom_login_path_uses_home_cookie_path(): void {
		$GLOBALS['sentrygate_test_options']['module_login_path'] = true;
		$this->assertSame( '/', SentryGate_Cookie_Path::for_auth_cookies() );
	}

	public function test_gate_cookie_filter(): void {
		$cb = static function (): string {
			return '/portal/';
		};
		add_filter( 'sentrygate_gate_cookie_path', $cb );
		$this->assertSame( '/portal/', SentryGate_Cookie_Path::for_auth_cookies() );
		remove_filter( 'sentrygate_gate_cookie_path', $cb );
	}

	public function test_issue_gate_cookie_sends_exactly_one_set_cookie(): void {
		$challenge = new SentryGate_Login_Challenge();
		$method    = new ReflectionMethod( $challenge, 'issue_gate_cookie' );
		$method->setAccessible( true );
		$method->invoke( $challenge );

		$gate = array_values(
			array_filter(
				SentryGate_Cookie_Path::$test_jar ?? array(),
				static fn( array $row ): bool => 'sentrygate_gate' === $row['name'] && '' !== $row['value']
			)
		);

		$this->assertCount( 1, $gate, 'Exactly one sentrygate_gate Set-Cookie must be sent' );
		$this->assertSame( '/wp/', $gate[0]['options']['path'] );
	}

	public function test_issue_clears_legacy_path_only_when_cookie_present(): void {
		$_COOKIE['sentrygate_gate'] = 'stale';

		$challenge = new SentryGate_Login_Challenge();
		$method    = new ReflectionMethod( $challenge, 'issue_gate_cookie' );
		$method->setAccessible( true );
		$method->invoke( $challenge );

		$gate_headers = array_values(
			array_filter(
				SentryGate_Cookie_Path::$test_jar ?? array(),
				static fn( array $row ): bool => 'sentrygate_gate' === $row['name']
			)
		);

		// One expire on legacy "/" + one set on "/wp/".
		$this->assertCount( 2, $gate_headers );
		$paths = array_map( static fn( array $row ): string => (string) $row['options']['path'], $gate_headers );
		$this->assertContains( '/', $paths );
		$this->assertContains( '/wp/', $paths );

		$expired = array_values(
			array_filter( $gate_headers, static fn( array $row ): bool => '' === $row['value'] )
		);
		$this->assertCount( 1, $expired );
		$this->assertSame( '/', $expired[0]['options']['path'] );
	}

	public function test_login_security_headers_are_slim_without_csp(): void {
		$GLOBALS['pagenow'] = 'wp-login.php';
		$mod                = new SentryGate_Security_Headers();
		$mod->send_headers();

		$joined = implode( "\n", SentryGate_Security_Headers::$test_headers ?? array() );
		$this->assertStringContainsString( 'X-Frame-Options:', $joined );
		$this->assertStringContainsString( 'X-Content-Type-Options:', $joined );
		$this->assertStringNotContainsString( 'Content-Security-Policy', $joined );
		$this->assertStringNotContainsString( 'Permissions-Policy:', $joined );

		$size = $this->sentrygate_contributed_header_bytes( SentryGate_Security_Headers::$test_headers ?? array() );
		$this->assertLessThan( 512, $size, 'Slim login headers should stay well under 512 bytes' );
	}

	public function test_security_headers_not_duplicated_on_second_call(): void {
		$mod = new SentryGate_Security_Headers();
		$mod->send_headers();
		$count = count( SentryGate_Security_Headers::$test_headers ?? array() );
		$mod->send_headers();
		$this->assertSame( $count, count( SentryGate_Security_Headers::$test_headers ?? array() ) );
	}

	public function test_valid_gate_skips_nocache_headers_on_login(): void {
		$challenge = new SentryGate_Login_Challenge();
		$issue     = new ReflectionMethod( $challenge, 'issue_gate_cookie' );
		$issue->setAccessible( true );
		$issue->invoke( $challenge );

		SentryGate_Symbol_Challenge::$test_nocache_calls   = 0;
		SentryGate_Symbol_Challenge::$test_nocache_headers = array();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$challenge->gate_login();

		$this->assertSame( 0, SentryGate_Symbol_Challenge::$test_nocache_calls );
		$joined = implode( "\n", SentryGate_Symbol_Challenge::$test_nocache_headers ?? array() );
		$this->assertStringNotContainsString( 'X-LiteSpeed-Cache-Control', $joined );
		$this->assertStringNotContainsString( 'CDN-Cache-Control', $joined );
	}

	public function test_challenge_page_still_sends_nocache_headers(): void {
		SentryGate_Symbol_Challenge::$test_nocache_calls   = 0;
		SentryGate_Symbol_Challenge::$test_nocache_headers = array();

		SentryGate_Symbol_Challenge::send_nocache_headers();

		$this->assertSame( 1, SentryGate_Symbol_Challenge::$test_nocache_calls );
		$joined = implode( "\n", SentryGate_Symbol_Challenge::$test_nocache_headers ?? array() );
		$this->assertStringContainsString( 'X-LiteSpeed-Cache-Control: no-cache', $joined );
		$this->assertStringContainsString( 'CDN-Cache-Control: no-store', $joined );

		// render_challenge_page() still invokes send_nocache_headers() for the gate UI.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/modules/class-sentrygate-login-challenge.php' );
		$this->assertIsString( $source );
		$this->assertMatchesRegularExpression(
			'/function render_challenge_page\b[\s\S]*?send_nocache_headers\s*\(/',
			$source
		);
	}

	public function test_gate_cookie_plus_login_headers_budget(): void {
		$GLOBALS['pagenow'] = 'wp-login.php';

		$challenge = new SentryGate_Login_Challenge();
		$method    = new ReflectionMethod( $challenge, 'issue_gate_cookie' );
		$method->setAccessible( true );
		$method->invoke( $challenge );

		$mod = new SentryGate_Security_Headers();
		$mod->send_headers();

		$header_lines = SentryGate_Security_Headers::$test_headers ?? array();
		foreach ( SentryGate_Cookie_Path::$test_jar ?? array() as $row ) {
			$header_lines[] = $this->format_set_cookie_header( $row );
		}

		$size = $this->sentrygate_contributed_header_bytes( $header_lines );
		// Before: dual gate cookies (~2× ~180 B) + full CSP (~200+ B) easily 600–900 B from SentryGate alone.
		// After: one session cookie + slim login headers should stay comfortably under 1 kB.
		$this->assertLessThan( 1024, $size, 'SentryGate login-POST header contribution must stay under 1 KiB' );
		$this->assertCount( 1, array_filter( SentryGate_Cookie_Path::$test_jar ?? array(), static fn( array $r ): bool => 'sentrygate_gate' === $r['name'] && '' !== $r['value'] ) );
	}

	/**
	 * @param list<string> $headers Header lines.
	 */
	private function sentrygate_contributed_header_bytes( array $headers ): int {
		$total = 0;
		foreach ( $headers as $line ) {
			$total += strlen( $line ) + 2; // CRLF.
		}
		return $total;
	}

	/**
	 * @param array{name: string, value: string, options: array<string, mixed>} $row Cookie row.
	 */
	private function format_set_cookie_header( array $row ): string {
		$parts = array( $row['name'] . '=' . $row['value'] );
		$opts  = $row['options'];
		if ( isset( $opts['expires'] ) && (int) $opts['expires'] > 0 ) {
			$parts[] = 'expires=' . gmdate( 'D, d M Y H:i:s T', (int) $opts['expires'] );
		}
		if ( ! empty( $opts['path'] ) ) {
			$parts[] = 'path=' . $opts['path'];
		}
		if ( ! empty( $opts['domain'] ) ) {
			$parts[] = 'domain=' . $opts['domain'];
		}
		if ( ! empty( $opts['secure'] ) ) {
			$parts[] = 'secure';
		}
		if ( ! empty( $opts['httponly'] ) ) {
			$parts[] = 'HttpOnly';
		}
		if ( ! empty( $opts['samesite'] ) ) {
			$parts[] = 'SameSite=' . $opts['samesite'];
		}
		return 'Set-Cookie: ' . implode( '; ', $parts );
	}
}
