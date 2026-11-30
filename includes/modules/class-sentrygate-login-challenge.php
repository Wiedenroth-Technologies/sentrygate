<?php
/**
 * Login challenge: pre-login symbol gate, session cookie, honeypot, timing, rate limit.
 *
 * Fully self-hosted – no third-party requests, no image CAPTCHA.
 *
 * @package SentryGate
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SentryGate_Login_Challenge
 */
class SentryGate_Login_Challenge {

	public const TRANSIENT_PREFIX = 'sentrygate_chal_';

	public const COOKIE_GATE = 'sentrygate_gate';

	/**
	 * Max cookie lifetime (browser session ends sooner when the tab/browser closes).
	 */
	private const GATE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Whether this request already counted a challenge failure.
	 *
	 * @var bool
	 */
	private bool $failure_recorded = false;

	/**
	 * Register hooks.
	 *
	 * @param SentryGate_Loader $loader Loader.
	 */
	public function register( SentryGate_Loader $loader ): void {
		if ( ! SentryGate_Options::module_enabled( 'login_challenge' ) ) {
			return;
		}

		$loader->add_action( 'login_init', $this, 'gate_login', 5 );
		$loader->add_action( 'login_enqueue_scripts', $this, 'enqueue' );
		$loader->add_action( 'login_form_login', $this, 'maybe_block_locked' );
		// After password auth (20): without a gate cookie, replace success and credential errors.
		$loader->add_filter( 'authenticate', $this, 'require_gate', 25, 3 );
		$loader->add_action( 'wp_login_failed', $this, 'on_login_failed', 10, 2 );
		$loader->add_action( 'wp_login', $this, 'on_login_success', 10, 2 );
		$loader->add_action( 'wp_ajax_nopriv_sentrygate_new_challenge', $this, 'ajax_new_challenge' );
		$loader->add_action( 'wp_ajax_sentrygate_new_challenge', $this, 'ajax_new_challenge' );
		$loader->add_action( 'wp_ajax_nopriv_sentrygate_challenge_state', $this, 'ajax_challenge_state' );
		$loader->add_action( 'wp_ajax_sentrygate_challenge_state', $this, 'ajax_challenge_state' );
		$loader->add_action( 'wp_ajax_nopriv_sentrygate_complete_challenge', $this, 'ajax_complete_challenge' );
		$loader->add_action( 'wp_ajax_sentrygate_complete_challenge', $this, 'ajax_complete_challenge' );
	}

	/**
	 * Show the challenge before username/password, or pass through if the session cookie is valid.
	 */
	public function gate_login(): void {
		if ( is_user_logged_in() || $this->should_skip_action() ) {
			return;
		}

		$ip = SentryGate_IP::get();
		if ( SentryGate_Rate_Limit::is_locked( $ip ) ) {
			$this->render_locked( $ip );
		}

		// Pass through to the real login form without extra cache-control headers
		// (LiteSpeed / CDN) once the gate cookie is already valid.
		if ( $this->has_valid_gate() ) {
			return;
		}

		// Challenge delivery / evaluation only (keeps page caches from storing the gate).
		SentryGate_Symbol_Challenge::send_nocache_headers();

		$error   = null;
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		// Nonce is verified inside process_challenge_post().
		$gate_posted = isset( $_POST['sentrygate_gate'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( 'POST' === $method && $gate_posted ) {
			$error = $this->process_challenge_post( $ip );
			if ( ! is_wp_error( $error ) ) {
				$this->issue_gate_cookie();
				wp_safe_redirect( $this->continue_url() );
				exit;
			}
		}

		$this->render_challenge_page( $error instanceof WP_Error ? $error : null );
		exit;
	}

	/**
	 * Enqueue assets only on the challenge screen.
	 */
	public function enqueue(): void {
		if ( $this->has_valid_gate() || $this->should_skip_action() ) {
			return;
		}

		$mode = (string) SentryGate_Options::get( 'challenge_mode', 'full' );

		$css = SENTRYGATE_PLUGIN_DIR . 'assets/css/login-challenge.css';
		wp_enqueue_style(
			'sentrygate-login-challenge',
			SENTRYGATE_PLUGIN_URL . 'assets/css/login-challenge.css',
			array(),
			is_readable( $css ) ? (string) filemtime( $css ) : SENTRYGATE_VERSION
		);

		$js = SENTRYGATE_PLUGIN_DIR . 'assets/js/login-challenge.js';
		wp_enqueue_script(
			'sentrygate-login-challenge',
			SENTRYGATE_PLUGIN_URL . 'assets/js/login-challenge.js',
			array(),
			is_readable( $js ) ? (string) filemtime( $js ) : SENTRYGATE_VERSION,
			true
		);

		$token = $this->create_challenge();

		wp_localize_script(
			'sentrygate-login-challenge',
			'SentryGateChallenge',
			array(
				'mode'      => $mode,
				'token'     => $token,
				'expiresIn' => SentryGate_Symbol_Challenge::expires_in( $token ),
				'ajaxUrl'   => $this->ajax_url(),
				'i18n'      => array(
					'prompt'  => __( 'Choose the symbol:', 'wiedenroth-technologies-sentrygate' ),
					'refresh' => __( 'Other symbols', 'wiedenroth-technologies-sentrygate' ),
					'locked'  => __( 'Too many failed attempts. Please try again later.', 'wiedenroth-technologies-sentrygate' ),
				),
			)
		);
	}

	/**
	 * Reject login attempts that skip the gate (direct POST of credentials).
	 *
	 * @param WP_User|WP_Error|null $user     User.
	 * @param string                $username Username.
	 * @param string                $password Password.
	 * @return WP_User|WP_Error|null
	 */
	public function require_gate( $user, string $username, string $password ) {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return $user;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return $user;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return $user;
		}

		if ( '' === $username && '' === $password ) {
			return $user;
		}

		if ( $this->has_valid_gate() ) {
			return $user;
		}

		return new WP_Error(
			'sentrygate_gate',
			__( '<strong>Error:</strong> Please complete the security check first.', 'wiedenroth-technologies-sentrygate' )
		);
	}

	/**
	 * Block login form rendering if locked.
	 */
	public function maybe_block_locked(): void {
		$ip = SentryGate_IP::get();
		if ( SentryGate_Rate_Limit::is_locked( $ip ) ) {
			$this->render_locked( $ip );
		}
	}

	/**
	 * Record failed password attempts.
	 *
	 * @param string        $username Username.
	 * @param WP_Error|null $error    Auth error.
	 */
	public function on_login_failed( string $username, mixed $error = null ): void {
		if ( $this->failure_recorded ) {
			return;
		}
		if ( class_exists( 'SentryGate_Two_Factor' ) && SentryGate_Two_Factor::is_pending_error( $error ) ) {
			return;
		}
		SentryGate_Rate_Limit::record_failure( SentryGate_IP::get(), $username );
	}

	/**
	 * Clear rate limit on success.
	 *
	 * @param string  $user_login Login.
	 * @param WP_User $user       User.
	 */
	public function on_login_success( string $user_login, WP_User $user ): void {
		unset( $user_login, $user );
		SentryGate_Rate_Limit::clear( SentryGate_IP::get() );
	}

	/**
	 * Create a new challenge token (HMAC-signed; no transient).
	 */
	public function create_challenge(): string {
		$token = SentryGate_Symbol_Challenge::create();
		$GLOBALS['sentrygate_challenge_token'] = $token;

		return $token;
	}

	/**
	 * AJAX: mint a new challenge and return markup.
	 *
	 * No WordPress nonce – clients may restore a tab after the nonce expires (bfcache).
	 * Abuse is limited by the existing IP lockout / rate limit.
	 */
	public function ajax_new_challenge(): void {
		$ip = SentryGate_IP::get();
		if ( SentryGate_Rate_Limit::is_locked( $ip ) ) {
			wp_send_json_error(
				array(
					'locked'    => true,
					'remaining' => SentryGate_Rate_Limit::remaining_seconds( $ip ),
					'message'   => __( 'Too many failed attempts. Please try again later.', 'wiedenroth-technologies-sentrygate' ),
				)
			);
		}

		$token = $this->create_challenge();
		$data  = SentryGate_Symbol_Challenge::get( $token );

		ob_start();
		$this->render_choice_markup( is_array( $data ) ? $data : array() );
		$html = ob_get_clean();

		wp_send_json_success(
			array(
				'token'     => $token,
				'expiresIn' => SentryGate_Symbol_Challenge::expires_in( $token ),
				'html'      => is_string( $html ) ? $html : '',
			)
		);
	}

	/**
	 * AJAX: frontend bootstrap for MemberGate (and other custom login UIs).
	 */
	public function ajax_challenge_state(): void {
		// Optional nonce when present; do not reject solely on a stale nonce (bfcache / long-lived tabs).
		if ( isset( $_REQUEST['nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$nonce = sanitize_text_field( wp_unslash( (string) $_REQUEST['nonce'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( '' !== $nonce && ! wp_verify_nonce( $nonce, 'sentrygate_challenge' ) ) {
				// Ignore stale nonce; rate limiting still applies below.
				unset( $nonce );
			}
		}

		$ip = SentryGate_IP::get();
		if ( SentryGate_Rate_Limit::is_locked( $ip ) ) {
			wp_send_json_success(
				array(
					'active'    => true,
					'passed'    => false,
					'locked'    => true,
					'remaining' => SentryGate_Rate_Limit::remaining_seconds( $ip ),
				)
			);
		}

		if ( $this->has_valid_gate() ) {
			wp_send_json_success(
				array(
					'active' => true,
					'passed' => true,
					'locked' => false,
				)
			);
		}

		$mode  = (string) SentryGate_Options::get( 'challenge_mode', 'full' );
		$token = $this->create_challenge();
		$data  = SentryGate_Symbol_Challenge::get( $token );
		$html  = '';
		if ( 'full' === $mode ) {
			ob_start();
			$this->render_choice_markup( is_array( $data ) ? $data : array() );
			$html = (string) ob_get_clean();
		}

		wp_send_json_success(
			array(
				'active'        => true,
				'passed'        => false,
				'locked'        => false,
				'mode'          => $mode,
				'token'         => $token,
				'expiresIn'     => SentryGate_Symbol_Challenge::expires_in( $token ),
				'html'          => $html,
				'completeNonce' => wp_create_nonce( 'sentrygate_gate' ),
				'minTime'       => (int) SentryGate_Options::get( 'challenge_min_time', 2 ),
			)
		);
	}

	/**
	 * AJAX: validate the challenge and issue the gate cookie (no wp-login.php).
	 */
	public function ajax_complete_challenge(): void {
		check_ajax_referer( 'sentrygate_gate', 'nonce' );

		$ip = SentryGate_IP::get();
		if ( SentryGate_Rate_Limit::is_locked( $ip ) ) {
			wp_send_json_error(
				array(
					'locked'    => true,
					'remaining' => SentryGate_Rate_Limit::remaining_seconds( $ip ),
					'message'   => __( 'Too many failed attempts. Please try again later.', 'wiedenroth-technologies-sentrygate' ),
				)
			);
		}

		if ( $this->has_valid_gate() ) {
			wp_send_json_success( array( 'passed' => true ) );
		}

		$result = $this->process_challenge_post( $ip, true );
		if ( is_wp_error( $result ) ) {
			$payload = array(
				'message' => wp_strip_all_tags( $result->get_error_message() ),
				'code'    => $result->get_error_code(),
			);

			if ( SentryGate_Symbol_Challenge::is_soft_failure( $result ) ) {
				$token = $this->create_challenge();
				$data  = SentryGate_Symbol_Challenge::get( $token );
				ob_start();
				$this->render_choice_markup( is_array( $data ) ? $data : array() );
				$payload['token']     = $token;
				$payload['expiresIn'] = SentryGate_Symbol_Challenge::expires_in( $token );
				$payload['html']      = (string) ob_get_clean();
				$payload['refresh']   = true;
			}

			wp_send_json_error( $payload );
		}

		$this->issue_gate_cookie();
		wp_send_json_success( array( 'passed' => true ) );
	}

	/**
	 * Module status.
	 *
	 * @return array{status: string, label: string, message: string}
	 */
	public static function status(): array {
		if ( ! SentryGate_Options::module_enabled( 'login_challenge' ) ) {
			return array(
				'status'  => 'inactive',
				'label'   => __( 'Login protection', 'wiedenroth-technologies-sentrygate' ),
				'message' => __( 'Disabled – login without extra protection against bots.', 'wiedenroth-technologies-sentrygate' ),
			);
		}

		$mode = (string) SentryGate_Options::get( 'challenge_mode', 'full' );
		$msg  = 'lightweight' === $mode
			? __( 'Check before login (honeypot + timing), then a session cookie.', 'wiedenroth-technologies-sentrygate' )
			: __( 'Symbol choice before login, then a session cookie. Direct POSTs without a cookie are rejected.', 'wiedenroth-technologies-sentrygate' );

		return array(
			'status'  => 'active',
			'label'   => __( 'Login protection', 'wiedenroth-technologies-sentrygate' ),
			'message' => $msg,
		);
	}

	/**
	 * Whether the current login action should skip the gate.
	 */
	private function should_skip_action(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['action'] ) ) : 'login';
		if ( '' === $action ) {
			$action = 'login';
		}

		$skip = array(
			'logout',
			'loggedout',
			'rp',
			'resetpass',
			'postpass',
			'confirmaction',
			'confirm_admin_email',
			'checkemail',
			'sentrygate_tfa',
		);

		return in_array( $action, $skip, true );
	}

	/**
	 * Valid HMAC session cookie?
	 */
	public function has_valid_gate(): bool {
		if ( empty( $_COOKIE[ self::COOKIE_GATE ] ) ) {
			return false;
		}

		$raw   = sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE_GATE ] ) );
		$parts = explode( '|', $raw );
		if ( 4 !== count( $parts ) ) {
			return false;
		}

		[ $version, $exp, $nonce, $sig ] = $parts;
		if ( '1' !== $version || (int) $exp < time() || ! preg_match( '/^[a-f0-9]{32}$/', $nonce ) ) {
			return false;
		}

		$payload  = $version . '|' . $exp . '|' . $nonce;
		$expected = hash_hmac( 'sha256', $payload, $this->gate_secret() );

		return hash_equals( $expected, $sig );
	}

	/**
	 * Issue an HttpOnly session cookie (browser session; HMAC max. 12h).
	 *
	 * Sets once on the canonical path (see SentryGate_Cookie_Path). When a
	 * leftover dual-path cookie is present in the request, expires it on the
	 * alternate path so old Set-Cookie pairs are cleaned up without always
	 * sending an extra header.
	 */
	private function issue_gate_cookie(): void {
		$exp     = time() + self::GATE_TTL;
		$nonce   = bin2hex( random_bytes( 16 ) );
		$payload = '1|' . $exp . '|' . $nonce;
		$value   = $payload . '|' . hash_hmac( 'sha256', $payload, $this->gate_secret() );

		$domain = defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : '';
		$secure = is_ssl();
		$path   = SentryGate_Cookie_Path::for_auth_cookies();

		$this->maybe_clear_legacy_gate_cookie( $path, $domain, $secure );

		SentryGate_Cookie_Path::set(
			self::COOKIE_GATE,
			$value,
			array(
				'expires'  => 0,
				'path'     => $path,
				'domain'   => $domain,
				'secure'   => $secure,
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		$_COOKIE[ self::COOKIE_GATE ] = $value;
	}

	/**
	 * Expire the gate cookie on the canonical path (and legacy alternate if present).
	 */
	public function clear_gate_cookie(): void {
		$domain = defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : '';
		$secure = is_ssl();
		$path   = SentryGate_Cookie_Path::for_auth_cookies();

		$this->expire_gate_cookie_on_path( $path, $domain, $secure );
		$this->maybe_clear_legacy_gate_cookie( $path, $domain, $secure );

		unset( $_COOKIE[ self::COOKIE_GATE ] );
	}

	/**
	 * Expire a leftover cookie on the non-canonical path only when the browser sent it.
	 */
	private function maybe_clear_legacy_gate_cookie( string $canonical, string $domain, bool $secure ): void {
		if ( empty( $_COOKIE[ self::COOKIE_GATE ] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- presence check only.
			return;
		}

		$legacy = SentryGate_Cookie_Path::legacy_alternate_path( $canonical );
		if ( null === $legacy ) {
			return;
		}

		$this->expire_gate_cookie_on_path( $legacy, $domain, $secure );
	}

	/**
	 * Send an expired Set-Cookie for the gate cookie on one path.
	 */
	private function expire_gate_cookie_on_path( string $path, string $domain, bool $secure ): void {
		SentryGate_Cookie_Path::set(
			self::COOKIE_GATE,
			'',
			array(
				'expires'  => time() - YEAR_IN_SECONDS,
				'path'     => $path,
				'domain'   => $domain,
				'secure'   => $secure,
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * admin-ajax.php URL (works when WordPress lives in a subdirectory).
	 */
	private function ajax_url(): string {
		return admin_url( 'admin-ajax.php' );
	}

	/**
	 * Form action for the gate (respects hidden login URL + subdirectory).
	 */
	private function gate_form_action(): string {
		return site_url( 'wp-login.php', 'login_post' );
	}

	/**
	 * Secret for the gate HMAC.
	 */
	private function gate_secret(): string {
		return wp_salt( 'auth' ) . '|sentrygate_gate';
	}

	/**
	 * Validate the challenge POST. True on success, WP_Error otherwise.
	 *
	 * @param string $ip                    Client IP.
	 * @param bool   $nonce_already_checked Skip form nonce (AJAX already verified).
	 * @return bool|WP_Error True on success.
	 */
	private function process_challenge_post( string $ip, bool $nonce_already_checked = false ): bool|WP_Error {
		if ( ! $nonce_already_checked ) {
			if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ), 'sentrygate_gate' ) ) {
				$this->record_challenge_failure( $ip, '' );
				return new WP_Error( 'sentrygate_nonce', __( 'Security check invalid. Please try again.', 'wiedenroth-technologies-sentrygate' ) );
			}
		}

		$honeypot = isset( $_POST['sentrygate_website'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['sentrygate_website'] ) ) : '';
		if ( '' !== trim( $honeypot ) ) {
			$this->record_challenge_failure( $ip, '' );
			return new WP_Error( 'sentrygate_bot', __( 'Security check failed.', 'wiedenroth-technologies-sentrygate' ) );
		}

		$token    = isset( $_POST['sentrygate_challenge_token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['sentrygate_challenge_token'] ) ) : '';
		$min_time = (int) SentryGate_Options::get( 'challenge_min_time', 2 );
		$mode     = (string) SentryGate_Options::get( 'challenge_mode', 'full' );

		// Signature/expiry first (soft). Min-age only for valid tokens (server iat).
		if ( 'lightweight' === $mode ) {
			$parsed = SentryGate_Symbol_Challenge::inspect( $token );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}
			$age = SentryGate_Symbol_Challenge::meets_min_age_for_payload( $parsed, $min_time );
			if ( is_wp_error( $age ) ) {
				$this->record_challenge_failure( $ip, '' );
				return $age;
			}
			return true;
		}

		$choice = isset( $_POST['sentrygate_choice'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['sentrygate_choice'] ) ) : '';
		$result = SentryGate_Symbol_Challenge::verify( $token, $choice, $min_time );
		if ( is_wp_error( $result ) ) {
			if ( ! SentryGate_Symbol_Challenge::is_soft_failure( $result ) ) {
				$this->record_challenge_failure( $ip, '' );
			}
			return $result;
		}

		return true;
	}

	/**
	 * Standalone challenge page (no username/password fields).
	 *
	 * @param WP_Error|null $error Error from a failed POST.
	 */
	private function render_challenge_page( ?WP_Error $error ): void {
		SentryGate_Symbol_Challenge::send_nocache_headers();

		$wp_error = $error instanceof WP_Error ? $error : new WP_Error();
		$message  = '<p class="message">' . esc_html__( 'Please briefly confirm that you are not a bot. The login will appear after that.', 'wiedenroth-technologies-sentrygate' ) . '</p>';

		login_header( __( 'Security check', 'wiedenroth-technologies-sentrygate' ), $message, $wp_error );

		$mode  = (string) SentryGate_Options::get( 'challenge_mode', 'full' );
		$token = isset( $GLOBALS['sentrygate_challenge_token'] ) ? (string) $GLOBALS['sentrygate_challenge_token'] : '';
		if ( '' === $token ) {
			$token = $this->create_challenge();
		}
		$data = SentryGate_Symbol_Challenge::get( $token );
		?>
		<form name="sentrygate-gateform" id="sentrygate-gateform" action="<?php echo esc_url( $this->gate_form_action() ); ?>" method="post">
			<input type="hidden" name="sentrygate_gate" value="1" />
			<?php wp_nonce_field( 'sentrygate_gate' ); ?>
			<?php $this->hidden_context_fields(); ?>

			<div id="sentrygate-challenge" class="sentrygate-challenge" data-mode="<?php echo esc_attr( $mode ); ?>" data-expires-in="<?php echo esc_attr( (string) SentryGate_Symbol_Challenge::expires_in( $token ) ); ?>">
				<div class="sentrygate-hp" aria-hidden="true">
					<label for="sentrygate_website"><?php esc_html_e( 'Website', 'wiedenroth-technologies-sentrygate' ); ?></label>
					<input type="text" name="sentrygate_website" id="sentrygate_website" value="" tabindex="-1" autocomplete="off" />
				</div>
				<input type="hidden" name="sentrygate_challenge_token" id="sentrygate_challenge_token" value="<?php echo esc_attr( $token ); ?>" />

				<?php if ( 'full' === $mode ) : ?>
					<div id="sentrygate-choice-wrap">
						<?php $this->render_choice_markup( is_array( $data ) ? $data : array() ); ?>
					</div>
				<?php else : ?>
					<p class="sentrygate-choice__prompt"><?php esc_html_e( 'Click Continue to go to the login.', 'wiedenroth-technologies-sentrygate' ); ?></p>
				<?php endif; ?>
			</div>

			<p class="submit">
				<button type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large">
					<?php esc_html_e( 'Continue to login', 'wiedenroth-technologies-sentrygate' ); ?>
				</button>
			</p>
		</form>
		<?php
		login_footer();
	}

	/**
	 * Keep redirect_to / reauth / interim-login across the gate.
	 */
	private function hidden_context_fields(): void {
		$keys = array( 'redirect_to', 'reauth', 'interim-login' );
		foreach ( $keys as $key ) {
			if ( ! isset( $_REQUEST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized immediately below.
			$raw   = wp_unslash( (string) $_REQUEST[ $key ] );
			$value = 'redirect_to' === $key ? esc_url_raw( $raw ) : sanitize_text_field( $raw );
			if ( '' === $value ) {
				continue;
			}
			printf(
				'<input type="hidden" name="%1$s" value="%2$s" />',
				esc_attr( $key ),
				esc_attr( $value )
			);
		}
	}

	/**
	 * URL to the real login form after a successful gate.
	 */
	private function continue_url(): string {
		$url  = site_url( 'wp-login.php', 'login' );
		$keys = array( 'redirect_to', 'reauth', 'interim-login' );
		$args = array();
		foreach ( $keys as $key ) {
			if ( ! isset( $_REQUEST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized immediately below.
			$raw   = wp_unslash( (string) $_REQUEST[ $key ] );
			$value = 'redirect_to' === $key ? esc_url_raw( $raw ) : sanitize_text_field( $raw );
			if ( '' === $value ) {
				continue;
			}
			$args[ $key ] = $value;
		}
		return empty( $args ) ? $url : add_query_arg( $args, $url );
	}

	/**
	 * Locked-out screen.
	 *
	 * @param string $ip Client IP.
	 */
	private function render_locked( string $ip ): void {
		SentryGate_Symbol_Challenge::send_nocache_headers();

		$secs = SentryGate_Rate_Limit::remaining_seconds( $ip );
		login_header(
			__( 'Locked out', 'wiedenroth-technologies-sentrygate' ),
			'<p class="message">' . esc_html(
				sprintf(
					/* translators: %d: seconds */
					__( 'Too many failed attempts. Please try again in %d seconds.', 'wiedenroth-technologies-sentrygate' ),
					$secs
				)
			) . '</p>'
		);
		login_footer();
		exit;
	}

	/**
	 * Record a challenge failure once per request.
	 *
	 * @param string $ip       IP.
	 * @param string $username Username.
	 */
	private function record_challenge_failure( string $ip, string $username ): void {
		SentryGate_Rate_Limit::record_failure( $ip, $username );
		$this->failure_recorded = true;
	}

	/**
	 * Symbol buttons / radios for the current challenge.
	 *
	 * @param array<string, mixed> $data Challenge payload.
	 */
	private function render_choice_markup( array $data ): void {
		SentryGate_Symbol_Challenge::render_markup( $data );
	}
}
