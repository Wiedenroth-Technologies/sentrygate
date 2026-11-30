<?php
/**
 * Minimal WordPress stubs for SentryGate unit tests (no full WP install required).
 *
 * @package SentryGate
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/../../' );
define( 'WPINC', 'wp-includes' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'YEAR_IN_SECONDS', 31536000 );
define( 'SENTRYGATE_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'SENTRYGATE_PLUGIN_BASENAME', 'wiedenroth-technologies-sentrygate/sentrygate.php' );
define( 'SENTRYGATE_OPTION_KEY', 'sentrygate_settings' );
define( 'SENTRYGATE_VERSION', '1.1.2' );

// Subdirectory install defaults (WP_HOME=/ WP_SITEURL=/wp).
if ( ! defined( 'COOKIEPATH' ) ) {
	define( 'COOKIEPATH', '/' );
}
if ( ! defined( 'SITECOOKIEPATH' ) ) {
	define( 'SITECOOKIEPATH', '/wp/' );
}
if ( ! defined( 'COOKIE_DOMAIN' ) ) {
	define( 'COOKIE_DOMAIN', '' );
}

$GLOBALS['sentrygate_test_options']   = array();
$GLOBALS['sentrygate_test_transients'] = array();
$GLOBALS['sentrygate_test_transient_fail'] = false;
$GLOBALS['sentrygate_test_audit_log'] = array();
$GLOBALS['sentrygate_test_siteurl'] = 'https://example.com/wp';
$GLOBALS['sentrygate_test_home']    = 'https://example.com';

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Minimal WP_Error stub.
	 */
	class WP_Error {
		/** @var string */
		private string $code;
		/** @var string */
		private string $message;
		/** @var mixed */
		private mixed $data;

		public function __construct( string $code = '', string $message = '', mixed $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.domainFound
		unset( $domain );
		return $text;
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( string $text, string $domain = 'default' ): string {
		return htmlspecialchars( __( $text, $domain ), ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'sanitize_html_class' ) ) {
	function sanitize_html_class( string $class ): string {
		return preg_replace( '/[^A-Za-z0-9_-]/', '', $class ) ?? '';
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( string $scheme = 'auth' ): string {
		return 'test-salt-' . $scheme . '-sentrygate-unit';
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $data, int $options = 0, int $depth = 512 ): string|false {
		return json_encode( $data, $options, $depth ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $option, mixed $default_value = false ): mixed {
		return $GLOBALS['sentrygate_test_options'][ $option ] ?? $default_value;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( string $option, mixed $value = '', string $deprecated = '', bool|string $autoload = 'yes' ): bool {
		unset( $deprecated, $autoload );
		if ( array_key_exists( $option, $GLOBALS['sentrygate_test_options'] ) ) {
			return false;
		}
		$GLOBALS['sentrygate_test_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $option, mixed $value, bool|string|null $autoload = null ): bool {
		unset( $autoload );
		$GLOBALS['sentrygate_test_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $option ): bool {
		unset( $GLOBALS['sentrygate_test_options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
		unset( $expiration );
		if ( ! empty( $GLOBALS['sentrygate_test_transient_fail'] ) ) {
			return false;
		}
		$GLOBALS['sentrygate_test_transients'][ $transient ] = $value;
		return true;
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( string $transient ): mixed {
		if ( ! empty( $GLOBALS['sentrygate_test_transient_fail'] ) ) {
			return false;
		}
		return $GLOBALS['sentrygate_test_transients'][ $transient ] ?? false;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( string $transient ): bool {
		unset( $GLOBALS['sentrygate_test_transients'][ $transient ] );
		return true;
	}
}

if ( ! function_exists( 'site_url' ) ) {
	function site_url( string $path = '', ?string $scheme = null ): string {
		unset( $scheme );
		$base = rtrim( (string) $GLOBALS['sentrygate_test_siteurl'], '/' );
		$path = ltrim( $path, '/' );
		return '' === $path ? $base : $base . '/' . $path;
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( string $path = '', ?string $scheme = null ): string {
		unset( $scheme );
		$base = rtrim( (string) $GLOBALS['sentrygate_test_home'], '/' );
		$path = '/' . ltrim( $path, '/' );
		if ( '/' === $path ) {
			return $base . '/';
		}
		return $base . $path;
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( string $path = '', ?string $scheme = null ): string {
		unset( $scheme );
		return site_url( 'wp-admin/' . ltrim( $path, '/' ) );
	}
}

if ( ! function_exists( 'nocache_headers' ) ) {
	function nocache_headers(): void {}
}

if ( ! function_exists( 'headers_sent' ) ) {
	function headers_sent(): bool {
		return ! empty( $GLOBALS['sentrygate_headers_sent'] );
	}
}

if ( ! function_exists( 'header' ) ) {
	function header( string $header, bool $replace = true, int $response_code = 0 ): void {
		unset( $replace, $response_code );
		$GLOBALS['sentrygate_test_headers'][] = $header;
	}
}

if ( ! function_exists( 'is_ssl' ) ) {
	function is_ssl(): bool {
		return ! empty( $GLOBALS['sentrygate_test_is_ssl'] );
	}
}

if ( ! function_exists( 'did_action' ) ) {
	function did_action( string $hook_name ): int {
		return (int) ( $GLOBALS['sentrygate_test_did_action'][ $hook_name ] ?? 0 );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
		unset( $args );
		if ( empty( $GLOBALS['sentrygate_test_filters'][ $hook_name ] ) ) {
			return $value;
		}
		foreach ( $GLOBALS['sentrygate_test_filters'][ $hook_name ] as $cb ) {
			$value = $cb( $value );
		}
		return $value;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		unset( $priority, $accepted_args );
		$GLOBALS['sentrygate_test_filters'][ $hook_name ][] = $callback;
		return true;
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
		unset( $priority );
		if ( empty( $GLOBALS['sentrygate_test_filters'][ $hook_name ] ) ) {
			return false;
		}
		$GLOBALS['sentrygate_test_filters'][ $hook_name ] = array_values(
			array_filter(
				$GLOBALS['sentrygate_test_filters'][ $hook_name ],
				static fn( $cb ): bool => $cb !== $callback
			)
		);
		return true;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( string $str ): string {
		return trim( strip_tags( $str ) );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( string|array $value ): string|array {
		return $value;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( mixed $key, string $group = '' ): bool {
		unset( $key, $group );
		return true;
	}
}

/**
 * Minimal $wpdb stub with INSERT IGNORE semantics for options.
 */
class wpdb {
	/** @var string */
	public string $options = 'wp_options';

	/**
	 * @param mixed ...$args Args.
	 */
	public function prepare( string $query, mixed ...$args ): string {
		foreach ( $args as $arg ) {
			$pos = strpos( $query, '%s' );
			if ( false === $pos ) {
				$pos = strpos( $query, '%d' );
			}
			if ( false === $pos ) {
				break;
			}
			$placeholder = substr( $query, $pos, 2 );
			$repl        = '%d' === $placeholder ? (string) (int) $arg : "'" . addslashes( (string) $arg ) . "'";
			$query       = substr_replace( $query, $repl, $pos, 2 );
		}
		return $query;
	}

	public function get_var( string $query ): mixed {
		if ( preg_match( "/option_name = '([^']+)'/", $query, $m ) ) {
			$name = stripslashes( $m[1] );
			return array_key_exists( $name, $GLOBALS['sentrygate_test_options'] )
				? (string) $GLOBALS['sentrygate_test_options'][ $name ]
				: null;
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $where Where.
	 * @param array<int, string>|null $where_format Format.
	 */
	public function delete( string $table, array $where, ?array $where_format = null ): int {
		unset( $table, $where_format );
		if ( isset( $where['option_name'] ) ) {
			$name = (string) $where['option_name'];
			if ( array_key_exists( $name, $GLOBALS['sentrygate_test_options'] ) ) {
				unset( $GLOBALS['sentrygate_test_options'][ $name ] );
				return 1;
			}
		}
		return 0;
	}

	public function query( string $query ): int|false {
		if ( preg_match(
			"/INSERT IGNORE INTO .*? \(option_name, option_value, autoload\) VALUES \('([^']+)', '([^']*)', '([^']*)'\)/s",
			$query,
			$m
		) ) {
			$name  = stripslashes( $m[1] );
			$value = stripslashes( $m[2] );
			if ( array_key_exists( $name, $GLOBALS['sentrygate_test_options'] ) ) {
				return 0;
			}
			$GLOBALS['sentrygate_test_options'][ $name ] = $value;
			return 1;
		}
		return false;
	}
}

$GLOBALS['wpdb'] = new wpdb();

/**
 * IP stub for audit throttle tests.
 */
class SentryGate_IP {
	public static function get(): string {
		return isset( $GLOBALS['sentrygate_test_ip'] ) ? (string) $GLOBALS['sentrygate_test_ip'] : '203.0.113.10';
	}
}

/**
 * Rate limit stub for gate_login tests.
 */
class SentryGate_Rate_Limit {
	public static function is_locked( string $ip ): bool {
		unset( $ip );
		return ! empty( $GLOBALS['sentrygate_test_locked'] );
	}

	public static function remaining_seconds( string $ip ): int {
		unset( $ip );
		return 60;
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in(): bool {
		return ! empty( $GLOBALS['sentrygate_test_logged_in'] );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) ?? '' );
	}
}

/**
 * Audit log stub used by soft-failure logging.
 */
class SentryGate_Audit_Log {
	/**
	 * @param array<string, mixed> $meta Meta.
	 */
	public static function log( string $event_type, string $severity, string $message, array $meta = array(), int $user_id = 0, string $username = '' ): void {
		$GLOBALS['sentrygate_test_audit_log'][] = array(
			'event_type' => $event_type,
			'severity'   => $severity,
			'message'    => $message,
			'meta'       => $meta,
			'user_id'    => $user_id,
			'username'   => $username,
		);
	}
}

if ( ! function_exists( 'load_plugin_textdomain' ) ) {
	function load_plugin_textdomain( string $domain, bool|string $deprecated = false, string|false $plugin_rel_path = false ): bool {
		unset( $domain, $deprecated, $plugin_rel_path );
		return true;
	}
}

if ( ! function_exists( 'load_textdomain' ) ) {
	function load_textdomain( string $domain, string $mofile, ?string $locale = null ): bool {
		$GLOBALS['sentrygate_test_loaded_textdomains'][] = array(
			'domain' => $domain,
			'mofile' => $mofile,
			'locale' => $locale,
		);
		return is_readable( $mofile );
	}
}

if ( ! function_exists( 'determine_locale' ) ) {
	function determine_locale(): string {
		return isset( $GLOBALS['sentrygate_test_locale'] ) ? (string) $GLOBALS['sentrygate_test_locale'] : 'de_DE';
	}
}

if ( ! function_exists( 'get_locale' ) ) {
	function get_locale(): string {
		return determine_locale();
	}
}

$GLOBALS['sentrygate_test_loaded_textdomains'] = array();
$GLOBALS['sentrygate_test_locale']             = 'de_DE';
$GLOBALS['sentrygate_test_headers']            = array();
$GLOBALS['sentrygate_test_filters']            = array();
$GLOBALS['sentrygate_test_did_action']         = array();
$GLOBALS['sentrygate_headers_sent']            = true; // Default: SymbolChallengeTest expects silent headers.
$GLOBALS['sentrygate_test_is_ssl']             = false;

/**
 * Minimal Options stub for module / header settings.
 */
class SentryGate_Options {
	public static function get( string $key, mixed $default_value = null ): mixed {
		$all = $GLOBALS['sentrygate_test_options'] ?? array();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default_value;
	}

	public static function module_enabled( string $module ): bool {
		return (bool) self::get( 'module_' . $module, false );
	}
}

require_once dirname( __DIR__, 2 ) . '/includes/helpers/class-sentrygate-symbol-challenge.php';
require_once dirname( __DIR__, 2 ) . '/includes/helpers/class-sentrygate-cookie-path.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-sentrygate-i18n.php';
require_once dirname( __DIR__, 2 ) . '/includes/modules/class-sentrygate-login-challenge.php';
require_once dirname( __DIR__, 2 ) . '/includes/modules/class-sentrygate-security-headers.php';
