<?php
/**
 * Security headers module.
 *
 * @package SentryGate
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SentryGate_Security_Headers
 */
class SentryGate_Security_Headers {

	/**
	 * Whether headers were already emitted for this request.
	 *
	 * @var bool
	 */
	private static bool $sent = false;

	/**
	 * Optional test capture: when non-null, emit_header() records instead of header().
	 *
	 * @var list<string>|null
	 */
	public static ?array $test_headers = null;

	/**
	 * Reset the once-per-request guard (unit tests only).
	 *
	 * @internal
	 */
	public static function reset_sent_flag(): void {
		self::$sent = false;
	}

	/**
	 * Emit one HTTP header (or record into $test_headers during unit tests).
	 */
	private function emit_header( string $line ): void {
		if ( null !== self::$test_headers ) {
			self::$test_headers[] = $line;
			return;
		}
		header( $line );
	}

	/**
	 * Register hooks.
	 *
	 * @param SentryGate_Loader $loader Loader.
	 */
	public function register( SentryGate_Loader $loader ): void {
		if ( ! SentryGate_Options::module_enabled( 'security_headers' ) ) {
			return;
		}

		$loader->add_action( 'send_headers', $this, 'send_headers' );
		$loader->add_action( 'login_init', $this, 'send_headers' );
		$loader->add_action( 'admin_init', $this, 'send_headers' );
	}

	/**
	 * Emit configured security headers (once per request).
	 *
	 * On wp-login.php only compact headers are sent so combined Set-Cookie
	 * responses (Core + 2FA plugins + SentryGate) stay under nginx proxy buffers.
	 */
	public function send_headers(): void {
		if ( self::$sent ) {
			return;
		}
		if ( null === self::$test_headers && headers_sent() ) {
			return;
		}
		self::$sent = true;

		$slim = $this->is_login_request();

		if ( SentryGate_Options::get( 'header_x_frame_options' ) ) {
			$value = (string) SentryGate_Options::get( 'header_x_frame_value', 'SAMEORIGIN' );
			$this->emit_header( 'X-Frame-Options: ' . $value );
		}

		if ( SentryGate_Options::get( 'header_x_content_type' ) ) {
			$this->emit_header( 'X-Content-Type-Options: nosniff' );
		}

		if ( SentryGate_Options::get( 'header_referrer_policy' ) ) {
			$value = (string) SentryGate_Options::get( 'header_referrer_value', 'strict-origin-when-cross-origin' );
			$this->emit_header( 'Referrer-Policy: ' . $value );
		}

		if ( SentryGate_Options::get( 'header_hsts' ) && is_ssl() ) {
			$max = (int) SentryGate_Options::get( 'header_hsts_max_age', 31536000 );
			$this->emit_header( 'Strict-Transport-Security: max-age=' . $max . '; includeSubDomains' );
		}

		// Skip bulky CSP / Permissions-Policy on login to reduce header pressure.
		if ( $slim ) {
			$this->emit_header( 'X-Permitted-Cross-Domain-Policies: none' );
			return;
		}

		if ( SentryGate_Options::get( 'header_csp' ) ) {
			$policy = (string) SentryGate_Options::get( 'header_csp_policy', '' );
			$policy = trim( str_replace( array( "\r", "\n" ), ' ', $policy ) );
			$name   = SentryGate_Options::get( 'header_csp_report_only' )
				? 'Content-Security-Policy-Report-Only'
				: 'Content-Security-Policy';
			if ( $policy ) {
				$this->emit_header( $name . ': ' . $policy );
			}
		}

		$this->emit_header( 'Permissions-Policy: geolocation=(), microphone=(), camera=()' );
		$this->emit_header( 'X-Permitted-Cross-Domain-Policies: none' );
	}

	/**
	 * Whether the current request is the WordPress login screen.
	 */
	private function is_login_request(): bool {
		if ( did_action( 'login_init' ) > 0 ) {
			return true;
		}

		if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
			return true;
		}

		return false;
	}

	/**
	 * Module status.
	 *
	 * @return array{status: string, label: string, message: string}
	 */
	public static function status(): array {
		if ( ! SentryGate_Options::module_enabled( 'security_headers' ) ) {
			return array(
				'status'  => 'inactive',
				'label'   => __( 'Browser protection', 'wiedenroth-technologies-sentrygate' ),
				'message' => __( 'Module disabled.', 'wiedenroth-technologies-sentrygate' ),
			);
		}

		$csp_ro = (bool) SentryGate_Options::get( 'header_csp_report_only' );
		return array(
			'status'  => 'active',
			'label'   => __( 'Browser protection', 'wiedenroth-technologies-sentrygate' ),
			'message' => $csp_ro
				? __( 'Headers active (CSP in report-only mode).', 'wiedenroth-technologies-sentrygate' )
				: __( 'Headers active (CSP enforcing).', 'wiedenroth-technologies-sentrygate' ),
		);
	}
}
