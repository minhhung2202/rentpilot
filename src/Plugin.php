<?php
/**
 * Main plugin class.
 *
 * @package RentPilot
 */

namespace RentPilot;

defined( 'ABSPATH' ) || exit;

/**
 * Boots the plugin once WooCommerce is available.
 */
final class Plugin {

	/**
	 * Single instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get (and boot) the single instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function boot(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_woocommerce' ) );
			return;
		}

		Install\Installer::maybe_upgrade();

		( new Product\ProductType() )->register();

		if ( is_admin() ) {
			( new Product\Admin\ProductPanel() )->register();
		}

		$availability = new Rental\AvailabilityService( new Rental\BookingRepository() );
		$calculator   = Rental\PriceCalculator::for_store();
		$quotes       = new Rental\QuoteService( $availability, $calculator, Rental\PeriodFactory::for_store() );

		( new Rest\BookingController( $availability, $quotes ) )->register();
		( new Frontend\Assets() )->register();
		( new Frontend\BookingForm() )->register();
		( new Frontend\PriceDetails( $calculator ) )->register();

		/**
		 * Fires after RentPilot has loaded. Modules (product type, pricing, availability…) hook in here.
		 *
		 * @since 0.1.0
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'rentpilot_loaded', $this );
	}

	/**
	 * Load translations.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'rentpilot', false, dirname( plugin_basename( RENTPILOT_FILE ) ) . '/languages' );
	}

	/**
	 * Admin notice when WooCommerce is not active.
	 */
	public function notice_missing_woocommerce(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'RentPilot requires WooCommerce to be installed and active.', 'rentpilot' ) . '</p></div>';
	}
}
