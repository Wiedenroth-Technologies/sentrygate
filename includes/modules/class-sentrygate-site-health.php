<?php
/**
 * WordPress Site Health diagnostics for SentryGate.
 *
 * @package SentryGate
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SentryGate_Site_Health
 */
class SentryGate_Site_Health {

	/**
	 * Register hooks.
	 *
	 * @param SentryGate_Loader $loader Loader.
	 */
	public function register( SentryGate_Loader $loader ): void {
		$loader->add_filter( 'site_status_tests', $this, 'register_tests' );
	}

	/**
	 * Add SentryGate tests to Site Health.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public function register_tests( array $tests ): array {
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}

		$tests['direct']['sentrygate_transients'] = array(
			'label' => __( 'SentryGate object cache / transients', 'wiedenroth-technologies-sentrygate' ),
			'test'  => array( $this, 'test_transient_roundtrip' ),
		);

		return $tests;
	}

	/**
	 * Verify set_transient / get_transient round-trips (detects broken object-cache drop-ins).
	 *
	 * @return array<string, mixed>
	 */
	public function test_transient_roundtrip(): array {
		$key   = 'sentrygate_site_health_' . wp_generate_password( 12, false, false );
		$value = 'ok_' . (string) time();

		$stored = set_transient( $key, $value, 5 * MINUTE_IN_SECONDS );
		$got    = get_transient( $key );
		delete_transient( $key );

		$result = array(
			'label'       => __( 'SentryGate can store short-lived data', 'wiedenroth-technologies-sentrygate' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'wiedenroth-technologies-sentrygate' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Transients round-trip successfully. Login challenges use signed tokens and do not rely on this, but other features may.', 'wiedenroth-technologies-sentrygate' ) . '</p>',
			'actions'     => '',
			'test'        => 'sentrygate_transients',
		);

		if ( true !== $stored || $got !== $value ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'WordPress transients are not persisting', 'wiedenroth-technologies-sentrygate' );
			$result['badge']['color'] = 'orange';
			$result['description'] = '<p>' . esc_html__( 'A set_transient / get_transient round-trip failed. An object-cache drop-in or aggressive cache plugin may be dropping short-lived values. SentryGate login challenges no longer depend on transients, but rate-limit helpers and other plugins might still be affected.', 'wiedenroth-technologies-sentrygate' ) . '</p>';
		}

		return $result;
	}
}
