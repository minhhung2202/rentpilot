<?php
/**
 * An order item only takes over a booking tied to it.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Order\OrderBookings;
use RentPilot\Rental\Booking;
use RentPilot\Tests\Support\InMemoryBookingRepository;

require_once dirname( __DIR__ ) . '/Support/wc-stubs.php';

/**
 * Tests for OrderBookings::own_booking().
 */
final class OrderBookingsOwnBookingTest extends TestCase {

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
	 * Store a booking.
	 *
	 * @param int    $order_id Order ID, 0 for a cart hold.
	 * @param string $status   Status.
	 * @return int Booking ID.
	 */
	private function booking( int $order_id, string $status = Booking::STATUS_RESERVED ): int {
		$booking                = new Booking();
		$booking->product_id    = 5;
		$booking->order_id      = $order_id;
		$booking->order_item_id = $order_id > 0 ? 100 : 0;
		$booking->status        = $status;
		return $this->repository->insert( $booking );
	}

	/**
	 * Call own_booking() for an item of order 10 with these pointers.
	 *
	 * @param int $booking_id Stored booking ID.
	 * @param int $hold_id    Stored cart hold ID.
	 * @return Booking|null
	 */
	private function own( int $booking_id, int $hold_id ): ?Booking {
		$class    = new \ReflectionClass( OrderBookings::class );
		$bookings = $class->newInstanceWithoutConstructor();
		$property = $class->getProperty( 'bookings' );
		$property->setValue( $bookings, $this->repository );

		$order     = new \WC_Order();
		$order->id = 10;
		$item      = new \WC_Order_Item_Product();
		$item->id  = 100;

		$item->meta[ OrderBookings::META_BOOKING_ID ] = (string) $booking_id;
		$item->meta[ OrderBookings::META_HOLD_ID ]    = (string) $hold_id;

		$method = $class->getMethod( 'own_booking' );
		return $method->invoke( $bookings, $order, $item );
	}

	/**
	 * The order's own reservation (or cancelled booking) is found through the booking ID.
	 */
	public function test_own_reservation_is_found(): void {
		$id = $this->booking( 10 );
		$this->assertSame( $id, $this->own( $id, 0 )->id );

		$cancelled = $this->booking( 10, Booking::STATUS_CANCELLED );
		$this->assertSame( $cancelled, $this->own( $cancelled, 0 )->id );
	}

	/**
	 * The cart hold that became this order's reservation is found through the hold ID.
	 */
	public function test_reserved_hold_is_found(): void {
		$id = $this->booking( 10 );
		$this->assertSame( $id, $this->own( 0, $id )->id );
	}

	/**
	 * A booking ID pointing to another order's reservation is not the order's, and does not
	 * hide the order's real booking behind the hold ID.
	 */
	public function test_other_orders_booking_is_not_own(): void {
		$other = $this->booking( 11 );
		$this->assertNull( $this->own( $other, 0 ) );

		$real = $this->booking( 10 );
		$this->assertSame( $real, $this->own( $other, $real )->id );
	}

	/**
	 * A cart hold belongs to no order.
	 */
	public function test_cart_hold_is_not_own(): void {
		$hold = $this->booking( 0, Booking::STATUS_HOLD );
		$this->assertNull( $this->own( $hold, $hold ) );
	}

	/**
	 * Missing bookings are none.
	 */
	public function test_missing_booking_is_none(): void {
		$this->assertNull( $this->own( 0, 0 ) );
		$this->assertNull( $this->own( 999, 998 ) );
	}
}
