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

	/**
	 * Add one rental to a shopper's cart as a request does: the cart lines it sees and the
	 * line's own hold (0 for a new line).
	 *
	 * @param string $owner      Owner key.
	 * @param int[]  $line_holds Hold IDs of the cart lines the request sees.
	 * @param int    $booking_id The line's hold.
	 * @param string $now        Local time.
	 * @return \RentPilot\Rental\HoldResult
	 */
	private function add( string $owner, array $line_holds, int $booking_id = 0, string $now = '2026-12-01 10:00' ): \RentPilot\Rental\HoldResult {
		$settings                = $this->settings();
		$settings['units']       = 50;
		$this->repository->clock = $this->now( $now );
		return $this->service()->hold_in_cart( $owner, 5, $line_holds, self::PRODUCT, $settings, $this->rules(), '2026-12-10', '2026-12-12', 1, $booking_id, $this->now( $now ) );
	}

	/**
	 * Parallel requests of one session each see an empty cart (the session is saved last-write
	 * wins), yet the shopper ends with no more than five holds.
	 */
	public function test_parallel_adds_stop_at_the_cap(): void {
		$owner = HoldService::owner_key( 'session-1' );
		$held  = 0;
		for ( $i = 0; $i < 10; $i++ ) {
			$result = $this->add( $owner, array() );
			if ( $result->is_held() ) {
				++$held;
			} else {
				$this->assertArrayHasKey( 'too_many', $result->errors() );
			}
		}
		$this->assertSame( 5, $held );
		$this->assertCount( 5, $this->repository->find_cart_holds( HoldService::CART_SOURCE, $owner ) );

		// Another shopper is not affected.
		$this->assertTrue( $this->add( HoldService::owner_key( 'session-2' ), array() )->is_held() );
	}

	/**
	 * A line that already has its hold is renewed at the cap; a new one is refused.
	 */
	public function test_cart_lines_are_renewed_at_the_cap(): void {
		$owner = HoldService::owner_key( 'session-1' );
		$ids   = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$booking = $this->add( $owner, $ids )->booking();
			$this->assertNotNull( $booking );
			$ids[] = $booking->id;
		}
		$renewed = $this->add( $owner, $ids, $ids[2], '2026-12-01 10:05' )->booking();
		$this->assertNotNull( $renewed );
		$this->assertSame( $ids[2], $renewed->id );
		$this->assertArrayHasKey( 'too_many', $this->add( $owner, $ids, 0, '2026-12-01 10:05' )->errors() );
	}

	/**
	 * Holds no cart line refers to are released once the grace time has passed, and only then.
	 */
	public function test_orphans_are_released_after_the_grace_time(): void {
		$owner = HoldService::owner_key( 'session-1' );
		$ids   = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = (int) $this->add( $owner, array() )->booking()->id;
		}
		$kept = array( $ids[0], $ids[1] );

		$this->assertSame( 0, $this->service()->release_orphans( $owner, $kept, $this->now( '2026-12-01 10:04' ) ) );
		$this->assertSame( 3, $this->service()->release_orphans( $owner, $kept, $this->now( '2026-12-01 10:05' ) ) );
		$this->assertSame( $kept, array_keys( $this->repository->rows ) );

		// The cart (two lines) can take three more rentals.
		for ( $i = 0; $i < 3; $i++ ) {
			$kept[] = (int) $this->add( $owner, $kept, 0, '2026-12-01 10:06' )->booking()->id;
		}
		$this->assertArrayHasKey( 'too_many', $this->add( $owner, $kept, 0, '2026-12-01 10:06' )->errors() );
	}

	/**
	 * A cart hold becomes an order's rental: it no longer counts for the shopper.
	 */
	public function test_reserved_hold_leaves_the_cart(): void {
		$owner   = HoldService::owner_key( 'session-1' );
		$booking = $this->add( $owner, array() )->booking();
		$this->assertNotNull( $booking );
		$this->assertSame( HoldService::CART_SOURCE, $booking->source );

		$reserved = $this->reserve( $booking->id, 900 );
		$this->assertNotNull( $reserved );
		$this->assertSame( '', $this->repository->rows[ $booking->id ]->source );
		$this->assertSame( '', $this->repository->rows[ $booking->id ]->source_uid );
		$this->assertCount( 0, $this->repository->find_cart_holds( HoldService::CART_SOURCE, $owner ) );
	}

	/**
	 * Without a session the cart lines are counted, and the hold carries no owner.
	 */
	public function test_without_a_session_cart_lines_are_counted(): void {
		$this->assertArrayHasKey( 'too_many', $this->add( '', array( 1, 2, 3, 4, 5 ) )->errors() );
		$booking = $this->add( '', array( 1, 2, 3, 4 ) )->booking();
		$this->assertNotNull( $booking );
		$this->assertSame( '', $booking->source );
	}

	/**
	 * The owner key does not store the session key.
	 */
	public function test_owner_key(): void {
		$this->assertSame( '', HoldService::owner_key( '' ) );
		$this->assertSame( 40, strlen( HoldService::owner_key( 't_abc' ) ) );
		$this->assertStringNotContainsString( 't_abc', HoldService::owner_key( 't_abc' ) );
		$this->assertNotSame( HoldService::owner_key( 'a' ), HoldService::owner_key( 'b' ) );
	}
}
