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

	public const PROBE_TRANSIENT = 'sentrygate_health_probe';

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
			'test'  => array( $this, 'test_transient_persistence' ),
		);

		return $tests;
	}

	/**
	 * Cross-request transient probe + object-cache drop-in report.
	 *
	 * Fresh installs (no prior probe) do not fail: a probe is planted for the next run.
	 *
	 * @return array<string, mixed>
	 */
	public function test_transient_persistence(): array {
		$has_dropin = defined( 'WP_CONTENT_DIR' ) && is_readable( WP_CONTENT_DIR . '/object-cache.php' );

		$previous = get_transient( self::PROBE_TRANSIENT );
		$now      = time();

		// Plant / refresh probe for the next Site Health visit (best-effort).
		$planted = set_transient( self::PROBE_TRANSIENT, (string) $now, HOUR_IN_SECONDS );

		$result = array(
			'label'       => __( 'SentryGate can store short-lived data', 'wiedenroth-technologies-sentrygate' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'wiedenroth-technologies-sentrygate' ),
				'color' => 'blue',
			),
			'description' => '',
			'actions'     => '',
			'test'        => 'sentrygate_transients',
		);

		$notes = array();
		if ( $has_dropin ) {
			$notes[] = __( 'An object-cache.php drop-in is present.', 'wiedenroth-technologies-sentrygate' );
		}

		if ( false === $previous ) {
			// First run or probe never survived: do not fail fresh installs.
			$notes[] = $planted
				? __( 'Initial transient probe stored. Re-run Site Health to confirm it persists across requests.', 'wiedenroth-technologies-sentrygate' )
				: __( 'Could not store a transient probe. Login challenges use signed tokens and do not rely on this.', 'wiedenroth-technologies-sentrygate' );

			if ( ! $planted && $has_dropin ) {
				$result['status']         = 'recommended';
				$result['badge']['color'] = 'orange';
				$result['label']          = __( 'WordPress transients may not be persisting', 'wiedenroth-technologies-sentrygate' );
			}

			$result['description'] = '<p>' . esc_html( implode( ' ', $notes ) ) . '</p>';
			return $result;
		}

		$prev_ts = is_numeric( $previous ) ? (int) $previous : 0;
		if ( $prev_ts > 0 && $prev_ts <= $now && ( $now - $prev_ts ) <= HOUR_IN_SECONDS ) {
			$notes[]               = __( 'A previous transient probe was still present — short-lived storage persists across requests.', 'wiedenroth-technologies-sentrygate' );
			$result['description'] = '<p>' . esc_html( implode( ' ', $notes ) ) . '</p>';
			return $result;
		}

		$result['status']         = 'recommended';
		$result['badge']['color'] = 'orange';
		$result['label']          = __( 'WordPress transients are not persisting', 'wiedenroth-technologies-sentrygate' );
		$notes[]                  = __( 'A previously stored Site Health probe was missing or invalid. An object-cache drop-in or aggressive cache plugin may be dropping short-lived values. SentryGate login challenges no longer depend on transients.', 'wiedenroth-technologies-sentrygate' );
		$result['description']    = '<p>' . esc_html( implode( ' ', $notes ) ) . '</p>';

		return $result;
	}
}
