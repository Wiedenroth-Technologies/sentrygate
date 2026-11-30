<?php
/**
 * Internationalization.
 *
 * Bundled translations live in /languages. WordPress.org language packs in
 * WP_LANG_DIR take precedence; bundled files fill gaps for newer strings.
 *
 * @package SentryGate
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SentryGate_i18n
 */
class SentryGate_i18n {

	public const DOMAIN = 'wiedenroth-technologies-sentrygate';

	/**
	 * Load pack (if any) then merge bundled translations as a gap-filler.
	 *
	 * Hooked to init / change_locale so just-in-time loading is not triggered too early.
	 *
	 * @param string|null $locale Optional locale from the change_locale action.
	 */
	public function load_textdomain( $locale = null ): void {
		if ( ! is_string( $locale ) || '' === $locale ) {
			$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		}

		/*
		 * load_plugin_textdomain prefers WP_LANG_DIR/plugins/*.mo (translate.wordpress.org).
		 * When that pack exists it returns early and never loads the bundled file — so we
		 * explicitly load the bundle afterwards as a merge/gap-fill.
		 */
		load_plugin_textdomain(
			self::DOMAIN,
			false,
			dirname( SENTRYGATE_PLUGIN_BASENAME ) . '/languages'
		);

		$this->load_bundled_fallback( $locale );
	}

	/**
	 * Resolve the bundled translation file for a locale (.l10n.php preferred, then .mo).
	 *
	 * Tries the exact locale, then a language fallback (e.g. de_DE_formal → de_DE).
	 */
	public function bundled_file_for_locale( string $locale, bool $prefer_php = true ): ?string {
		foreach ( $this->locale_candidates( $locale ) as $candidate ) {
			$base = SENTRYGATE_PLUGIN_DIR . 'languages/' . self::DOMAIN . '-' . $candidate;
			if ( $prefer_php && is_readable( $base . '.l10n.php' ) ) {
				return $base . '.l10n.php';
			}
			if ( is_readable( $base . '.mo' ) ) {
				return $base . '.mo';
			}
		}

		return null;
	}

	/**
	 * Merge helper for unit tests / legacy WP: keep $primary entries, add missing from $fallback.
	 *
	 * @param array<string, string> $primary  Pack (or already loaded) strings.
	 * @param array<string, string> $fallback Bundled strings.
	 * @return array<string, string>
	 */
	public static function merge_translation_gaps( array $primary, array $fallback ): array {
		foreach ( $fallback as $key => $value ) {
			if ( ! array_key_exists( $key, $primary ) ) {
				$primary[ $key ] = $value;
			}
		}

		return $primary;
	}

	/**
	 * @param string $locale Locale.
	 */
	private function load_bundled_fallback( string $locale ): void {
		$use_controller = class_exists( '\WP_Translation_Controller', false );
		$file           = $this->bundled_file_for_locale( $locale, $use_controller );
		if ( null === $file ) {
			return;
		}

		if ( $use_controller ) {
			// WP 6.5+: multiple files per domain; earlier entries win, later fill gaps.
			load_textdomain( self::DOMAIN, $file, $locale );
			return;
		}

		$this->merge_with_legacy( $file, $locale );
	}

	/**
	 * Pre-6.5: merge bundled MO into the already-loaded domain without overriding pack strings.
	 */
	private function merge_with_legacy( string $mofile, string $locale ): void {
		if ( ! class_exists( 'MO', false ) ) {
			if ( defined( 'ABSPATH' ) && defined( 'WPINC' ) ) {
				$mo_path = ABSPATH . WPINC . '/pomo/mo.php';
				if ( is_readable( $mo_path ) ) {
					require_once $mo_path;
				}
			}
		}

		if ( ! class_exists( 'MO', false ) ) {
			load_textdomain( self::DOMAIN, $mofile, $locale );
			return;
		}

		$fallback = new MO();
		if ( ! $fallback->import_from_file( $mofile ) ) {
			return;
		}

		if ( ! function_exists( 'is_textdomain_loaded' ) || ! is_textdomain_loaded( self::DOMAIN ) ) {
			load_textdomain( self::DOMAIN, $mofile, $locale );
			return;
		}

		$current = get_translations_for_domain( self::DOMAIN );
		if ( $current instanceof Translations ) {
			// merge_with only adds entries that are missing on $current.
			$current->merge_with( $fallback );
		}
	}

	/**
	 * @return array<int, string>
	 */
	private function locale_candidates( string $locale ): array {
		$locale = str_replace( '-', '_', $locale );
		$out    = array( $locale );

		if ( str_contains( $locale, '_' ) ) {
			$parts = explode( '_', $locale );
			// de_DE_formal → de_DE, then de.
			if ( count( $parts ) >= 3 ) {
				$out[] = $parts[0] . '_' . $parts[1];
			}
			$out[] = $parts[0];
		}

		return array_values( array_unique( array_filter( $out ) ) );
	}
}
