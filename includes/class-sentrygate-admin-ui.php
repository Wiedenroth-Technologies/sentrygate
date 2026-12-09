<?php
/**
 * Admin-UI-Helfer des Wiedenroth Admin Kits.
 * Kopie pro Plugin. Platzhalter: __SLUG__, SentryGate, SentryGate_Admin_Ui, SentryGateAdminUi, wiedenroth-technologies-sentrygate.
 *
 * Sync leitet aus dem Plugin-Prefix ab:
 *   Prefix BlockForge → Klasse BlockForge_Admin_Ui, JS-Global BlockForgeAdminUi
 *
 * CSS-Klassen: {slug}-wt-{part}
 * Script-/Style-Handles: {slug}-wt-admin
 *
 * @package WiedenrothAdminKit
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'SentryGate_Admin_Ui', false ) ) {
	return;
}

/**
 * Class SentryGate_Admin_Ui
 */
class SentryGate_Admin_Ui {

	/**
	 * Product prefix baked in at sync time (e.g. BlockForge).
	 */
	public const PREFIX = 'SentryGate';

	/**
	 * Top-level menu position: between Comments (25) and Appearance (60).
	 */
	public const MENU_POSITION = 58;

	/**
	 * Shared admin-menu separator slug (all WT plugins reuse one slot).
	 */
	private const MENU_SEPARATOR_ID = 'separator-wiedenroth';

	/**
	 * Legacy shared separator from kit < 1.3.0.
	 */
	private const MENU_SEPARATOR_ID_LEGACY = 'separator-wt';

	/**
	 * Plugin slug used as CSS prefix.
	 *
	 * @var string
	 */
	private string $slug;

	/**
	 * Absolute path to wt-admin.css.
	 *
	 * @var string
	 */
	private string $css_path;

	/**
	 * URL to wt-admin.js (optional).
	 *
	 * @var string
	 */
	private string $js_url;

	/**
	 * Asset version.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Hook suffixes returned by add_*_page() for this plugin's screens.
	 *
	 * @var array<string, true>
	 */
	private static array $page_hooks = array();

	/**
	 * @param string $slug     Plugin-Slug, z. B. mein-plugin.
	 * @param string $css_path Absolute path to wt-admin.css.
	 * @param string $js_url   URL to wt-admin.js.
	 * @param string $version  Asset version.
	 */
	public function __construct( string $slug, string $css_path, string $js_url = '', string $version = '1.0.0' ) {
		$this->slug     = sanitize_key( $slug );
		$this->css_path = $css_path;
		$this->js_url   = $js_url;
		$this->version  = $version;
	}

	/**
	 * Remember a hook suffix from add_menu_page() / add_*_page().
	 *
	 * @param string|false $hook Hook suffix, or false when the current user cannot access the page.
	 */
	public static function register_page_hook( string|false $hook ): void {
		if ( is_string( $hook ) && '' !== $hook ) {
			self::$page_hooks[ $hook ] = true;
		}
	}

	/**
	 * Whether $hook is one of this plugin's registered admin pages.
	 *
	 * @param string $hook Hook suffix from admin_enqueue_scripts / screen id.
	 */
	public static function is_registered_page_hook( string $hook ): bool {
		return isset( self::$page_hooks[ $hook ] );
	}

	/**
	 * Plugin slug.
	 */
	public function slug(): string {
		return $this->slug;
	}

	/**
	 * Style/script handle used by enqueue(). Prefixed with the plugin slug.
	 */
	public function handle(): string {
		return $this->slug . '-wt-admin';
	}

	/**
	 * Prefixed option / transient / user-meta key for kit-related storage.
	 *
	 * @param string $suffix Short key without plugin prefix, e.g. "inbox_dismissed".
	 */
	public function storage_key( string $suffix ): string {
		$suffix = sanitize_key( $suffix );
		return $this->slug . '_wt_' . $suffix;
	}

	/**
	 * Read a kit storage value; falls back to legacy shared keys from kit < 1.3.0.
	 *
	 * @param string $suffix  Short key without plugin prefix.
	 * @param mixed  $default Default when neither new nor legacy key exists.
	 * @return mixed
	 */
	public function get_storage( string $suffix, $default = false ) {
		$key   = $this->storage_key( $suffix );
		$value = get_option( $key, null );
		if ( null !== $value ) {
			return $value;
		}

		// Legacy shared keys (kit did not persist options before 1.3.0; kept for BC).
		$legacy_keys = array(
			'wt_admin_' . sanitize_key( $suffix ),
			'wt_' . sanitize_key( $suffix ),
		);
		foreach ( $legacy_keys as $legacy ) {
			$legacy_value = get_option( $legacy, null );
			if ( null !== $legacy_value ) {
				update_option( $key, $legacy_value, false );
				delete_option( $legacy );
				return $legacy_value;
			}
		}

		return $default;
	}

	/**
	 * Persist a kit storage value under the plugin-prefixed key.
	 *
	 * @param string $suffix Short key without plugin prefix.
	 * @param mixed  $value  Value to store.
	 */
	public function update_storage( string $suffix, $value ): bool {
		return update_option( $this->storage_key( $suffix ), $value, false );
	}

	/**
	 * Separator above the WT plugin group, matching the core gap before Appearance.
	 * One shared separator for all WT plugins; recognizes the legacy id from kit < 1.3.0.
	 */
	public static function ensure_menu_separator(): void {
		global $menu;

		if ( ! is_array( $menu ) ) {
			return;
		}

		foreach ( $menu as $item ) {
			if ( ! is_array( $item ) || ! isset( $item[2] ) ) {
				continue;
			}
			if ( self::MENU_SEPARATOR_ID === $item[2] || self::MENU_SEPARATOR_ID_LEGACY === $item[2] ) {
				return;
			}
		}

		$menu[ self::MENU_POSITION - 1 ] = array( '', 'read', self::MENU_SEPARATOR_ID, '', 'wp-menu-separator' );
	}

	/**
	 * Register body class and own-screen helpers. Notice inbox is JS-only (no output buffering).
	 */
	public function register_admin_hooks(): void {
		add_action( 'admin_notices', array( $this, 'suppress_core_settings_saved_notice' ), -999 );
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
	}

	/**
	 * Drop WordPress core “Settings saved.” so only the styled wt-notice remains.
	 */
	public function suppress_core_settings_saved_notice(): void {
		if ( ! $this->is_own_screen() ) {
			return;
		}

		// Ensure the settings_errors transient is loaded into $wp_settings_errors.
		get_settings_errors();

		global $wp_settings_errors;
		if ( empty( $wp_settings_errors ) || ! is_array( $wp_settings_errors ) ) {
			return;
		}

		$wp_settings_errors = array_values(
			array_filter(
				$wp_settings_errors,
				static function ( $error ): bool {
					return ! ( is_array( $error ) && isset( $error['code'] ) && 'settings_updated' === $error['code'] );
				}
			)
		);
	}

	/**
	 * Whether the current request is this plugin's admin screen.
	 */
	public function is_own_screen(): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();
		return $screen && self::is_registered_page_hook( (string) $screen->id );
	}

	/**
	 * Add a body class so foreign notices can be hidden on our screen.
	 *
	 * @param string $classes Body classes.
	 */
	public function admin_body_class( string $classes ): string {
		if ( $this->is_own_screen() ) {
			$classes .= ' ' . $this->slug . '-wt-screen';
		}
		return $classes;
	}

	/**
	 * Inbox toggle + overlay for non-critical third-party notices on this plugin's screens.
	 *
	 * Notices are collected in JS only (no PHP output buffering). Core update nags and
	 * error notices are never moved or hidden. Markup is only output on own screens.
	 */
	public function inbox(): void {
		if ( ! $this->is_own_screen() ) {
			return;
		}

		echo '<div class="' . esc_attr( $this->cls( 'inbox' ) ) . '" data-wt-inbox>';
		echo '<div class="' . esc_attr( $this->cls( 'inbox__backdrop' ) ) . '" data-wt-inbox-backdrop hidden></div>';
		echo '<button type="button" class="' . esc_attr( $this->cls( 'inbox__toggle' ) ) . '" data-wt-inbox-toggle hidden aria-expanded="false" aria-haspopup="true">';
		echo '<span data-wt-inbox-label></span>';
		echo '</button>';
		echo '<div class="' . esc_attr( $this->cls( 'inbox__panel' ) ) . '" data-wt-inbox-panel hidden role="region" aria-label="' . esc_attr__( 'WordPress messages', 'wiedenroth-technologies-sentrygate' ) . '">';
		echo '</div></div>';
	}

	/**
	 * Build a prefixed class name.
	 *
	 * cls( 'card' )                → {slug}-wt-card
	 * cls( 'card__title' )         → {slug}-wt-card__title
	 * cls( 'btn', 'primary' )      → {slug}-wt-btn {slug}-wt-btn--primary
	 * cls( 'notice', 'warning' )   → {slug}-wt-notice {slug}-wt-notice--warning
	 *
	 * @param string $part      Block or element, without prefix.
	 * @param string $modifiers Space-separated modifiers without leading --.
	 */
	public function cls( string $part, string $modifiers = '' ): string {
		$base = $this->slug . '-wt-' . ltrim( $part, '-' );
		$out  = $base;

		if ( '' === trim( $modifiers ) ) {
			return $out;
		}

		foreach ( preg_split( '/\s+/', trim( $modifiers ) ) as $mod ) {
			if ( '' === $mod ) {
				continue;
			}
			$out .= ' ' . $base . '--' . $mod;
		}

		return $out;
	}

	/**
	 * Enqueue scoped admin CSS/JS only on this plugin's registered screens.
	 */
	public function enqueue(): void {
		if ( ! $this->is_own_screen() ) {
			return;
		}

		$handle = $this->handle();

		wp_register_style( $handle, false, array(), $this->version );
		wp_enqueue_style( $handle );

		if ( is_readable( $this->css_path ) ) {
			$css = file_get_contents( $this->css_path );
			if ( is_string( $css ) && '' !== $css ) {
				wp_add_inline_style( $handle, str_replace( '__SLUG__', $this->slug, $css ) );
			}
		}

		if ( '' !== $this->js_url ) {
			wp_enqueue_script(
				$handle,
				$this->js_url,
				array(),
				$this->version,
				true
			);

			wp_localize_script(
				$handle,
				'SentryGateAdminUi',
				array(
					'slug'   => $this->slug,
					'prefix' => self::PREFIX,
					'i18n'   => array(
						'copied'     => __( 'Class name copied.', 'wiedenroth-technologies-sentrygate' ),
						'noticeOne'  => __( '1 message', 'wiedenroth-technologies-sentrygate' ),
						/* translators: %d: number of admin notices */
						'noticeMany' => __( '%d messages', 'wiedenroth-technologies-sentrygate' ),
						'save'       => __( 'Save', 'wiedenroth-technologies-sentrygate' ),
						'saving'     => __( 'Saving…', 'wiedenroth-technologies-sentrygate' ),
						'saved'      => __( 'Saved', 'wiedenroth-technologies-sentrygate' ),
						'saveError'  => __( 'Could not save.', 'wiedenroth-technologies-sentrygate' ),
						'saveNoForm' => __( 'No form found.', 'wiedenroth-technologies-sentrygate' ),
					),
				)
			);
		}
	}

	/**
	 * Inline an extra CSS file that uses the __SLUG__ placeholder.
	 * Only runs when kit assets were enqueued on an own screen.
	 *
	 * @param string $css_path Absolute path.
	 */
	public function enqueue_extra_css( string $css_path ): void {
		if ( ! $this->is_own_screen() || ! is_readable( $css_path ) ) {
			return;
		}

		$css = file_get_contents( $css_path );
		if ( ! is_string( $css ) || '' === $css ) {
			return;
		}

		wp_add_inline_style( $this->handle(), str_replace( '__SLUG__', $this->slug, $css ) );
	}

	/**
	 * Escape and print a class attribute.
	 *
	 * @param string $part      Block or element.
	 * @param string $modifiers Modifiers.
	 */
	public function class_attr( string $part, string $modifiers = '' ): void {
		echo 'class="' . esc_attr( $this->cls( $part, $modifiers ) ) . '"';
	}

	/**
	 * Card heading – title (and optional text) inside a card.
	 *
	 * @param string $title Short title.
	 * @param string $text  Optional explanation.
	 * @param string $tip   Optional tip line.
	 */
	public function heading( string $title, string $text = '', string $tip = '' ): void {
		echo '<div class="' . esc_attr( $this->cls( 'card__head' ) ) . '">';
		echo '<h2 class="' . esc_attr( $this->cls( 'card__title' ) ) . '">' . esc_html( $title ) . '</h2>';
		if ( '' !== $text ) {
			echo '<p class="' . esc_attr( $this->cls( 'card__text' ) ) . '">' . esc_html( $text ) . '</p>';
		}
		if ( '' !== $tip ) {
			echo '<p class="' . esc_attr( $this->cls( 'card__tip' ) ) . '"><span class="' . esc_attr( $this->cls( 'card__tip-label' ) ) . '">' . esc_html__( 'Tip:', 'wiedenroth-technologies-sentrygate' ) . '</span> ' . esc_html( $tip ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * @deprecated Use heading() inside a card.
	 *
	 * @param string $title Short title.
	 * @param string $text  Explanation.
	 * @param string $tip   Optional tip line.
	 */
	public function intro( string $title, string $text, string $tip = '' ): void {
		$this->heading( $title, $text, $tip );
	}

	/**
	 * Inline-Hinweis (neutral; nur error ist dezent rötlich).
	 *
	 * Markup: notice > icon? + main (title/text) + actions?
	 * Aktionen als Buttons rechts, keine Textlinks mitten im Satz.
	 *
	 * @param string               $type    info|success|warning|error (optisch nur error hervorgehoben).
	 * @param string               $message Nachricht.
	 * @param string               $title   Optionaler Titel.
	 * @param array<int, array{label:string, href?:string, attrs?:array<string,string>, variant?:string}> $actions Optionale Aktionen rechts.
	 * @param string               $icon    Optional: info|radar|none.
	 */
	public function notice( string $type, string $message, string $title = '', array $actions = array(), string $icon = 'info' ): void {
		$allowed = array( 'info', 'success', 'warning', 'error' );
		if ( ! in_array( $type, $allowed, true ) ) {
			$type = 'info';
		}

		echo '<div class="' . esc_attr( $this->cls( 'notice', $type ) ) . '" role="status">';

		if ( 'none' !== $icon && '' !== $icon ) {
			echo '<span class="' . esc_attr( $this->cls( 'notice__icon' ) ) . '" aria-hidden="true">';
			echo $this->notice_icon_svg( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
			echo '</span>';
		}

		echo '<div class="' . esc_attr( $this->cls( 'notice__main' ) ) . '">';
		if ( '' !== $title ) {
			echo '<p class="' . esc_attr( $this->cls( 'notice__title' ) ) . '">' . esc_html( $title ) . '</p>';
		}
		echo '<p class="' . esc_attr( $this->cls( 'notice__text' ) ) . '">' . esc_html( $message ) . '</p>';
		echo '</div>';

		if ( $actions ) {
			echo '<div class="' . esc_attr( $this->cls( 'notice__actions' ) ) . '">';
			foreach ( $actions as $action ) {
				if ( ! is_array( $action ) || empty( $action['label'] ) ) {
					continue;
				}
				$label   = (string) $action['label'];
				$href    = isset( $action['href'] ) ? (string) $action['href'] : '';
				$variant = isset( $action['variant'] ) ? (string) $action['variant'] : 'secondary';
				$attrs   = isset( $action['attrs'] ) && is_array( $action['attrs'] ) ? $action['attrs'] : array();
				$this->action_control( $label, $variant, $href, $attrs );
			}
			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * Kleines Hinweis-Icon (SVG).
	 *
	 * @param string $icon info|radar.
	 */
	private function notice_icon_svg( string $icon ): string {
		if ( 'radar' === $icon ) {
			return '<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="10" cy="10" r="7.25" stroke="currentColor" stroke-width="1.5"/><circle cx="10" cy="10" r="3.25" stroke="currentColor" stroke-width="1.5"/><path d="M10 10L15.2 6.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>';
		}
		return '<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="10" cy="10" r="7.25" stroke="currentColor" stroke-width="1.5"/><path d="M10 9v5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><circle cx="10" cy="6.25" r="1" fill="currentColor"/></svg>';
	}

	/**
	 * Button oder Link für Notice-/Promo-Aktionen.
	 *
	 * @param string               $label   Beschriftung.
	 * @param string               $variant primary|secondary|ghost|danger.
	 * @param string               $href    Optional URL.
	 * @param array<string,string> $attrs   Zusätzliche Attribute.
	 */
	private function action_control( string $label, string $variant, string $href = '', array $attrs = array() ): void {
		$allowed = array( 'primary', 'secondary', 'ghost', 'danger' );
		if ( ! in_array( $variant, $allowed, true ) ) {
			$variant = 'secondary';
		}
		$class = $this->cls( 'btn', $variant );
		$extra = '';
		foreach ( $attrs as $name => $value ) {
			$extra .= ' ' . sanitize_key( (string) $name ) . '="' . esc_attr( (string) $value ) . '"';
		}
		if ( '' !== $href ) {
			printf(
				'<a class="%1$s" href="%2$s"%3$s>%4$s</a>',
				esc_attr( $class ),
				esc_url( $href ),
				$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped above.
				esc_html( $label )
			);
			return;
		}
		printf(
			'<button type="button" class="%1$s"%2$s>%3$s</button>',
			esc_attr( $class ),
			$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped above.
			esc_html( $label )
		);
	}

	/**
	 * Status pill.
	 *
	 * @param string $status ok|warn|off.
	 * @param string $label  Visible label.
	 */
	public function badge( string $status, string $label ): void {
		$allowed = array( 'ok', 'warn', 'off' );
		if ( ! in_array( $status, $allowed, true ) ) {
			$status = 'off';
		}

		printf(
			'<span class="%1$s"><span class="%2$s" aria-hidden="true"></span>%3$s</span>',
			esc_attr( $this->cls( 'badge', $status ) ),
			esc_attr( $this->cls( 'badge__dot' ) ),
			esc_html( $label )
		);
	}

	/**
	 * Button markup.
	 *
	 * @param string $label   Label.
	 * @param string $variant primary|secondary|ghost|danger.
	 * @param string $type    button|submit.
	 * @param string $href    Optional link URL.
	 */
	public function button( string $label, string $variant = 'primary', string $type = 'button', string $href = '' ): void {
		$allowed = array( 'primary', 'secondary', 'ghost', 'danger' );
		if ( ! in_array( $variant, $allowed, true ) ) {
			$variant = 'primary';
		}

		$class = $this->cls( 'btn', $variant );

		if ( '' !== $href ) {
			printf(
				'<a class="%1$s" href="%2$s">%3$s</a>',
				esc_attr( $class ),
				esc_url( $href ),
				esc_html( $label )
			);
			return;
		}

		printf(
			'<button type="%1$s" class="%2$s">%3$s</button>',
			esc_attr( $type ),
			esc_attr( $class ),
			esc_html( $label )
		);
	}

	/**
	 * Toggle (styled checkbox).
	 *
	 * @param string $name    Input name.
	 * @param bool   $checked Current value.
	 * @param string $label   Visible label.
	 * @param string $id      Optional input id.
	 */
	public function toggle( string $name, bool $checked, string $label, string $id = '' ): void {
		if ( '' === $id ) {
			$id = $this->slug . '-toggle-' . sanitize_key( $name );
		}

		echo '<label class="' . esc_attr( $this->cls( 'toggle' ) ) . '" for="' . esc_attr( $id ) . '">';
		printf(
			'<input type="checkbox" class="%1$s" name="%2$s" id="%3$s" value="1" %4$s />',
			esc_attr( $this->cls( 'toggle__input' ) ),
			esc_attr( $name ),
			esc_attr( $id ),
			checked( $checked, true, false )
		);
		echo '<span class="' . esc_attr( $this->cls( 'toggle__track' ) ) . '" aria-hidden="true"><span class="' . esc_attr( $this->cls( 'toggle__thumb' ) ) . '"></span></span>';
		echo '<span class="' . esc_attr( $this->cls( 'toggle__label' ) ) . '">' . esc_html( $label ) . '</span>';
		echo '</label>';
	}

	/**
	 * Help text under a field.
	 *
	 * @param string $text Help text.
	 */
	public function help( string $text ): void {
		echo '<p class="' . esc_attr( $this->cls( 'field__help' ) ) . '">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Suchfeld für wt-toolbar (Lupe, Placeholder, Label nur für Screenreader).
	 *
	 * @param string $name        Input name.
	 * @param string $value       Current value.
	 * @param string $placeholder Placeholder text.
	 * @param string $label       Accessible label (visually hidden).
	 * @param string $id          Optional input id.
	 */
	public function search_field( string $name, string $value = '', string $placeholder = '', string $label = '', string $id = '' ): void {
		if ( '' === $id ) {
			$id = $this->slug . '-search-' . sanitize_key( $name );
		}
		if ( '' === $label ) {
			$label = __( 'Search', 'wiedenroth-technologies-sentrygate' );
		}
		if ( '' === $placeholder ) {
			$placeholder = __( 'Search…', 'wiedenroth-technologies-sentrygate' );
		}

		echo '<div class="' . esc_attr( $this->cls( 'search' ) ) . '">';
		echo '<label class="' . esc_attr( $this->cls( 'sr-only' ) ) . '" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<span class="' . esc_attr( $this->cls( 'search__icon' ) ) . '" aria-hidden="true">';
		echo '<svg viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="7" cy="7" r="4.25" stroke="currentColor" stroke-width="1.5"/><path d="M10.5 10.5L13.5 13.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>';
		echo '</span>';
		printf(
			'<input type="search" class="%1$s" name="%2$s" id="%3$s" value="%4$s" placeholder="%5$s" />',
			esc_attr( $this->cls( 'search__input' ) ),
			esc_attr( $name ),
			esc_attr( $id ),
			esc_attr( $value ),
			esc_attr( $placeholder )
		);
		echo '</div>';
	}

	/**
	 * Table pagination bar with range summary and page controls.
	 *
	 * @param int                  $current     Current page (1-based).
	 * @param int                  $total_pages Total number of pages.
	 * @param int                  $total_items Total number of items.
	 * @param int                  $per_page    Items per page.
	 * @param array<string, mixed> $link_args   Optional args for paginate_links (base, format, add_args).
	 */
	public function pagination( int $current, int $total_pages, int $total_items, int $per_page = 20, array $link_args = array() ): void {
		if ( $total_items < 1 ) {
			return;
		}

		$per_page    = max( 1, $per_page );
		$total_pages = max( 1, $total_pages );
		$current     = max( 1, min( $current, $total_pages ) );
		$from        = ( ( $current - 1 ) * $per_page ) + 1;
		$to          = min( $total_items, $current * $per_page );

		$summary = sprintf(
			/* translators: 1: first item on page, 2: last item on page, 3: total items */
			__( '%1$s–%2$s of %3$s items', 'wiedenroth-technologies-sentrygate' ),
			number_format_i18n( $from ),
			number_format_i18n( $to ),
			number_format_i18n( $total_items )
		);

		echo '<nav class="' . esc_attr( $this->cls( 'pagination' ) ) . '" aria-label="' . esc_attr__( 'Pages', 'wiedenroth-technologies-sentrygate' ) . '">';
		echo '<p class="' . esc_attr( $this->cls( 'pagination__summary' ) ) . '">';
		echo '<span class="' . esc_attr( $this->cls( 'pagination__range' ) ) . '">' . esc_html( $summary ) . '</span>';
		echo '<span class="' . esc_attr( $this->cls( 'pagination__hint' ) ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %d: total number of pages */
				_n( '%d page', '%d pages', $total_pages, 'wiedenroth-technologies-sentrygate' ),
				$total_pages
			)
		);
		echo '</span></p>';

		if ( $total_pages > 1 ) {
			$defaults = array(
				'base'      => add_query_arg( 'paged', '%#%' ),
				'format'    => '',
				'current'   => $current,
				'total'     => $total_pages,
				'type'      => 'array',
				'prev_text' => __( 'Previous', 'wiedenroth-technologies-sentrygate' ),
				'next_text' => __( 'Next', 'wiedenroth-technologies-sentrygate' ),
				'mid_size'  => 1,
				'end_size'  => 1,
			);

			$links = paginate_links( array_merge( $defaults, $link_args ) );
			if ( is_array( $links ) && $links ) {
				echo '<div class="' . esc_attr( $this->cls( 'pagination__controls' ) ) . '">';
				foreach ( $links as $link ) {
					$link = (string) $link;
					$class = $this->cls( 'pagination__item' );
					if ( false !== strpos( $link, 'current' ) ) {
						$class .= ' ' . $this->cls( 'pagination__item', 'current' );
					} elseif ( false !== strpos( $link, 'dots' ) ) {
						$class .= ' ' . $this->cls( 'pagination__item', 'dots' );
					} elseif ( false !== strpos( $link, 'prev' ) ) {
						$class .= ' ' . $this->cls( 'pagination__item', 'prev' );
					} elseif ( false !== strpos( $link, 'next' ) ) {
						$class .= ' ' . $this->cls( 'pagination__item', 'next' );
					}
					echo '<span class="' . esc_attr( $class ) . '">' . wp_kses_post( $link ) . '</span>';
				}
				echo '</div>';
			}
		}

		echo '</nav>';
	}




	/**
	 * Leerzustand für Tabellen und Listen.
	 *
	 * @param string $title   Short title.
	 * @param string $text    Optional description.
	 * @param string $icon    Optional decorative label for the icon tile (plain text only). Empty skips the tile.
	 */
	public function empty_state( string $title, string $text = '', string $icon = '' ): void {
		echo '<div class="' . esc_attr( $this->cls( 'empty' ) ) . '">';
		if ( '' !== $icon ) {
			echo '<div class="' . esc_attr( $this->cls( 'empty__icon' ) ) . '" aria-hidden="true">' . esc_html( $icon ) . '</div>';
		}
		echo '<p class="' . esc_attr( $this->cls( 'empty__title' ) ) . '">' . esc_html( $title ) . '</p>';
		if ( '' !== $text ) {
			echo '<p class="' . esc_attr( $this->cls( 'empty__text' ) ) . '">' . esc_html( $text ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Markiert ein Einstellungsformular für die Speichern-Leiste.
	 * Mehrere Formulare pro Tab: eine Leiste speichert alle data-wt-save-Formulare nacheinander.
	 *
	 * @param string $form_id           Formular-ID (ohne #).
	 * @param bool   $reload_on_save    Nach Erfolg neu laden (z. B. Modul-Schalter).
	 */
	public function mark_save_form( string $form_id, bool $reload_on_save = false ): void {
		echo ' id="' . esc_attr( $form_id ) . '" data-wt-save="1"';
		if ( $reload_on_save ) {
			echo ' data-wt-reload-on-save="1"';
		}
	}

	/**
	 * Fixierte Speichern-Leiste (mittig unten). Nur auf Tabs mit speicherbaren Einstellungen ausgeben.
	 * Entscheidung: eine Leiste speichert alle form[data-wt-save] im App-Root nacheinander.
	 *
	 * Einbindung:
	 *   <form method="post" action="..." <?php $ui->mark_save_form( 'mein-formular' ); ?>>
	 *   <?php $ui->render_save_bar( 'mein-formular', __( 'Save', '…' ) ); ?>
	 *
	 * @param string $form_id Primäres Formular (Dokumentation / Fallback-Bezug).
	 * @param string $label   Button-Text.
	 */
	public function render_save_bar( string $form_id, string $label = '' ): void {
		if ( '' === $label ) {
			$label = __( 'Save', 'wiedenroth-technologies-sentrygate' );
		}

		echo '<div class="' . esc_attr( $this->cls( 'savebar' ) ) . '" data-wt-savebar data-wt-save-form="' . esc_attr( $form_id ) . '">';
		echo '<div class="' . esc_attr( $this->cls( 'savebar__panel' ) ) . '">';
		echo '<p class="' . esc_attr( $this->cls( 'savebar__status' ) ) . '" data-wt-savebar-status role="status" aria-live="polite"></p>';
		echo '<button type="button" class="' . esc_attr( $this->cls( 'btn', 'primary' ) . ' ' . $this->cls( 'savebar__btn' ) ) . '" data-wt-savebar-submit disabled>';
		echo '<span data-wt-savebar-label>' . esc_html( $label ) . '</span>';
		echo '<span class="' . esc_attr( $this->cls( 'savebar__spinner' ) ) . '" aria-hidden="true"></span>';
		echo '</button>';
		echo '</div></div>';
	}

	/**
	 * Tool-Promo (Scanner/externe Tools): kompakte CTA-Zeile, getrennt von Notice.
	 * Höhe ca. 56 bis 64px, Akzentfläche und Icon in Markenorange, Button rechts.
	 * Kein linker Farbbalken, kein Warngelb.
	 *
	 * @param string               $message Hinweistext (eine bis zwei Zeilen).
	 * @param string               $url     Optionaler Link als Aktion rechts.
	 * @param string               $label   Button-Beschriftung (z. B. Seite prüfen).
	 * @param array<int, array{label:string, href?:string, attrs?:array<string,string>, variant?:string}> $actions Weitere Aktionen.
	 * @param string               $title   Optionaler kurzer Titel über dem Text.
	 */
	public function promo( string $message, string $url = '', string $label = '', array $actions = array(), string $title = '' ): void {
		echo '<aside class="' . esc_attr( $this->cls( 'promo' ) ) . '">';
		echo '<span class="' . esc_attr( $this->cls( 'promo__icon' ) ) . '" aria-hidden="true">';
		echo $this->notice_icon_svg( 'radar' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
		echo '</span>';
		echo '<div class="' . esc_attr( $this->cls( 'promo__main' ) ) . '">';
		if ( '' !== $title ) {
			echo '<p class="' . esc_attr( $this->cls( 'promo__title' ) ) . '">' . esc_html( $title ) . '</p>';
		}
		echo '<p class="' . esc_attr( $this->cls( 'promo__text' ) ) . '">' . esc_html( $message ) . '</p>';
		echo '</div>';

		if ( '' !== $url ) {
			$actions[] = array(
				'label'   => '' !== $label ? $label : __( 'Review page', 'wiedenroth-technologies-sentrygate' ),
				'href'    => $url,
				'variant' => 'secondary',
				'attrs'   => array(
					'target' => '_blank',
					'rel'    => 'noopener noreferrer',
				),
			);
		}

		if ( $actions ) {
			echo '<div class="' . esc_attr( $this->cls( 'promo__actions' ) ) . '">';
			foreach ( $actions as $action ) {
				if ( ! is_array( $action ) || empty( $action['label'] ) ) {
					continue;
				}
				$action_label = (string) $action['label'];
				$href         = isset( $action['href'] ) ? (string) $action['href'] : '';
				$attrs        = isset( $action['attrs'] ) && is_array( $action['attrs'] ) ? $action['attrs'] : array();
				// Promo-Aktionen immer secondary (orange), Reihenfolge Icon → main → actions.
				$this->action_control( $action_label, 'secondary', $href, $attrs );
			}
			echo '</div>';
		}

		echo '</aside>';
	}

	/**
	 * Legal + brand footer.
	 *
	 * @param array<string, string> $links      Label => URL.
	 * @param string                $brand_url  Brand homepage.
	 * @param string                $brand_img  Optional logo URL.
	 * @param string                $brand_name Brand name fallback.
	 */
	public function footer( array $links, string $brand_url, string $brand_img = '', string $brand_name = 'Wiedenroth Technologies' ): void {
		echo '<footer class="' . esc_attr( $this->cls( 'footer' ) ) . '">';
		echo '<nav class="' . esc_attr( $this->cls( 'footer__links' ) ) . '" aria-label="' . esc_attr__( 'Legal', 'wiedenroth-technologies-sentrygate' ) . '">';

		$first = true;
		foreach ( $links as $label => $url ) {
			if ( ! $first ) {
				echo '<span class="' . esc_attr( $this->cls( 'footer__sep' ) ) . '" aria-hidden="true">·</span>';
			}
			$first = false;
			printf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
				esc_url( $url ),
				esc_html( $label )
			);
		}

		echo '</nav>';

		if ( '' !== $brand_url ) {
			echo '<div class="' . esc_attr( $this->cls( 'brand' ) ) . '">';
			echo '<p class="' . esc_attr( $this->cls( 'brand__label' ) ) . '">' . esc_html__( 'A product by', 'wiedenroth-technologies-sentrygate' ) . '</p>';
			echo '<a class="' . esc_attr( $this->cls( 'brand__link' ) ) . '" href="' . esc_url( $brand_url ) . '" target="_blank" rel="noopener noreferrer">';

			if ( '' !== $brand_img ) {
				printf(
					'<img src="%1$s" alt="%2$s" width="118" height="30" loading="lazy" decoding="async" />',
					esc_url( $brand_img ),
					esc_attr( $brand_name )
				);
			} else {
				echo '<span class="' . esc_attr( $this->cls( 'brand__text' ) ) . '">' . esc_html( $brand_name ) . '</span>';
			}

			echo '</a></div>';
		}

		echo '</footer>';
	}
}
