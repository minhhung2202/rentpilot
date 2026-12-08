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
	 * Hourly WP-Cron hook: deletes expired cart holds and releases the items of abandoned unpaid orders.
	 */
	const CLEANUP_HOOK = 'rentpilot_cleanup_holds';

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
			( new Admin\SettingsSection() )->register();
		}

		$bookings     = new Rental\BookingRepository();
		$availability = new Rental\AvailabilityService( $bookings );
		$calculator   = Rental\PriceCalculator::for_store();
		$quotes       = new Rental\QuoteService( $availability, $calculator, Rental\PeriodFactory::for_store() );
		$holds        = new Rental\HoldService( $bookings, $quotes );

		( new Rest\BookingController( $availability, $quotes ) )->register();
		( new Frontend\Assets() )->register();
		( new Frontend\BookingForm() )->register();
		( new Frontend\PriceDetails( $calculator ) )->register();
		( new Cart\CartItems( $holds, $calculator ) )->register();
		( new Cart\DepositFees( $calculator ) )->register();
		( new Cart\StoreApi( $quotes ) )->register();
		$orders = new Order\OrderBookings( $holds, $bookings, $calculator );
		$orders->register();

		$rentals = new Order\RentalActions( $bookings, new Rental\Lifecycle( $bookings, $availability ), Rental\LateFee::for_store() );
		$rentals->register();
		( new Order\RefundSync( $rentals ) )->register();
		( new Order\OrderCompletion( $bookings ) )->register();
		if ( is_admin() ) {
			( new Admin\OrderRentals( $rentals ) )->register();
			( new Admin\RentalsPage( new Admin\RentalsQuery( $bookings, new Admin\BookingRows( $availability ) ) ) )->register();
			( new Admin\DashboardWidget( $bookings ) )->register();
		}
		( new Email\Emails( $bookings ) )->register();
		( new Account\RentalsTab( $bookings ) )->register();
		$notifier = new Email\Notifier( $bookings );

		add_action(
			Order\RentalActions::OVERDUE_HOOK,
			static function () use ( $rentals, $notifier ): void {
				$now = Order\RentalActions::now();
				$rentals->check_overdue( $now );
				$rentals->check_missed_pickups( $now );
				$notifier->run( $now );
			},
			10,
			0
		);

		add_action(
			self::CLEANUP_HOOK,
			static function () use ( $holds, $orders ): void {
				$holds->delete_expired();
				$orders->release_unpaid_orders();
			},
			10,
			0
		);
		add_action( 'init', array( $this, 'schedule_cleanup' ) );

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
	 * Schedule the hourly cleanup of expired cart holds and the hourly overdue check, once.
	 */
	public function schedule_cleanup(): void {
		foreach ( array( self::CLEANUP_HOOK, Order\RentalActions::OVERDUE_HOOK ) as $hook ) {
			if ( false === wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', $hook );
			}
		}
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
