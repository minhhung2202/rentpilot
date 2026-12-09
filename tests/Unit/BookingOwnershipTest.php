<?php
/**
 * A rental item only acts on its own booking.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Order\OrderBookings;
use RentPilot\Order\RentalActions;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\Booking;
use RentPilot\Rental\Lifecycle;
use RentPilot\Tests\Support\InMemoryBookingRepository;

require_once dirname( __DIR__ ) . '/Support/wc-stubs.php';

/**
 * Tests for RentalItem::owns() and RentalActions::booking().
 */
final class BookingOwnershipTest extends TestCase {

	/**
	 * Bookings storage.
	 *
	 * @var InMemoryBookingRepository
	 */
	private $repository;

	/**
	 * Fresh storage for each test.
	 */
	protected function setUp(): void {
		$this->repository = new InMemoryBookingRepository();
	}

	/**
	 * A rental item of order 10, line 100, whose meta points to a booking.
	 *
	 * @param int $booking_id Stored booking ID.
	 * @return RentalItem
	 */
	private function rental( int $booking_id ): RentalItem {
		$order     = new \WC_Order();
		$order->id = 10;
		$item      = new \WC_Order_Item_Product();
		$item->id  = 100;

		$item->meta[ OrderBookings::META_START ]      = '2026-12-10';
		$item->meta[ OrderBookings::META_BOOKING_ID ] = (string) $booking_id;
		return new RentalItem( $order, $item );
	}

	/**
	 * Store a booking of an order line.
	 *
	 * @param int    $order_id      Order ID.
	 * @param int    $order_item_id Order item ID.
	 * @param string $status        Status.
	 * @return int Booking ID.
	 */
	private function booking( int $order_id, int $order_item_id, string $status = Booking::STATUS_RESERVED ): int {
		$booking                = new Booking();
		$booking->product_id    = 5;
		$booking->order_id      = $order_id;
		$booking->order_item_id = $order_item_id;
		$booking->status        = $status;
		return $this->repository->insert( $booking );
	}

	/**
	 * Actions service over the in-memory storage.
	 *
	 * @return RentalActions
	 */
	private function actions(): RentalActions {
		return new RentalActions( $this->repository, new Lifecycle( $this->repository, new AvailabilityService( $this->repository ) ) );
	}

	/**
	 * The item's own booking is found.
	 */
	public function test_own_booking_is_found(): void {
		$id      = $this->booking( 10, 100 );
		$booking = $this->actions()->booking( $this->rental( $id ) );

		$this->assertNotNull( $booking );
		$this->assertSame( $id, $booking->id );
		$this->assertTrue( $this->rental( $id )->owns( $booking ) );
	}

	/**
	 * A booking of another order is not the item's booking.
	 */
	public function test_booking_of_another_order_is_none(): void {
		$id = $this->booking( 11, 100 );
		$this->assertNull( $this->actions()->booking( $this->rental( $id ) ) );
	}

	/**
	 * A booking of another line of the same order is not the item's booking.
	 */
	public function test_booking_of_another_line_is_none(): void {
		$id = $this->booking( 10, 101 );
		$this->assertNull( $this->actions()->booking( $this->rental( $id ) ) );
	}

	/**
	 * A reservation that went back to being a cart hold belongs to no order.
	 */
	public function test_cart_hold_is_none(): void {
		$id = $this->booking( 0, 0, Booking::STATUS_HOLD );
		$this->assertNull( $this->actions()->booking( $this->rental( $id ) ) );
	}

	/**
	 * No stored ID or a missing booking is none.
	 */
	public function test_missing_booking_is_none(): void {
		$this->assertNull( $this->actions()->booking( $this->rental( 0 ) ) );
		$this->assertNull( $this->actions()->booking( $this->rental( 999 ) ) );
	}

	/**
	 * Run() refuses to act on a booking the item does not own.
	 */
	public function test_run_refuses_foreign_booking(): void {
		$id     = $this->booking( 11, 200 );
		$called = false;
		try {
			$this->actions()->run(
				$this->rental( $id ),
				static function ( Booking $booking ) use ( &$called ): Booking {
					$called = true;
					return $booking;
				}
			);
			$this->fail( 'Expected a LifecycleException.' );
		} catch ( \RentPilot\Rental\LifecycleException $e ) {
			$this->assertFalse( $called );
		}
		$this->assertSame( 11, $this->repository->get( $id )->order_id );
	}
}
