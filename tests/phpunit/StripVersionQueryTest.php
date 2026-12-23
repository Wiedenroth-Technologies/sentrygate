<?php
/**
 * Unit tests for asset ?ver= → ?v=<hash> rewriting.
 *
 * @package SentryGate
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * @covers SentryGate_Interface_Hardening::strip_version_query
 */
class StripVersionQueryTest extends TestCase {

	private SentryGate_Interface_Hardening $hardening;

	/** @var string */
	private string $fixture_dir;

	/** @var string */
	private string $fixture_file;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['sentrygate_test_is_admin']    = false;
		$GLOBALS['sentrygate_test_siteurl']     = 'https://example.com/wp';
		$GLOBALS['sentrygate_test_home']        = 'https://example.com';
		$GLOBALS['sentrygate_test_content_url'] = 'https://example.com/wp/wp-content';

		$this->hardening    = new SentryGate_Interface_Hardening();
		$this->fixture_dir  = WP_CONTENT_DIR . '/sentrygate-test-assets';
		$this->fixture_file = $this->fixture_dir . '/style.css';

		if ( ! is_dir( $this->fixture_dir ) ) {
			mkdir( $this->fixture_dir, 0777, true );
		}
		file_put_contents( $this->fixture_file, "/* sentrygate test asset */\n" );
		touch( $this->fixture_file, 1_700_000_000 );
	}

	protected function tearDown(): void {
		if ( is_file( $this->fixture_file ) ) {
			unlink( $this->fixture_file );
		}
		if ( is_dir( $this->fixture_dir ) ) {
			rmdir( $this->fixture_dir );
		}
		parent::tearDown();
	}

	public function test_ver_is_replaced_with_opaque_eight_hex_hash(): void {
		$src = 'https://example.com/wp/wp-includes/css/admin-bar.min.css?ver=6.8.1';
		$out = $this->hardening->strip_version_query( $src );

		$this->assertStringNotContainsString( 'ver=', $out );
		$this->assertStringNotContainsString( '6.8.1', $out );
		$this->assertMatchesRegularExpression( '/\?v=[0-9a-f]{8}$/', $out );
		$this->assertSame(
			'https://example.com/wp/wp-includes/css/admin-bar.min.css',
			strtok( $out, '?' )
		);
	}

	public function test_other_query_params_and_fragment_are_preserved(): void {
		$src = 'https://fonts.googleapis.com/css?family=Open+Sans:400,700&ver=1.2.3#subset';
		$out = $this->hardening->strip_version_query( $src );

		$this->assertStringNotContainsString( 'ver=', $out );
		$this->assertStringNotContainsString( '1.2.3', $out );
		$this->assertStringContainsString( 'family=Open+Sans:400,700', $out );
		$this->assertStringEndsWith( '#subset', $out );
		$this->assertMatchesRegularExpression( '/[?&]v=[0-9a-f]{8}#subset$/', $out );
	}

	public function test_foo_and_ver_keeps_foo(): void {
		$src = 'https://cdn.example.com/lib.js?foo=bar&ver=1.2.3';
		$out = $this->hardening->strip_version_query( $src );

		$this->assertStringStartsWith( 'https://cdn.example.com/lib.js?foo=bar&v=', $out );
		$this->assertMatchesRegularExpression( '/\?foo=bar&v=[0-9a-f]{8}$/', $out );
		$this->assertStringNotContainsString( 'ver=', $out );
		$this->assertStringNotContainsString( '1.2.3', $out );
	}

	public function test_hash_changes_when_ver_changes(): void {
		$a = $this->hardening->strip_version_query( 'https://cdn.example.com/a.js?ver=1.0.0' );
		$b = $this->hardening->strip_version_query( 'https://cdn.example.com/a.js?ver=1.0.1' );

		$this->assertNotSame( $a, $b );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}$/', $this->extract_v( $a ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}$/', $this->extract_v( $b ) );
		$this->assertNotSame( $this->extract_v( $a ), $this->extract_v( $b ) );
	}

	public function test_hash_changes_when_local_filemtime_changes(): void {
		$url = 'https://example.com/wp/wp-content/sentrygate-test-assets/style.css?ver=1.0.0';

		$first = $this->hardening->strip_version_query( $url );
		touch( $this->fixture_file, 1_700_000_100 );
		clearstatcache( true, $this->fixture_file );
		$second = $this->hardening->strip_version_query( $url );

		$this->assertNotSame( $this->extract_v( $first ), $this->extract_v( $second ) );
		$this->assertStringNotContainsString( 'ver=', $first );
		$this->assertStringNotContainsString( 'ver=', $second );
	}

	public function test_same_input_yields_stable_hash(): void {
		$src = 'https://example.com/wp/wp-content/sentrygate-test-assets/style.css?ver=9.9.9';

		$a = $this->hardening->strip_version_query( $src );
		$b = $this->hardening->strip_version_query( $src );

		$this->assertSame( $a, $b );
		$this->assertMatchesRegularExpression( '/\?v=[0-9a-f]{8}$/', $a );
	}

	public function test_urls_without_ver_are_unchanged(): void {
		$cases = array(
			'https://example.com/wp/wp-includes/js/jquery.min.js',
			'https://fonts.googleapis.com/css?family=Roboto:400,700',
			'https://cdn.example.com/app.js?foo=bar#frag',
			'https://example.com/style.css?v=already',
		);

		foreach ( $cases as $src ) {
			$this->assertSame( $src, $this->hardening->strip_version_query( $src ), $src );
		}
	}

	public function test_admin_context_leaves_ver_intact(): void {
		$GLOBALS['sentrygate_test_is_admin'] = true;
		$src = 'https://example.com/wp/wp-includes/js/dist/block-editor.js?ver=6.8.1';
		$this->assertSame( $src, $this->hardening->strip_version_query( $src ) );
	}

	public function test_local_hash_differs_from_ver_only_external_hash(): void {
		$local    = $this->hardening->strip_version_query(
			'https://example.com/wp/wp-content/sentrygate-test-assets/style.css?ver=1.0.0'
		);
		$external = $this->hardening->strip_version_query(
			'https://cdn.example.com/style.css?ver=1.0.0'
		);

		$this->assertNotSame( $this->extract_v( $local ), $this->extract_v( $external ) );
	}

	/**
	 * Extract the v= cache-buster value from a rewritten URL.
	 */
	private function extract_v( string $url ): string {
		$query = parse_url( $url, PHP_URL_QUERY );
		$this->assertIsString( $query );
		parse_str( $query, $args );
		$this->assertArrayHasKey( 'v', $args );
		return (string) $args['v'];
	}
}
