<?php
/**
 * Cart holds and order reservations.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\HoldService;
use RentPilot\Rental\PeriodFactory;
use RentPilot\Rental\PriceCalculator;
use RentPilot\Rental\QuoteService;
use RentPilot\Rental\StoreSchedule;
use RentPilot\Tests\Support\InMemoryBookingRepository;

/**
 * Tests for HoldService, with an in-memory bookings table.
 */
final class HoldServiceTest extends TestCase {

	const TIMEZONE = 'Asia/Ho_Chi_Minh';

	const PRODUCT = 86;

	/**
	 * In-memory bookings.
	 *
	 * @var InMemoryBookingRepository
	 */
	private $repository;

	/**
	 * Orders that are not paid yet.
	 *
	 * @var int[]
	 */
	private $unpaid = array();

	/**
	 * Set up an empty bookings table.
	 */
	protected function setUp(): void {
		$this->unpaid     = array();
		$this->repository = new InMemoryBookingRepository();
	}

	/**
	 * Service under test.
	 *
	 * @return HoldService
	 */
	private function service(): HoldService {
		$quotes = new QuoteService( new AvailabilityService( $this->repository ), new PriceCalculator( 2 ), new PeriodFactory( $this->timezone() ) );
		return new HoldService(
			$this->repository,
			$quotes,
			function ( int $order_id ): bool {
				return in_array( $order_id, $this->unpaid, true );
			}
		);
	}

	/**
	 * Store timezone.
	 *
	 * @return \DateTimeZone
	 */
	private function timezone(): \DateTimeZone {
		return new \DateTimeZone( self::TIMEZONE );
	}

	/**
	 * Daily settings, one item.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings                            = RentalSettings::defaults();
		$settings['units']                   = 1;
		$settings['pricing']['rates']['day'] = '30';
		return $settings;
	}

	/**
	 * Rules with no closed days.
	 *
	 * @return BookingRules
	 */
	private function rules(): BookingRules {
		return new BookingRules( new StoreSchedule(), $this->timezone(), 365 );
	}

	/**
	 * A fixed "now".
	 *
	 * @param string $time Local time.
	 * @return \DateTimeImmutable
	 */
	private function now( string $time = '2026-12-01 10:00' ): \DateTimeImmutable {
		return new \DateTimeImmutable( $time, $this->timezone() );
	}

	/**
	 * Hold the 10th–12th.
	 *
	 * @param int $booking_id Current booking of the line.
	 * @return Booking|null
	 */
	private function hold( int $booking_id = 0 ): ?Booking {
		return $this->service()->hold( self::PRODUCT, $this->settings(), $this->rules(), '2026-12-10', '2026-12-12', 1, $booking_id, $this->now() )->booking();
	}

	/**
	 * Reserve the 10th–12th for an order.
	 *
	 * @param int         $booking_id Line's booking.
	 * @param int         $order_id   Order ID.
	 * @param string|null $origin     Origin.
	 * @return Booking|null
	 */
	private function reserve( int $booking_id, int $order_id, ?string &$origin = null ): ?Booking {
		$period = ( new PeriodFactory( $this->timezone() ) )->from_dates( '2026-12-10', '2026-12-12' );
		return $this->service()->reserve( self::PRODUCT, $this->settings(), $this->rules(), $period, 1, $booking_id, $order_id, 7, $this->now(), $origin );
	}

	/**
	 * A second cart cannot hold the only item.
	 */
	public function test_second_cart_is_refused(): void {
		$this->assertNotNull( $this->hold() );
		$this->assertNull( $this->hold() );
	}

	/**
	 * Renewing the line's own hold keeps one booking.
	 */
	public function test_renewing_keeps_the_same_hold(): void {
		$first = $this->hold();
		$this->assertNotNull( $first );
		$again = $this->hold( $first->id );
		$this->assertNotNull( $again );
		$this->assertSame( $first->id, $again->id );
		$this->assertCount( 1, $this->repository->rows );
	}

	/**
	 * A cart whose order is placed but not paid keeps its reservation: renewing does not
	 * count it against the customer, nor turn it back into a hold.
	 */
	public function test_unpaid_order_reservation_stays_with_the_cart(): void {
		$hold = $this->hold();
		$this->assertNotNull( $hold );
		$reserved = $this->reserve( $hold->id, 500 );
		$this->assertNotNull( $reserved );
		$this->unpaid = array( 500 );

		$renewed = $this->hold( $hold->id );
		$this->assertNotNull( $renewed );
		$this->assertSame( Booking::STATUS_RESERVED, $renewed->status );
		$this->assertSame( 500, $renewed->order_id );
		$this->assertCount( 1, $this->repository->rows );

		// A new order from the same cart takes the reservation over.
		$origin = null;
		$taken  = $this->reserve( $hold->id, 501, $origin );
		$this->assertNotNull( $taken );
		$this->assertSame( 'taken', $origin );
		$this->assertSame( 501, $taken->order_id );
		$this->assertCount( 1, $this->repository->rows );
	}

	/**
	 * A paid order's reservation is not the cart's any more.
	 */
	public function test_paid_reservation_is_not_reused(): void {
		$hold = $this->hold();
		$this->assertNotNull( $hold );
		$this->assertNotNull( $this->reserve( $hold->id, 500 ) );

		$this->assertNull( $this->hold( $hold->id ) );
	}

	/**
	 * Reserving reports where the booking came from, and undoing follows it.
	 */
	public function test_undo_follows_origin(): void {
		$origin  = null;
		$created = $this->reserve( 0, 600, $origin );
		$this->assertNotNull( $created );
		$this->assertSame( 'created', $origin );
		$this->service()->undo_reserve( $created, (string) $origin, $this->now() );
		$this->assertCount( 0, $this->repository->rows );

		$hold = $this->hold();
		$this->assertNotNull( $hold );
		$reserved = $this->reserve( $hold->id, 601, $origin );
		$this->assertNotNull( $reserved );
		$this->assertSame( 'hold', $origin );
		$this->service()->undo_reserve( $reserved, (string) $origin, $this->now() );
		$this->assertSame( Booking::STATUS_HOLD, $this->repository->rows[ $hold->id ]->status );

		$again = $this->reserve( $hold->id, 601 );
		$this->assertNotNull( $again );
		$this->assertNotNull( $this->reserve( $hold->id, 601, $origin ) );
		$this->assertSame( 'order', $origin );
		$this->service()->undo_reserve( $again, 'order', $this->now() );
		$this->assertSame( Booking::STATUS_RESERVED, $this->repository->rows[ $hold->id ]->status );
	}

	/**
	 * The booking rules are checked again when the order is placed.
	 */
	public function test_reserve_checks_the_rules(): void {
		$settings                       = $this->settings();
		$settings['rules']['lead_time'] = array(
			'value' => 2,
			'unit'  => 'day',
		);
		$period                         = ( new PeriodFactory( $this->timezone() ) )->from_dates( '2026-12-02', '2026-12-03' );

		$this->assertNull( $this->service()->reserve( self::PRODUCT, $settings, $this->rules(), $period, 1, 0, 700, 1, $this->now() ) );
		$this->assertCount( 0, $this->repository->rows );
	}

	/**
	 * Cancelling an order frees the item; restoring takes it back only while it is free.
	 */
	public function test_cancel_and_restore(): void {
		$hold = $this->hold();
		$this->assertNotNull( $hold );
		$this->assertNotNull( $this->reserve( $hold->id, 800 ) );

		$cancelled = $this->service()->cancel_order( 800 );
		$this->assertCount( 1, $cancelled );
		$this->assertNotNull( $this->hold() );

		$this->assertFalse( $this->service()->restore( $cancelled[0], $this->settings(), $this->now() ) );
	}
}
