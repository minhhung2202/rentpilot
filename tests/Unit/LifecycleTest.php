<?php
/**
 * Rental lifecycle.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\Booking;
use RentPilot\Rental\Lifecycle;
use RentPilot\Rental\LifecycleException;
use RentPilot\Rental\RentalPeriod;
use RentPilot\Tests\Support\InMemoryBookingRepository;

/**
 * Tests for Lifecycle and for items that stay out past their end.
 */
final class LifecycleTest extends TestCase {

	const PRODUCT = 86;

	/**
	 * In-memory bookings.
	 *
	 * @var InMemoryBookingRepository
	 */
	private $repository;

	/**
	 * Set up an empty table.
	 */
	protected function setUp(): void {
		$this->repository = new InMemoryBookingRepository();
	}

	/**
	 * UTC time.
	 *
	 * @param string $time Time.
	 * @return \DateTimeImmutable
	 */
	private function utc( string $time ): \DateTimeImmutable {
		return new \DateTimeImmutable( $time, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * One item, 1-hour buffer.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings                    = RentalSettings::defaults();
		$settings['units']           = 1;
		$settings['rules']['buffer'] = array(
			'value' => 1,
			'unit'  => 'hour',
		);
		return $settings;
	}

	/**
	 * Add a booking.
	 *
	 * @param string $start  Start.
	 * @param string $end    End.
	 * @param string $status Status.
	 * @return int
	 */
	private function add( string $start, string $end, string $status = Booking::STATUS_RESERVED ): int {
		$booking = Booking::create( self::PRODUCT, new RentalPeriod( $this->utc( $start ), $this->utc( $end ), 60 ), 60, 1, $status );
		return $this->repository->insert( $booking );
	}

	/**
	 * Service under test.
	 *
	 * @return Lifecycle
	 */
	private function lifecycle(): Lifecycle {
		return new Lifecycle( $this->repository, new AvailabilityService( $this->repository ) );
	}

	/**
	 * Free items for a period.
	 *
	 * @param string $start Start.
	 * @param string $end   End.
	 * @param string $now   Now.
	 * @return int
	 */
	private function free( string $start, string $end, string $now ): int {
		return ( new AvailabilityService( $this->repository ) )->available_units( self::PRODUCT, $this->settings(), new RentalPeriod( $this->utc( $start ), $this->utc( $end ), 60 ), $this->utc( $now ) );
	}

	/**
	 * Full path: pick up, overdue, return, complete.
	 */
	public function test_happy_path(): void {
		$id        = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$lifecycle = $this->lifecycle();

		$booking = $lifecycle->pick_up( $id, $this->utc( '2026-12-10 08:05' ), $this->utc( '2026-12-10 08:06' ) );
		$this->assertSame( Booking::STATUS_PICKED_UP, $booking->status );

		$this->assertSame( Booking::STATUS_OVERDUE, $lifecycle->mark_overdue( $id )->status );

		$booking = $lifecycle->return_items( $id, 60, $this->utc( '2026-12-10 14:00' ), $this->utc( '2026-12-10 14:00' ) );
		$this->assertSame( Booking::STATUS_RETURNED, $booking->status );
		$this->assertEquals( $this->utc( '2026-12-10 15:00' ), $booking->blocked_until );

		$this->assertSame( Booking::STATUS_COMPLETED, $lifecycle->complete( $id )->status );
		$this->assertSame( Booking::STATUS_RETURNED, $lifecycle->reopen( $id )->status );
	}

	/**
	 * A step from the wrong status, or applied twice, is refused.
	 */
	public function test_wrong_status_is_refused(): void {
		$id        = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$lifecycle = $this->lifecycle();

		try {
			$lifecycle->return_items( $id, 0, $this->utc( '2026-12-10 09:00' ), $this->utc( '2026-12-10 09:00' ) );
			$this->fail( 'Return before pickup must fail.' );
		} catch ( LifecycleException $e ) {
			$this->assertSame( Booking::STATUS_RESERVED, $this->repository->get( $id )->status );
		}

		$lifecycle->pick_up( $id, $this->utc( '2026-12-10 08:00' ), $this->utc( '2026-12-10 08:00' ) );
		$this->expectException( LifecycleException::class );
		$lifecycle->pick_up( $id, $this->utc( '2026-12-10 08:00' ), $this->utc( '2026-12-10 08:00' ) );
	}

	/**
	 * Times in the future, or a return before the pickup, are refused.
	 */
	public function test_invalid_times(): void {
		$id        = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$lifecycle = $this->lifecycle();

		try {
			$lifecycle->pick_up( $id, $this->utc( '2026-12-10 09:00' ), $this->utc( '2026-12-10 08:00' ) );
			$this->fail( 'A future pickup must fail.' );
		} catch ( LifecycleException $e ) {
			$this->assertNull( $this->repository->get( $id )->picked_up );
		}

		$lifecycle->pick_up( $id, $this->utc( '2026-12-10 08:30' ), $this->utc( '2026-12-10 08:30' ) );
		$this->expectException( LifecycleException::class );
		$lifecycle->return_items( $id, 0, $this->utc( '2026-12-10 08:00' ), $this->utc( '2026-12-10 09:00' ) );
	}

	/**
	 * Items cannot be picked up before the rental starts.
	 */
	public function test_pickup_before_start_is_refused(): void {
		$id        = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$lifecycle = $this->lifecycle();
		try {
			$lifecycle->pick_up( $id, $this->utc( '2026-12-10 07:59' ), $this->utc( '2026-12-10 07:59' ) );
			$this->fail( 'An early pickup was accepted.' );
		} catch ( LifecycleException $e ) {
			$this->assertSame( Booking::STATUS_RESERVED, $this->repository->get( $id )->status );
		}
		$this->assertSame( Booking::STATUS_PICKED_UP, $lifecycle->pick_up( $id, $this->utc( '2026-12-10 08:00' ), $this->utc( '2026-12-10 08:00' ) )->status );
	}

	/**
	 * A pickup after the rental ended is refused: the rental was over by then.
	 */
	public function test_pickup_after_end_is_refused(): void {
		$id        = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$lifecycle = $this->lifecycle();
		try {
			$lifecycle->pick_up( $id, $this->utc( '2026-12-13 09:00' ), $this->utc( '2026-12-13 09:00' ) );
			$this->fail( 'A pickup after the end was accepted.' );
		} catch ( LifecycleException $e ) {
			$this->assertSame( Booking::STATUS_RESERVED, $this->repository->get( $id )->status );
		}
		$this->assertSame( Booking::STATUS_PICKED_UP, $lifecycle->pick_up( $id, $this->utc( '2026-12-10 12:00' ), $this->utc( '2026-12-13 09:00' ) )->status );
	}

	/**
	 * A missed pickup is a reserved rental whose end has passed.
	 */
	public function test_missed_pickup(): void {
		$booking = $this->repository->get( $this->add( '2026-12-10 08:00', '2026-12-10 12:00' ) );
		$this->assertFalse( $booking->is_missed_pickup( $this->utc( '2026-12-10 11:59' ) ) );
		$this->assertTrue( $booking->is_missed_pickup( $this->utc( '2026-12-10 12:00' ) ) );
		$this->assertSame( Booking::MISSED_PICKUP, $booking->display_status( $this->utc( '2026-12-11 00:00' ) ) );

		$out = $this->repository->get( $this->add( '2026-12-11 08:00', '2026-12-11 12:00', Booking::STATUS_PICKED_UP ) );
		$this->assertFalse( $out->is_missed_pickup( $this->utc( '2026-12-12 00:00' ) ) );
		$this->assertSame( Booking::STATUS_PICKED_UP, $out->display_status( $this->utc( '2026-12-11 11:59' ) ) );
		// Not back after the end: shown as overdue before any overdue check stores it.
		$this->assertTrue( $out->is_late( $this->utc( '2026-12-11 12:00' ) ) );
		$this->assertSame( Booking::STATUS_OVERDUE, $out->display_status( $this->utc( '2026-12-12 00:00' ) ) );
	}

	/**
	 * A missed pickup is recorded as picked up and returned in one step, never overdue, and the
	 * item is free again after the return plus the buffer.
	 */
	public function test_pick_up_and_return(): void {
		$id      = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$booking = $this->lifecycle()->pick_up_and_return( $id, 60, $this->utc( '2026-12-10 08:10' ), $this->utc( '2026-12-10 11:50' ), $this->utc( '2026-12-13 09:00' ) );

		$this->assertSame( Booking::STATUS_RETURNED, $booking->status );
		$this->assertEquals( $this->utc( '2026-12-10 08:10' ), $booking->picked_up );
		$this->assertEquals( $this->utc( '2026-12-10 11:50' ), $booking->returned );
		$this->assertEquals( $this->utc( '2026-12-10 12:50' ), $booking->blocked_until );
		$this->assertSame( array(), $this->repository->find_past_end( $this->utc( '2026-12-13 09:00' ) ) );
		$this->assertSame( 1, $this->free( '2026-12-14 08:00', '2026-12-14 10:00', '2026-12-13 09:00' ) );
	}

	/**
	 * The combined step checks both times and only runs on a reserved rental.
	 */
	public function test_pick_up_and_return_invalid(): void {
		$id        = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$lifecycle = $this->lifecycle();
		$now       = $this->utc( '2026-12-13 09:00' );
		$cases     = array(
			'pickup before start'  => array( '2026-12-10 07:00', '2026-12-10 11:00' ),
			'pickup after end'     => array( '2026-12-11 08:00', '2026-12-11 09:00' ),
			'return before pickup' => array( '2026-12-10 10:00', '2026-12-10 09:00' ),
			'return in the future' => array( '2026-12-10 08:00', '2026-12-14 09:00' ),
		);
		foreach ( $cases as $name => $times ) {
			try {
				$lifecycle->pick_up_and_return( $id, 0, $this->utc( $times[0] ), $this->utc( $times[1] ), $now );
				$this->fail( 'Accepted: ' . $name );
			} catch ( LifecycleException $e ) {
				$this->assertSame( Booking::STATUS_RESERVED, $this->repository->get( $id )->status, $name );
			}
		}

		// A late return is allowed (the late fee is worked out from it).
		$this->assertSame( Booking::STATUS_RETURNED, $lifecycle->pick_up_and_return( $id, 0, $this->utc( '2026-12-10 08:00' ), $this->utc( '2026-12-12 08:00' ), $now )->status );

		$this->expectException( LifecycleException::class );
		$lifecycle->pick_up_and_return( $id, 0, $this->utc( '2026-12-10 08:00' ), $this->utc( '2026-12-10 09:00' ), $now );
	}

	/**
	 * Only reserved rentals can be cancelled; cancelled ones free the item.
	 */
	public function test_cancel(): void {
		$id = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$this->assertSame( 0, $this->free( '2026-12-10 09:00', '2026-12-10 10:00', '2026-12-09 00:00' ) );
		$this->lifecycle()->cancel( $id );
		$this->assertSame( 1, $this->free( '2026-12-10 09:00', '2026-12-10 10:00', '2026-12-09 00:00' ) );

		$out = $this->add( '2026-12-11 08:00', '2026-12-11 12:00', Booking::STATUS_PICKED_UP );
		$this->expectException( LifecycleException::class );
		$this->lifecycle()->cancel( $out );
	}

	/**
	 * An item still out after its end blocks every later window until it is returned.
	 */
	public function test_item_out_past_end_blocks(): void {
		$id = $this->add( '2026-12-10 08:00', '2026-12-10 12:00', Booking::STATUS_PICKED_UP );

		// Before the end it only blocks its own period plus buffer.
		$this->assertSame( 1, $this->free( '2026-12-12 08:00', '2026-12-12 10:00', '2026-12-10 09:00' ) );
		// Not back after end + buffer: blocks later windows.
		$this->assertSame( 0, $this->free( '2026-12-12 08:00', '2026-12-12 10:00', '2026-12-10 13:30' ) );

		$this->lifecycle()->return_items( $id, 60, $this->utc( '2026-12-10 14:00' ), $this->utc( '2026-12-10 14:00' ) );
		$this->assertSame( 1, $this->free( '2026-12-12 08:00', '2026-12-12 10:00', '2026-12-10 14:00' ) );
		$this->assertSame( 0, $this->free( '2026-12-10 14:30', '2026-12-10 16:00', '2026-12-10 14:00' ) );
	}

	/**
	 * An early return frees the item; undoing it fails once someone booked the freed time.
	 */
	public function test_undo_return(): void {
		$id        = $this->add( '2026-12-10 08:00', '2026-12-10 18:00', Booking::STATUS_PICKED_UP );
		$lifecycle = $this->lifecycle();

		$lifecycle->return_items( $id, 60, $this->utc( '2026-12-10 10:00' ), $this->utc( '2026-12-10 10:00' ) );
		$this->assertSame( 1, $this->free( '2026-12-10 12:00', '2026-12-10 14:00', '2026-12-10 10:00' ) );

		$booking = $lifecycle->undo_return( $id, $this->settings(), $this->utc( '2026-12-10 10:05' ) );
		$this->assertSame( Booking::STATUS_PICKED_UP, $booking->status );
		$this->assertNull( $booking->returned );
		$this->assertEquals( $this->utc( '2026-12-10 19:00' ), $booking->blocked_until );

		$lifecycle->return_items( $id, 60, $this->utc( '2026-12-10 10:00' ), $this->utc( '2026-12-10 10:10' ) );
		$this->add( '2026-12-10 12:00', '2026-12-10 14:00' );
		$this->expectException( LifecycleException::class );
		$lifecycle->undo_return( $id, $this->settings(), $this->utc( '2026-12-10 10:15' ) );
	}

	/**
	 * Undoing a return past the planned end would block every later window: refused when a
	 * later booking exists.
	 */
	public function test_undo_return_past_end_checks_later_bookings(): void {
		$id        = $this->add( '2026-12-01 08:00', '2026-12-02 08:00', Booking::STATUS_PICKED_UP );
		$lifecycle = $this->lifecycle();
		$lifecycle->return_items( $id, 60, $this->utc( '2026-12-03 08:00' ), $this->utc( '2026-12-03 08:00' ) );
		$this->add( '2026-12-20 08:00', '2026-12-21 08:00' );

		$this->expectException( LifecycleException::class );
		$lifecycle->undo_return( $id, $this->settings(), $this->utc( '2026-12-04 08:00' ) );
	}

	/**
	 * Overdue candidates are picked-up rentals past their end, oldest first.
	 */
	public function test_past_end(): void {
		$this->add( '2026-12-10 08:00', '2026-12-10 12:00', Booking::STATUS_PICKED_UP );
		$older = $this->add( '2026-12-09 08:00', '2026-12-09 12:00', Booking::STATUS_PICKED_UP );
		$this->add( '2026-12-09 08:00', '2026-12-09 12:00', Booking::STATUS_RESERVED );
		$this->add( '2026-12-11 08:00', '2026-12-11 12:00', Booking::STATUS_PICKED_UP );

		$found = $this->repository->find_past_end( $this->utc( '2026-12-10 13:00' ) );
		$this->assertCount( 2, $found );
		$this->assertSame( $older, $found[0]->id );
	}

	/**
	 * A reserved rental is overbooked while an earlier rental of its only item is overdue.
	 */
	public function test_overbooked_by_overdue_item(): void {
		$service = new AvailabilityService( $this->repository );
		$late    = $this->add( '2026-12-10 08:00', '2026-12-10 12:00', Booking::STATUS_OVERDUE );
		$next    = $this->repository->get( $this->add( '2026-12-11 08:00', '2026-12-11 12:00' ) );

		$this->assertFalse( $service->is_overbooked( $next, $this->settings(), $this->utc( '2026-12-10 11:00' ) ) );
		$this->assertTrue( $service->is_overbooked( $next, $this->settings(), $this->utc( '2026-12-10 14:00' ) ) );
		unset( $late );
	}

	/**
	 * Quantity of a reserved rental can only go down.
	 */
	public function test_reduce_quantity(): void {
		$booking = Booking::create( self::PRODUCT, new RentalPeriod( $this->utc( '2026-12-10 08:00' ), $this->utc( '2026-12-10 12:00' ), 60 ), 0, 3 );
		$id      = $this->repository->insert( $booking );
		$this->assertSame( 2, $this->lifecycle()->reduce_quantity( $id, 2 )->qty );
		$this->assertSame( 2, $this->lifecycle()->reduce_quantity( $id, 5 )->qty );
	}

	/**
	 * Undo pickup reserves the rental again, or cancels it when the order released its items.
	 */
	public function test_undo_pick_up_in_released_order_cancels(): void {
		$lifecycle = $this->lifecycle();
		$kept      = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$lifecycle->pick_up( $kept, $this->utc( '2026-12-10 09:00' ), $this->utc( '2026-12-10 09:00' ) );
		$this->assertSame( Booking::STATUS_RESERVED, $lifecycle->undo_pick_up( $kept )->status );

		$this->repository = new InMemoryBookingRepository();
		$lifecycle        = $this->lifecycle();
		$released         = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$lifecycle->pick_up( $released, $this->utc( '2026-12-10 09:00' ), $this->utc( '2026-12-10 09:00' ) );
		$done = $lifecycle->undo_pick_up( $released, true );
		$this->assertSame( Booking::STATUS_CANCELLED, $done->status );
		$this->assertNull( $done->picked_up );
		$this->assertSame( 1, $this->free( '2026-12-10 08:00', '2026-12-10 12:00', '2026-12-10 09:00' ) );
	}

	/**
	 * Undo pickup does not book again items refunded while they were out: a fully refunded
	 * rental is cancelled, a partly refunded one keeps only the items not refunded.
	 */
	public function test_undo_pick_up_respects_refunded_items(): void {
		$lifecycle = $this->lifecycle();
		$refunded  = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		$lifecycle->pick_up( $refunded, $this->utc( '2026-12-10 09:00' ), $this->utc( '2026-12-10 09:00' ) );
		$done = $lifecycle->undo_pick_up( $refunded, false, 0 );
		$this->assertSame( Booking::STATUS_CANCELLED, $done->status );
		$this->assertSame( 1, $this->free( '2026-12-10 08:00', '2026-12-10 12:00', '2026-12-10 09:00' ) );

		$this->repository = new InMemoryBookingRepository();
		$lifecycle        = $this->lifecycle();
		$booking          = Booking::create( self::PRODUCT, new RentalPeriod( $this->utc( '2026-12-10 08:00' ), $this->utc( '2026-12-10 12:00' ), 60 ), 60, 3 );
		$partly           = $this->repository->insert( $booking );
		$lifecycle->pick_up( $partly, $this->utc( '2026-12-10 09:00' ), $this->utc( '2026-12-10 09:00' ) );
		$done = $lifecycle->undo_pick_up( $partly, false, 2 );
		$this->assertSame( Booking::STATUS_RESERVED, $done->status );
		$this->assertSame( 2, $done->qty );

		$lifecycle->pick_up( $partly, $this->utc( '2026-12-10 09:00' ), $this->utc( '2026-12-10 09:00' ) );
		$this->assertSame( 2, $lifecycle->undo_pick_up( $partly, false, 5 )->qty );
	}

	/**
	 * More items are booked only when they are free; fewer always; never once picked up.
	 */
	public function test_set_quantity(): void {
		$settings          = $this->settings();
		$settings['units'] = 3;
		$now               = $this->utc( '2026-12-01 00:00' );
		$lifecycle         = $this->lifecycle();
		$id                = $this->add( '2026-12-10 08:00', '2026-12-10 12:00' );
		// Another rental takes one item from the end of the buffer window.
		$this->add( '2026-12-10 12:30', '2026-12-10 15:00' );

		$this->assertSame( 2, $lifecycle->set_quantity( $id, 2, $settings, $now )->qty );
		try {
			$lifecycle->set_quantity( $id, 3, $settings, $now );
			$this->fail( 'Booked more items than are free.' );
		} catch ( LifecycleException $e ) {
			$this->assertSame( 'Only 2 items are free for the rental period.', $e->getMessage() );
		}
		$this->assertSame( 2, $this->repository->get( $id )->qty );
		$this->assertSame( 1, $lifecycle->set_quantity( $id, 1, $settings, $now )->qty );

		$lifecycle->cancel( $id );
		$this->assertSame( 3, $lifecycle->set_quantity( $id, 3, $settings, $now )->qty, 'A cancelled rental blocks nothing.' );

		$out = $this->add( '2026-12-11 08:00', '2026-12-11 12:00' );
		$lifecycle->pick_up( $out, $this->utc( '2026-12-11 09:00' ), $this->utc( '2026-12-11 09:00' ) );
		$this->expectException( LifecycleException::class );
		$lifecycle->set_quantity( $out, 2, $settings, $now );
	}
}
