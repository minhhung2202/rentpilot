<?php
/**
 * Activation, deactivation and upgrades.
 *
 * @package RentPilot
 */

namespace RentPilot\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Handles install state and database migrations.
 */
final class Installer {

	const VERSION_OPTION = 'rentpilot_version';

	/**
	 * Option used as a mutex so concurrent requests do not run the installer twice.
	 */
	const LOCK_OPTION = 'rentpilot_install_lock';

	/**
	 * Seconds after which a lock left by a crashed request is ignored.
	 */
	const LOCK_TIMEOUT = 600;

	/**
	 * Activation callback.
	 */
	public static function activate(): void {
		self::run_locked();
	}

	/**
	 * Deactivation callback: clear scheduled events and queue a rewrite flush.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'rentpilot_check_overdue' );
		wp_clear_scheduled_hook( 'rentpilot_cleanup_holds' );
		// Drop the My Account rentals rewrite rule on the next request.
		update_option( 'woocommerce_queue_flush_rewrite_rules', 'yes' );
	}

	/**
	 * Run install when the stored version is older than the code.
	 */
	public static function maybe_upgrade(): void {
		if ( Schema::needs_update() || version_compare( (string) get_option( self::VERSION_OPTION, '0' ), RENTPILOT_VERSION, '<' ) ) {
			self::run_locked();
		}
	}

	/**
	 * Run the install routine unless another request is already running it.
	 */
	private static function run_locked(): void {
		// add_option() fails when the row exists, so only one request gets the lock.
		if ( ! add_option( self::LOCK_OPTION, time(), '', false ) ) {
			if ( (int) get_option( self::LOCK_OPTION ) > time() - self::LOCK_TIMEOUT ) {
				return;
			}
			update_option( self::LOCK_OPTION, time(), false );
		}

		try {
			self::install();
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Install / upgrade routine.
	 */
	private static function install(): void {
		Schema::update();
		update_option( self::VERSION_OPTION, RENTPILOT_VERSION, true );

		// WooCommerce flushes the rewrite rules on the next `init`, so the My Account rentals
		// endpoint works.
		update_option( 'woocommerce_queue_flush_rewrite_rules', 'yes' );
	}
}
