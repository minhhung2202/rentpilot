<?php
/**
 * Activation, deactivation and upgrades.
 *
 * @package RentPilot
 */

namespace RentPilot\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Handles install state. Database tables are added here in P1.
 */
final class Installer {

	const VERSION_OPTION = 'rentpilot_version';

	/**
	 * Activation callback.
	 */
	public static function activate() {
		self::install();
	}

	/**
	 * Deactivation callback: clear scheduled events.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'rentpilot_check_overdue' );
	}

	/**
	 * Run install when the stored version is older than the code.
	 */
	public static function maybe_upgrade() {
		if ( version_compare( (string) get_option( self::VERSION_OPTION, '0' ), RENTPILOT_VERSION, '<' ) ) {
			self::install();
		}
	}

	/**
	 * Install / upgrade routine.
	 */
	private static function install() {
		update_option( self::VERSION_OPTION, RENTPILOT_VERSION, false );
	}
}
