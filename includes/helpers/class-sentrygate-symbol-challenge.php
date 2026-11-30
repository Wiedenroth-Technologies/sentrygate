<?php
/**
 * Shared symbol-choice challenge (login + public forms).
 *
 * Fully self-hosted – no third-party requests, no image CAPTCHA.
 * Challenges are HMAC-signed (stateless); single-use nonces live in the options table.
 *
 * @package SentryGate
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SentryGate_Symbol_Challenge
 */
class SentryGate_Symbol_Challenge {

	/**
	 * Legacy transient prefix (kept for uninstall/cleanup compatibility).
	 */
	public const TRANSIENT_PREFIX = 'sentrygate_chal_';

	/**
	 * Options-table prefix for consumed challenge nonces (autoload = no).
	 */
	public const USED_OPTION_PREFIX = 'sentrygate_chal_used_';

	/**
	 * Challenge lifetime in seconds.
	 */
	public const LIFETIME = 30 * MINUTE_IN_SECONDS;

	/**
	 * Soft-failure error codes that must not count toward lockout.
	 *
	 * @var array<int, string>
	 */
	private const SOFT_ERROR_CODES = array(
		'sentrygate_expired',
		'sentrygate_unknown',
	);

	/**
	 * Create a new challenge and return an HMAC-signed token.
	 *
	 * The token encodes prompt, choices, answer HMAC, expiry and a random nonce.
	 * No transient / object-cache write is required for validation.
	 */
	public static function create(): string {
		$catalog = self::symbols();
		$keys    = array_keys( $catalog );
		shuffle( $keys );

		$picked      = array_slice( $keys, 0, 4 );
		$correct_key = $picked[ random_int( 0, count( $picked ) - 1 ) ];
		$choices     = array();
		$correct_id  = '';

		foreach ( $picked as $key ) {
			$id        = bin2hex( random_bytes( 8 ) );
			$choices[] = array(
				'key' => $key,
				'id'  => $id,
			);
			if ( $key === $correct_key ) {
				$correct_id = $id;
			}
		}

		shuffle( $choices );

		$iat   = time();
		$exp   = $iat + self::LIFETIME;
		$nonce = bin2hex( random_bytes( 16 ) );

		$payload = array(
			'v'   => 1,
			'iat' => $iat,
			'exp' => $exp,
			'n'   => $nonce,
			'a'   => self::answer_mac( $correct_id ),
			'p'   => $catalog[ $correct_key ]['label'],
			'c'   => array_map(
				static function ( array $choice ): array {
					return array(
						'k' => (string) $choice['key'],
						'i' => (string) $choice['id'],
					);
				},
				$choices
			),
		);

		return self::seal( $payload );
	}

	/**
	 * Challenge payload for a token, or null if missing / invalid / expired.
	 *
	 * @return array{correct_id?: string, prompt: string, choices: array<int, array{key: string, id: string}>, created: int, expires_at: int, nonce: string}|null
	 */
	public static function get( string $token ): ?array {
		$parsed = self::parse( $token );
		if ( null === $parsed ) {
			return null;
		}

		if ( (int) $parsed['exp'] < time() ) {
			return null;
		}

		return self::to_public_data( $parsed );
	}

	/**
	 * Expiry unix timestamp encoded in a token, or 0 if unreadable.
	 */
	public static function expires_at( string $token ): int {
		$parsed = self::parse( $token );
		return null === $parsed ? 0 : (int) $parsed['exp'];
	}

	/**
	 * Remaining lifetime in seconds for a token (server clock), or 0 if unreadable/expired.
	 *
	 * Clients should schedule from this relative value, not from absolute unix timestamps.
	 */
	public static function expires_in( string $token ): int {
		$exp = self::expires_at( $token );
		if ( $exp <= 0 ) {
			return 0;
		}

		return max( 0, $exp - time() );
	}

	/**
	 * Parse + signature check + expiry. Soft-fails for invalid/expired tokens.
	 * Does not claim the nonce or check the answer.
	 *
	 * @return array<string, mixed>|WP_Error Parsed payload or soft-failure error.
	 */
	public static function inspect( string $token ): array|WP_Error {
		$token = trim( $token );

		if ( '' === $token ) {
			self::log_soft_failure( 'unknown' );
			return self::unknown_error();
		}

		$parsed = self::parse( $token );
		if ( null === $parsed ) {
			self::log_soft_failure( 'unknown' );
			return self::unknown_error();
		}

		if ( (int) $parsed['exp'] < time() ) {
			self::log_soft_failure( 'expired' );
			return self::expired_error();
		}

		return $parsed;
	}

	/**
	 * Server-side issue time from the signed token (iat, or exp − LIFETIME).
	 */
	public static function issued_at( string $token ): int {
		$parsed = self::parse( $token );
		if ( null === $parsed ) {
			return 0;
		}

		return self::issued_at_from_payload( $parsed );
	}

	/**
	 * Enforce a minimum age using only a valid signed token and server time.
	 *
	 * Invalid / expired tokens return the soft friendly failure (not a timing hard-fail).
	 *
	 * @return bool|WP_Error True when old enough.
	 */
	public static function meets_min_age( string $token, int $min_seconds ): bool|WP_Error {
		$parsed = self::inspect( $token );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		return self::meets_min_age_for_payload( $parsed, $min_seconds );
	}

	/**
	 * @param array<string, mixed> $parsed Parsed payload from inspect().
	 * @return bool|WP_Error True when old enough.
	 */
	public static function meets_min_age_for_payload( array $parsed, int $min_seconds ): bool|WP_Error {
		if ( $min_seconds <= 0 ) {
			return true;
		}

		$iat = self::issued_at_from_payload( $parsed );
		if ( $iat <= 0 || ( time() - $iat ) < $min_seconds ) {
			return new WP_Error(
				'sentrygate_timing',
				__( 'Please slow down a little – the form was submitted too quickly.', 'wiedenroth-technologies-sentrygate' )
			);
		}

		return true;
	}

	/**
	 * Verify a one-time token + choice.
	 *
	 * Order: signature/expiry (soft) → optional min-age (hard) → single-use claim → answer.
	 *
	 * @return bool|WP_Error True on success.
	 */
	public static function verify( string $token, string $choice, int $min_seconds = 0 ): bool|WP_Error {
		$choice = trim( $choice );

		$parsed = self::inspect( $token );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$age = self::meets_min_age_for_payload( $parsed, $min_seconds );
		if ( is_wp_error( $age ) ) {
			return $age;
		}

		$nonce = (string) $parsed['n'];

		// Atomic single-use lock: INSERT IGNORE into options (unique option_name).
		if ( ! self::claim_nonce( $nonce, (int) $parsed['exp'] ) ) {
			self::log_soft_failure( 'unknown' );
			return self::unknown_error();
		}

		$answer_mac = (string) $parsed['a'];
		$passed     = '' !== $choice && hash_equals( $answer_mac, self::answer_mac( $choice ) );

		if ( ! $passed ) {
			return new WP_Error(
				'sentrygate_challenge',
				__( 'Please choose the correct symbol.', 'wiedenroth-technologies-sentrygate' )
			);
		}

		return true;
	}

	/**
	 * Whether a verify() error should skip lockout accounting.
	 */
	public static function is_soft_failure( WP_Error $error ): bool {
		return in_array( $error->get_error_code(), self::SOFT_ERROR_CODES, true );
	}

	/**
	 * Delete expired used-nonce option rows (cron / Site Health helpers).
	 */
	public static function cleanup_used_nonces(): void {
		global $wpdb;

		$like = $wpdb->esc_like( self::USED_OPTION_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return;
		}

		$now = time();
		foreach ( $rows as $row ) {
			$name = isset( $row['option_name'] ) ? (string) $row['option_name'] : '';
			$exp  = isset( $row['option_value'] ) ? (int) $row['option_value'] : 0;
			if ( '' === $name || $exp >= $now ) {
				continue;
			}
			delete_option( $name );
		}
	}

	/**
	 * HTML for the symbol grid (no wrapping form).
	 *
	 * @param array<string, mixed> $data Challenge payload.
	 * @param array<string, mixed> $args {
	 *     @type string $uid            Unique prefix for element ids (forms). Empty = login ids.
	 *     @type string $refresh_class  Button class list.
	 * }
	 */
	public static function render_markup( array $data, array $args = array() ): void {
		$prompt  = isset( $data['prompt'] ) ? (string) $data['prompt'] : '';
		$choices = isset( $data['choices'] ) && is_array( $data['choices'] ) ? $data['choices'] : array();
		$catalog = self::symbols();

		$uid           = isset( $args['uid'] ) ? sanitize_html_class( (string) $args['uid'] ) : '';
		$prompt_id     = '' !== $uid ? $uid . '-prompt' : 'sentrygate-choice-prompt';
		$target_id     = '' !== $uid ? $uid . '-target' : 'sentrygate-choice-target';
		$refresh_id    = '' !== $uid ? $uid . '-refresh' : 'sentrygate-refresh';
		$refresh_class = isset( $args['refresh_class'] ) ? (string) $args['refresh_class'] : 'button sentrygate-refresh';

		echo '<fieldset class="sentrygate-choice">';
		echo '<legend class="sentrygate-choice__legend">' . esc_html__( 'Security check', 'wiedenroth-technologies-sentrygate' ) . '</legend>';
		echo '<div class="sentrygate-choice__prompt" id="' . esc_attr( $prompt_id ) . '">';
		echo '<span class="sentrygate-choice__prompt-text">' . esc_html__( 'Choose the symbol:', 'wiedenroth-technologies-sentrygate' ) . '</span>';
		echo ' <strong class="sentrygate-choice__target" id="' . esc_attr( $target_id ) . '">' . esc_html( $prompt ) . '</strong>';
		echo '</div>';

		echo '<div class="sentrygate-choice__grid" role="radiogroup" aria-labelledby="' . esc_attr( $prompt_id ) . '">';
		foreach ( $choices as $choice ) {
			$key = isset( $choice['key'] ) ? (string) $choice['key'] : '';
			$id  = isset( $choice['id'] ) ? (string) $choice['id'] : '';
			if ( ! isset( $catalog[ $key ] ) || '' === $id ) {
				continue;
			}

			$input_id = 'sentrygate-choice-' . sanitize_html_class( $id );
			$label    = $catalog[ $key ]['label'];
			$svg      = $catalog[ $key ]['svg'];

			echo '<label class="sentrygate-choice__item" for="' . esc_attr( $input_id ) . '" aria-label="' . esc_attr( $label ) . '">';
			printf(
				'<input type="radio" name="sentrygate_choice" id="%1$s" value="%2$s" required />',
				esc_attr( $input_id ),
				esc_attr( $id )
			);
			echo '<span class="sentrygate-choice__icon" aria-hidden="true">' . $svg . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- inline SVG from this class.
			echo '</label>';
		}
		echo '</div>';

		printf(
			'<button type="button" class="%1$s" id="%2$s" data-sentrygate-refresh>%3$s</button>',
			esc_attr( $refresh_class ),
			esc_attr( $refresh_id ),
			esc_html__( 'Other symbols', 'wiedenroth-technologies-sentrygate' )
		);
		echo '</fieldset>';
	}

	/**
	 * Markup as string.
	 *
	 * @param array<string, mixed> $data Challenge payload.
	 * @param array<string, mixed> $args Render args.
	 */
	public static function markup( array $data, array $args = array() ): string {
		ob_start();
		self::render_markup( $data, $args );
		return (string) ob_get_clean();
	}

	/**
	 * Symbol catalog.
	 *
	 * @return array<string, array{label: string, svg: string}>
	 */
	public static function symbols(): array {
		return array(
			'lock'   => array(
				'label' => __( 'Lock', 'wiedenroth-technologies-sentrygate' ),
				'svg'   => self::svg_lock(),
			),
			'key'    => array(
				'label' => __( 'Key', 'wiedenroth-technologies-sentrygate' ),
				'svg'   => self::svg_key(),
			),
			'mail'   => array(
				'label' => __( 'Envelope', 'wiedenroth-technologies-sentrygate' ),
				'svg'   => self::svg_mail(),
			),
			'house'  => array(
				'label' => __( 'House', 'wiedenroth-technologies-sentrygate' ),
				'svg'   => self::svg_house(),
			),
			'shield' => array(
				'label' => __( 'Shield', 'wiedenroth-technologies-sentrygate' ),
				'svg'   => self::svg_shield(),
			),
			'globe'  => array(
				'label' => __( 'Globe', 'wiedenroth-technologies-sentrygate' ),
				'svg'   => self::svg_globe(),
			),
		);
	}

	/**
	 * How many times send_nocache_headers() ran (unit tests; null = inactive).
	 *
	 * @var int|null
	 */
	public static ?int $test_nocache_calls = null;

	/**
	 * Optional test capture for nocache header lines.
	 *
	 * @var list<string>|null
	 */
	public static ?array $test_nocache_headers = null;

	/**
	 * Send cache-busting headers and define common page-cache constants.
	 */
	public static function send_nocache_headers(): void {
		if ( null !== self::$test_nocache_calls ) {
			++self::$test_nocache_calls;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}
		if ( ! defined( 'DONOTMINIFY' ) ) {
			define( 'DONOTMINIFY', true );
		}

		nocache_headers();

		$lines = array(
			'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0',
			'Pragma: no-cache',
			'X-LiteSpeed-Cache-Control: no-cache',
			'CDN-Cache-Control: no-store',
		);

		if ( null !== self::$test_nocache_headers ) {
			foreach ( $lines as $line ) {
				self::$test_nocache_headers[] = $line;
			}
			return;
		}

		if ( ! headers_sent() ) {
			foreach ( $lines as $line ) {
				header( $line );
			}
		}
	}

	/**
	 * @param array<string, mixed> $payload Payload.
	 */
	private static function seal( array $payload ): string {
		$json = wp_json_encode( $payload );
		if ( ! is_string( $json ) || '' === $json ) {
			return '';
		}

		$body = self::b64url_encode( $json );
		$sig  = hash_hmac( 'sha256', $body, self::signing_key() );

		return '1.' . $body . '.' . $sig;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function parse( string $token ): ?array {
		$parts = explode( '.', $token );
		if ( 3 !== count( $parts ) ) {
			return null;
		}

		[ $version, $body, $sig ] = $parts;
		if ( '1' !== $version || '' === $body || '' === $sig ) {
			return null;
		}

		$expected = hash_hmac( 'sha256', $body, self::signing_key() );
		if ( ! hash_equals( $expected, $sig ) ) {
			return null;
		}

		$json = self::b64url_decode( $body );
		if ( null === $json ) {
			return null;
		}

		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return null;
		}

		if ( empty( $data['n'] ) || empty( $data['a'] ) || empty( $data['exp'] ) || empty( $data['c'] ) || ! is_array( $data['c'] ) ) {
			return null;
		}

		if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $data['n'] ) ) {
			return null;
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $parsed Parsed payload.
	 * @return array{prompt: string, choices: array<int, array{key: string, id: string}>, created: int, expires_at: int, nonce: string}
	 */
	private static function to_public_data( array $parsed ): array {
		$choices = array();
		foreach ( $parsed['c'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$key = isset( $row['k'] ) ? (string) $row['k'] : '';
			$id  = isset( $row['i'] ) ? (string) $row['i'] : '';
			if ( '' === $key || '' === $id ) {
				continue;
			}
			$choices[] = array(
				'key' => $key,
				'id'  => $id,
			);
		}

		$exp = (int) $parsed['exp'];
		$iat = isset( $parsed['iat'] ) ? (int) $parsed['iat'] : max( 0, $exp - self::LIFETIME );

		return array(
			'prompt'     => isset( $parsed['p'] ) ? (string) $parsed['p'] : '',
			'choices'    => $choices,
			'created'    => $iat,
			'expires_at' => $exp,
			'nonce'      => (string) $parsed['n'],
		);
	}

	/**
	 * @param array<string, mixed> $parsed Parsed payload.
	 */
	private static function issued_at_from_payload( array $parsed ): int {
		if ( isset( $parsed['iat'] ) && (int) $parsed['iat'] > 0 ) {
			return (int) $parsed['iat'];
		}

		return max( 0, (int) $parsed['exp'] - self::LIFETIME );
	}

	private static function answer_mac( string $choice_id ): string {
		return hash_hmac( 'sha256', $choice_id, self::signing_key() );
	}

	private static function signing_key(): string {
		return wp_salt( 'auth' ) . '|sentrygate_chal_v1';
	}

	private static function used_option_name( string $nonce ): string {
		return self::USED_OPTION_PREFIX . $nonce;
	}

	/**
	 * Claim a nonce via INSERT IGNORE into the options table (autoload = no).
	 *
	 * @return bool True when this request won the insert; false if already used / lost race.
	 */
	private static function claim_nonce( string $nonce, int $exp ): bool {
		global $wpdb;

		$option = self::used_option_name( $nonce );

		// Drop expired leftovers so a recycled option_name can be claimed again.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$option
			)
		);
		if ( null !== $existing && '' !== $existing && (int) $existing < time() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $wpdb->options, array( 'option_name' => $option ), array( '%s' ) );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option, 'options' );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
				$option,
				(string) $exp,
				'no'
			)
		);

		if ( 1 === (int) $inserted && function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option, 'options' );
		}

		return 1 === (int) $inserted;
	}

	private static function expired_error(): WP_Error {
		return new WP_Error(
			'sentrygate_expired',
			__( 'The security check had expired. Please choose the symbol again.', 'wiedenroth-technologies-sentrygate' )
		);
	}

	private static function unknown_error(): WP_Error {
		return new WP_Error(
			'sentrygate_unknown',
			__( 'The security check had expired. Please choose the symbol again.', 'wiedenroth-technologies-sentrygate' )
		);
	}

	/**
	 * @param string $reason expired|unknown.
	 */
	private static function log_soft_failure( string $reason ): void {
		if ( ! class_exists( 'SentryGate_Audit_Log' ) ) {
			return;
		}

		// At most one soft-failure audit row per IP per 10 minutes.
		// Transient/counter failure must never break login verification.
		if ( ! self::should_log_soft_failure() ) {
			return;
		}

		$message = 'expired' === $reason
			? __( 'Login challenge token expired.', 'wiedenroth-technologies-sentrygate' )
			: __( 'Login challenge token unknown or invalid.', 'wiedenroth-technologies-sentrygate' );

		SentryGate_Audit_Log::log(
			'challenge_token',
			'info',
			$message,
			array(
				'reason' => $reason,
			)
		);
	}

	/**
	 * Whether soft-failure audit logging is allowed for this client (throttled).
	 */
	private static function should_log_soft_failure(): bool {
		try {
			$ip = '0.0.0.0';
			if ( class_exists( 'SentryGate_IP' ) ) {
				$ip = SentryGate_IP::get();
			} elseif ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
				$ip = sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) );
			}

			$key = 'sentrygate_chal_audit_' . md5( $ip );
			if ( false !== get_transient( $key ) ) {
				return false;
			}

			// Best-effort mark; a failed set still allows this single log line.
			set_transient( $key, '1', 10 * MINUTE_IN_SECONDS );
			return true;
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Counter must not break login.
			unset( $e );
			return true;
		}
	}

	private static function b64url_encode( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe token transport.
	}

	private static function b64url_decode( string $data ): ?string {
		$padded = strtr( $data, '-_', '+/' );
		$pad    = strlen( $padded ) % 4;
		if ( $pad > 0 ) {
			$padded .= str_repeat( '=', 4 - $pad );
		}

		$raw = base64_decode( $padded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- URL-safe token transport.
		return false === $raw ? null : $raw;
	}

	private static function svg( string $inner ): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" focusable="false">' . $inner . '</svg>';
	}

	private static function svg_lock(): string {
		return self::svg( '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>' );
	}

	private static function svg_key(): string {
		return self::svg( '<circle cx="8" cy="10" r="3.5"/><path d="M11 10h9v3M17 10v4M20 10v3"/>' );
	}

	private static function svg_mail(): string {
		return self::svg( '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>' );
	}

	private static function svg_house(): string {
		return self::svg( '<path d="M4 11 12 4l8 7"/><path d="M6 10v9h12v-9"/><path d="M10 19v-5h4v5"/>' );
	}

	private static function svg_shield(): string {
		return self::svg( '<path d="M12 3 5 6v6c0 4.5 3 7.5 7 9 4-1.5 7-4.5 7-9V6z"/>' );
	}

	private static function svg_globe(): string {
		return self::svg( '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3.5 3 14.5 0 18M12 3c-3 3.5-3 14.5 0 18"/>' );
	}
}
