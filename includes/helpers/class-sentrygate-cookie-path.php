<?php
/**
 * Canonical cookie path for SentryGate auth cookies.
 *
 * Avoids duplicate Set-Cookie headers (COOKIEPATH + SITECOOKIEPATH) that can
 * overflow nginx upstream response header buffers on subdirectory installs.
 *
 * @package SentryGate
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SentryGate_Cookie_Path
 */
class SentryGate_Cookie_Path {

	/**
	 * Optional test jar: when non-null, set()/expire() record instead of setcookie().
	 *
	 * @var list<array{name: string, value: string, options: array<string, mixed>}>|null
	 */
	public static ?array $test_jar = null;

	/**
	 * Set a cookie (or record into $test_jar during unit tests).
	 *
	 * @param array<string, mixed> $options setcookie options.
	 */
	public static function set( string $name, string $value, array $options ): bool {
		if ( null !== self::$test_jar ) {
			self::$test_jar[] = array(
				'name'    => $name,
				'value'   => $value,
				'options' => $options,
			);
			return true;
		}

		return setcookie( $name, $value, $options );
	}

	/**
	 * Single path for sentrygate_gate / sentrygate_trusted.
	 *
	 * Prefers SITECOOKIEPATH (wp-login.php / wp-admin under site_url). When the
	 * custom login URL module is active, the challenge is served under home_url,
	 * so COOKIEPATH is used instead.
	 */
	public static function for_auth_cookies(): string {
		$home = self::home_path();
		$site = self::site_path();

		// Default: site cookie path (subdirectory installs: e.g. /wp/).
		$path = '' !== $site ? $site : $home;

		// Hidden login slug is rewritten to home_url – cookie must be visible there.
		if ( self::custom_login_uses_home_path() ) {
			$path = $home;
		}

		/**
		 * Filter the path used for SentryGate gate and trusted-device cookies.
		 *
		 * @param string $path Cookie path.
		 */
		$filtered = apply_filters( 'sentrygate_gate_cookie_path', $path );

		if ( ! is_string( $filtered ) || '' === $filtered ) {
			return $path;
		}

		return $filtered;
	}

	/**
	 * Alternate path previously used for dual Set-Cookie (for one-time cleanup).
	 *
	 * @param string $canonical Canonical path from for_auth_cookies().
	 */
	public static function legacy_alternate_path( string $canonical ): ?string {
		$home = self::home_path();
		$site = self::site_path();

		$candidates = array_values(
			array_unique(
				array_filter(
					array( $home, $site ),
					static fn( string $p ): bool => '' !== $p && $p !== $canonical
				)
			)
		);

		return $candidates[0] ?? null;
	}

	/**
	 * COOKIEPATH (home), default '/'.
	 */
	public static function home_path(): string {
		if ( defined( 'COOKIEPATH' ) && is_string( COOKIEPATH ) && '' !== COOKIEPATH ) {
			return COOKIEPATH;
		}
		return '/';
	}

	/**
	 * SITECOOKIEPATH (site_url), or empty when unset.
	 */
	public static function site_path(): string {
		if ( defined( 'SITECOOKIEPATH' ) && is_string( SITECOOKIEPATH ) && '' !== SITECOOKIEPATH ) {
			return SITECOOKIEPATH;
		}
		return '';
	}

	/**
	 * Whether the login challenge may be rendered under home_url (custom slug).
	 */
	private static function custom_login_uses_home_path(): bool {
		return class_exists( 'SentryGate_Options', false )
			&& SentryGate_Options::module_enabled( 'login_path' );
	}
}
