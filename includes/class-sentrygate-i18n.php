<?php
/**
 * Internationalization.
 *
 * Bundled translations live in /languages. WordPress.org language packs in
 * WP_LANG_DIR take precedence when present.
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

	/**
	 * Load the plugin text domain from Domain Path /languages.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'wiedenroth-technologies-sentrygate',
			false,
			dirname( SENTRYGATE_PLUGIN_BASENAME ) . '/languages'
		);
	}
}
