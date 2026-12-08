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
	 * Shared services, for add-ons that hook in on `rentpilot_loaded`. Set in boot().
	 *
	 * @var array{bookings: Rental\BookingRepository, availability: Rental\AvailabilityService, calculator: Rental\PriceCalculator, quotes: Rental\QuoteService, rentals: Order\RentalActions}|null
	 */
	private $services = null;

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
		( new Cart\StoreApi( $quotes ) )->register();
		$orders = new Order\OrderBookings( $holds, $bookings );
		$orders->register();

		$rentals = new Order\RentalActions( $bookings, new Rental\Lifecycle( $bookings, $availability ) );
		$rentals->register();

		$this->services = array(
			'bookings'     => $bookings,
			'availability' => $availability,
			'calculator'   => $calculator,
			'quotes'       => $quotes,
			'rentals'      => $rentals,
		);
		( new Order\RefundSync( $rentals ) )->register();
		if ( is_admin() ) {
			( new Admin\OrderRentals( $rentals ) )->register();
			( new Admin\RentalsPage( new Admin\RentalsQuery( $bookings, new Admin\BookingRows( $availability ) ) ) )->register();
		}
		( new Email\OrderEmailDetails( $bookings ) )->register();
		( new Account\RentalsTab( $bookings ) )->register();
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
		 * @since 1.0.0
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'rentpilot_loaded', $this );
	}

	/**
	 * Booking repository.
	 *
	 * @return Rental\BookingRepository
	 */
	public function bookings(): Rental\BookingRepository {
		return $this->service( 'bookings' );
	}

	/**
	 * Availability service.
	 *
	 * @return Rental\AvailabilityService
	 */
	public function availability(): Rental\AvailabilityService {
		return $this->service( 'availability' );
	}

	/**
	 * Price calculator of the store.
	 *
	 * @return Rental\PriceCalculator
	 */
	public function calculator(): Rental\PriceCalculator {
		return $this->service( 'calculator' );
	}

	/**
	 * Quote service.
	 *
	 * @return Rental\QuoteService
	 */
	public function quotes(): Rental\QuoteService {
		return $this->service( 'quotes' );
	}

	/**
	 * Rental actions on order items (pickup, return, cancel).
	 *
	 * @return Order\RentalActions
	 */
	public function rentals(): Order\RentalActions {
		return $this->service( 'rentals' );
	}

	/**
	 * A shared service, once WooCommerce is active.
	 *
	 * @param string $id Service ID.
	 * @return mixed
	 * @throws \LogicException When called before the plugin booted with WooCommerce.
	 */
	private function service( string $id ) {
		if ( null === $this->services ) {
			throw new \LogicException( 'RentPilot services are available from the rentpilot_loaded action on.' );
		}
		return $this->services[ $id ];
	}

	/**
	 * Schedule the hourly cleanup of expired cart holds and unpaid orders, once.
	 */
	public function schedule_cleanup(): void {
		if ( false === wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK );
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
