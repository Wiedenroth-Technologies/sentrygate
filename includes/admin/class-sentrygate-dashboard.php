<?php
/**
 * Module status helpers for the SentryGate overview page.
 *
 * @package SentryGate
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SentryGate_Dashboard
 */
class SentryGate_Dashboard {

	/**
	 * Collect all module statuses.
	 *
	 * @return array<int, array{status: string, label: string, message: string}>
	 */
	public static function all_statuses(): array {
		$statuses = array(
			SentryGate_Interface_Hardening::status(),
			SentryGate_Debug_Control::status(),
			SentryGate_Login_Path::status(),
			SentryGate_Login_Challenge::status(),
			SentryGate_Two_Factor::status(),
			SentryGate_Security_Headers::status(),
			SentryGate_File_Hardening::status(),
			SentryGate_Audit_Log::status(),
		);

		$form = SentryGate_Form_Challenge::status();
		if ( null !== $form ) {
			array_splice( $statuses, 4, 0, array( $form ) );
		}

		if ( SentryGate_Options::get( 'core_check_on_dashboard', true ) ) {
			$statuses[] = SentryGate_Core_Integrity::status();
		}

		return $statuses;
	}
}
