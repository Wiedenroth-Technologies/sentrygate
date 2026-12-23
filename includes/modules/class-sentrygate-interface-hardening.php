<?php
/**
 * Interface hardening: XML-RPC, REST enumeration, file editor, version leak, REST whitelist.
 *
 * @package SentryGate
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SentryGate_Interface_Hardening
 */
class SentryGate_Interface_Hardening {

	/**
	 * Register hooks when module is enabled.
	 *
	 * @param SentryGate_Loader $loader Loader.
	 */
	public function register( SentryGate_Loader $loader ): void {
		if ( ! SentryGate_Options::module_enabled( 'interface_hardening' ) ) {
			return;
		}

		if ( SentryGate_Options::get( 'disable_xmlrpc' ) ) {
			$loader->add_filter( 'xmlrpc_enabled', $this, 'disable_xmlrpc' );
			$loader->add_filter( 'wp_headers', $this, 'remove_pingback_header' );
			$loader->add_action( 'init', $this, 'block_xmlrpc_direct', 0 );
			$loader->add_filter( 'xmlrpc_methods', $this, 'empty_xmlrpc_methods' );
		}

		if ( SentryGate_Options::get( 'block_user_enumeration' ) ) {
			$loader->add_filter( 'rest_authentication_errors', $this, 'block_rest_users', 20 );
			$loader->add_action( 'template_redirect', $this, 'block_author_enumeration' );
			$loader->add_filter( 'redirect_canonical', $this, 'stop_author_redirect', 10, 2 );
		}

		if ( SentryGate_Options::get( 'disallow_file_edit' ) ) {
			$loader->add_action( 'init', $this, 'disallow_file_edit', 1 );
		}

		if ( SentryGate_Options::get( 'remove_wp_version' ) ) {
			$loader->add_action( 'init', $this, 'remove_version_noise' );
			$loader->add_filter( 'style_loader_src', $this, 'strip_version_query', 9999 );
			$loader->add_filter( 'script_loader_src', $this, 'strip_version_query', 9999 );
			$loader->add_filter( 'the_generator', $this, 'empty_generator' );
		}

		if ( SentryGate_Options::get( 'restrict_rest_api' ) ) {
			$loader->add_filter( 'rest_pre_dispatch', $this, 'restrict_rest_routes', 10, 3 );
		}
	}

	/**
	 * Disable XML-RPC.
	 */
	public function disable_xmlrpc(): bool {
		return false;
	}

	/**
	 * Remove X-Pingback header.
	 *
	 * @param array<string, string> $headers Headers.
	 * @return array<string, string>
	 */
	public function remove_pingback_header( array $headers ): array {
		unset( $headers['X-Pingback'] );
		return $headers;
	}

	/**
	 * Hard-block direct xmlrpc.php access.
	 */
	public function block_xmlrpc_direct(): void {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			status_header( 403 );
			wp_die(
				esc_html__( 'XML-RPC is disabled on this site.', 'wiedenroth-technologies-sentrygate' ),
				esc_html__( 'Access denied', 'wiedenroth-technologies-sentrygate' ),
				array( 'response' => 403 )
			);
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		if ( false !== stripos( $request_uri, 'xmlrpc.php' ) ) {
			status_header( 403 );
			nocache_headers();
			exit;
		}
	}

	/**
	 * Empty XML-RPC method map.
	 *
	 * @param array<string, mixed> $methods Methods.
	 * @return array<string, mixed>
	 */
	public function empty_xmlrpc_methods( array $methods ): array {
		return array();
	}

	/**
	 * Block REST user enumeration for anonymous requests.
	 *
	 * @param mixed $result Previous result.
	 * @return mixed
	 */
	public function block_rest_users( mixed $result ): mixed {
		if ( ! empty( $result ) ) {
			return $result;
		}

		if ( is_user_logged_in() ) {
			return $result;
		}

		$rest_route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
		if ( ! is_string( $rest_route ) ) {
			$rest_route = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		if ( preg_match( '#/wp/v2/users(/|$)#', $rest_route ) || preg_match( '#/wp/v2/users(/|$)#', $request_uri ) ) {
			return new WP_Error(
				'sentrygate_rest_users_blocked',
				__( 'User enumeration via the REST API is disabled.', 'wiedenroth-technologies-sentrygate' ),
				array( 'status' => 403 )
			);
		}

		return $result;
	}

	/**
	 * Block ?author=N enumeration with 403.
	 */
	public function block_author_enumeration(): void {
		if ( is_admin() || is_user_logged_in() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$author_raw = isset( $_GET['author'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['author'] ) ) : '';
		if ( '' !== $author_raw && (string) absint( $author_raw ) === $author_raw && absint( $author_raw ) > 0 ) {
			status_header( 403 );
			nocache_headers();
			wp_die(
				esc_html__( 'User enumeration is disabled.', 'wiedenroth-technologies-sentrygate' ),
				esc_html__( 'Access denied', 'wiedenroth-technologies-sentrygate' ),
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Prevent canonical redirects that leak usernames via author archives.
	 *
	 * @param string|false $redirect Redirect URL.
	 * @param string       $requested Requested URL.
	 * @return string|false
	 */
	public function stop_author_redirect( $redirect, string $requested ) {
		unset( $requested );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public author-enumeration probe; presence only.
		$author = isset( $_GET['author'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['author'] ) ) : '';
		if ( '' !== $author ) {
			return false;
		}
		return $redirect;
	}

	/**
	 * Define DISALLOW_FILE_EDIT if not already set.
	 */
	public function disallow_file_edit(): void {
		if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) {
			define( 'DISALLOW_FILE_EDIT', true );
		}
	}

	/**
	 * Remove version meta and generator.
	 */
	public function remove_version_noise(): void {
		remove_action( 'wp_head', 'wp_generator' );
		add_filter( 'the_generator', '__return_empty_string' );
	}

	/**
	 * Replace ?ver= on asset URLs with a short neutral cache-buster (?v=<8-hex>).
	 *
	 * Removes WordPress / theme / plugin version leakage while still busting
	 * browser caches after updates. Other query args and URL fragments are kept.
	 *
	 * @param string $src Source URL.
	 */
	public function strip_version_query( string $src ): string {
		// Im Editor muss ?ver= bleiben, sonst hält der Browser alte Block-Skripte fest.
		if ( is_admin() ) {
			return $src;
		}

		$parts = $this->split_asset_url( $src );
		if ( null === $parts ) {
			return $src;
		}

		$ver = $this->find_query_param_value( $parts['query'], 'ver' );
		if ( null === $ver ) {
			return $src;
		}

		$mtime = $this->local_asset_mtime( $parts['base'] );
		$hash  = $this->cache_buster_hash( $ver, $mtime );

		$new_query = $this->replace_ver_query_param( $parts['query'], $hash );
		return $parts['base'] . ( '' !== $new_query ? '?' . $new_query : '' ) . $parts['fragment'];
	}

	/**
	 * Split an asset URL into base, query string, and fragment without re-encoding.
	 *
	 * @return array{base: string, query: string, fragment: string}|null
	 */
	private function split_asset_url( string $src ): ?array {
		if ( '' === $src ) {
			return null;
		}

		$fragment = '';
		$hash_pos = strpos( $src, '#' );
		if ( false !== $hash_pos ) {
			$fragment = substr( $src, $hash_pos );
			$src      = substr( $src, 0, $hash_pos );
		}

		$query = '';
		$q_pos = strpos( $src, '?' );
		if ( false !== $q_pos ) {
			$query = substr( $src, $q_pos + 1 );
			$src   = substr( $src, 0, $q_pos );
		}

		return array(
			'base'     => $src,
			'query'    => $query,
			'fragment' => $fragment,
		);
	}

	/**
	 * Read a query parameter value without altering other pairs.
	 */
	private function find_query_param_value( string $query, string $name ): ?string {
		if ( '' === $query ) {
			return null;
		}

		foreach ( explode( '&', str_replace( '&amp;', '&', $query ) ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$bits = explode( '=', $pair, 2 );
			$key  = rawurldecode( str_replace( '+', ' ', $bits[0] ) );
			if ( $key !== $name ) {
				continue;
			}
			return isset( $bits[1] ) ? rawurldecode( str_replace( '+', ' ', $bits[1] ) ) : '';
		}

		return null;
	}

	/**
	 * Drop every ver= pair and append a neutral v=<hash>, preserving other pairs as-is.
	 */
	private function replace_ver_query_param( string $query, string $hash ): string {
		$kept = array();

		foreach ( explode( '&', str_replace( '&amp;', '&', $query ) ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$bits = explode( '=', $pair, 2 );
			$key  = rawurldecode( str_replace( '+', ' ', $bits[0] ) );
			if ( 'ver' === $key ) {
				continue;
			}
			$kept[] = $pair;
		}

		$kept[] = 'v=' . $hash;
		return implode( '&', $kept );
	}

	/**
	 * Resolve a local filesystem mtime for same-origin assets under ABSPATH / WP_CONTENT_DIR.
	 */
	private function local_asset_mtime( string $asset_base_url ): ?int {
		$path = wp_parse_url( $asset_base_url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return null;
		}

		$candidates = array();

		if ( defined( 'WP_CONTENT_DIR' ) && function_exists( 'content_url' ) ) {
			$content_path = wp_parse_url( content_url(), PHP_URL_PATH );
			if ( is_string( $content_path ) && '' !== $content_path ) {
				$content_prefix = untrailingslashit( $content_path );
				if ( $path === $content_prefix || str_starts_with( $path, $content_prefix . '/' ) ) {
					$rel          = substr( $path, strlen( $content_prefix ) );
					$candidates[] = WP_CONTENT_DIR . $rel;
				}
			}
		}

		if ( defined( 'ABSPATH' ) && function_exists( 'site_url' ) ) {
			$site_path = wp_parse_url( site_url(), PHP_URL_PATH );
			$site_prefix = is_string( $site_path ) ? untrailingslashit( $site_path ) : '';
			if ( '' === $site_prefix ) {
				$candidates[] = ABSPATH . ltrim( $path, '/' );
			} elseif ( $path === $site_prefix || str_starts_with( $path, $site_prefix . '/' ) ) {
				$rel          = substr( $path, strlen( $site_prefix ) );
				$candidates[] = ABSPATH . ltrim( $rel, '/' );
			}
		}

		foreach ( $candidates as $candidate ) {
			$mtime = $this->safe_filemtime( $candidate );
			if ( null !== $mtime ) {
				return $mtime;
			}
		}

		return null;
	}

	/**
	 * filemtime only when the path resolves inside ABSPATH or WP_CONTENT_DIR.
	 */
	private function safe_filemtime( string $candidate ): ?int {
		if ( ! is_file( $candidate ) || ! is_readable( $candidate ) ) {
			return null;
		}

		$real = realpath( $candidate );
		if ( false === $real ) {
			return null;
		}

		$roots = array();
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( defined( 'ABSPATH' ) ) {
			$roots[] = ABSPATH;
		}

		$allowed = false;
		foreach ( $roots as $root ) {
			$root_real = realpath( $root );
			if ( false === $root_real ) {
				continue;
			}
			if ( $real === $root_real || str_starts_with( $real, $root_real . DIRECTORY_SEPARATOR ) ) {
				$allowed = true;
				break;
			}
		}

		if ( ! $allowed ) {
			return null;
		}

		$mtime = filemtime( $real );
		return false === $mtime ? null : $mtime;
	}

	/**
	 * Build an opaque 8-hex cache buster from ver (+ optional mtime) and a site salt.
	 */
	private function cache_buster_hash( string $ver, ?int $mtime ): string {
		$material = null !== $mtime ? $mtime . '|' . $ver : $ver;
		return substr( hash_hmac( 'sha256', $material, $this->cache_buster_salt() ), 0, 8 );
	}

	/**
	 * Site-specific salt so raw version numbers are not recoverable from ?v=.
	 */
	private function cache_buster_salt(): string {
		if ( function_exists( 'wp_salt' ) ) {
			return (string) wp_salt( 'nonce' );
		}
		if ( defined( 'AUTH_SALT' ) && is_string( AUTH_SALT ) && '' !== AUTH_SALT ) {
			return AUTH_SALT;
		}
		return 'sentrygate-cache-buster-fallback';
	}

	/**
	 * Empty generator string.
	 */
	public function empty_generator(): string {
		return '';
	}

	/**
	 * Restrict anonymous REST routes to whitelist.
	 *
	 * @param mixed            $result  Response.
	 * @param WP_REST_Server   $server  Server.
	 * @param WP_REST_Request  $request Request.
	 * @return mixed
	 */
	public function restrict_rest_routes( mixed $result, $server, $request ): mixed {
		unset( $server );

		if ( is_user_logged_in() || current_user_can( 'edit_posts' ) ) {
			return $result;
		}

		$route = $request->get_route();
		if ( str_starts_with( (string) $route, '/wt-blockforge/' ) ) {
			return $result;
		}

		$whitelist = (array) SentryGate_Options::get( 'rest_api_whitelist', array() );

		foreach ( $whitelist as $allowed ) {
			$allowed = (string) $allowed;
			if ( '' === $allowed ) {
				continue;
			}
			// Prefix match only – avoid overly broad substring matches.
			if ( str_starts_with( $route, $allowed ) ) {
				return $result;
			}
		}

		// Always allow namespace index lightly for discovery of allowed routes? Prefer deny.
		return new WP_Error(
			'sentrygate_rest_restricted',
			__( 'This REST route is blocked for anonymous users.', 'wiedenroth-technologies-sentrygate' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * Module status for dashboard.
	 *
	 * @return array{status: string, label: string, message: string}
	 */
	public static function status(): array {
		if ( ! SentryGate_Options::module_enabled( 'interface_hardening' ) ) {
			return array(
				'status'  => 'inactive',
				'label'   => __( 'Basic protection', 'wiedenroth-technologies-sentrygate' ),
				'message' => __( 'Disabled – known attack paths are not blocked.', 'wiedenroth-technologies-sentrygate' ),
			);
		}

		$warnings = array();
		if ( ! SentryGate_Options::get( 'disable_xmlrpc' ) ) {
			$warnings[] = __( 'XML-RPC is not disabled.', 'wiedenroth-technologies-sentrygate' );
		}
		if ( ! SentryGate_Options::get( 'block_user_enumeration' ) ) {
			$warnings[] = __( 'User enumeration is not blocked.', 'wiedenroth-technologies-sentrygate' );
		}

		if ( $warnings ) {
			return array(
				'status'  => 'warning',
				'label'   => __( 'Basic protection', 'wiedenroth-technologies-sentrygate' ),
				'message' => implode( ' ', $warnings ),
			);
		}

		return array(
			'status'  => 'active',
			'label'   => __( 'Basic protection', 'wiedenroth-technologies-sentrygate' ),
			'message' => __( 'XML-RPC, enumeration, and version leaks are hardened.', 'wiedenroth-technologies-sentrygate' ),
		);
	}
}
