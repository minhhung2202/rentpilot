<?php
/**
 * In-memory bookings table for unit tests.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Support;

use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

/**
 * Same behaviour as BookingRepository, without a database.
 */
class InMemoryBookingRepository extends BookingRepository {

	/**
	 * Rows by ID.
	 *
	 * @var array<int, Booking>
	 */
	public $rows = array();

	/**
	 * Next ID.
	 *
	 * @var int
	 */
	private $next = 1;

	/**
	 * Insert.
	 *
	 * @param Booking $booking Booking.
	 * @return int
	 */
	public function insert( Booking $booking ): int {
		$booking->id                = $this->next++;
		$this->rows[ $booking->id ] = clone $booking;
		return $booking->id;
	}

	/**
	 * Update.
	 *
	 * @param Booking $booking Booking.
	 * @return bool
	 */
	public function update( Booking $booking ): bool {
		if ( ! isset( $this->rows[ $booking->id ] ) ) {
			return false;
		}
		$this->rows[ $booking->id ] = clone $booking;
		return true;
	}

	/**
	 * Delete.
	 *
	 * @param int $id ID.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		unset( $this->rows[ $id ] );
		return true;
	}

	/**
	 * Delete a hold.
	 *
	 * @param int $id ID.
	 * @return bool
	 */
	public function delete_hold( int $id ): bool {
		if ( isset( $this->rows[ $id ] ) && Booking::STATUS_HOLD === $this->rows[ $id ]->status ) {
			unset( $this->rows[ $id ] );
			return true;
		}
		return false;
	}

	/**
	 * Get.
	 *
	 * @param int $id ID.
	 * @return Booking|null
	 */
	public function get( int $id ): ?Booking {
		return isset( $this->rows[ $id ] ) ? clone $this->rows[ $id ] : null;
	}

	/**
	 * By order.
	 *
	 * @param int $order_id Order ID.
	 * @return Booking[]
	 */
	public function find_by_order( int $order_id ): array {
		$found = array();
		foreach ( $this->rows as $row ) {
			if ( $row->order_id === $order_id ) {
				$found[] = clone $row;
			}
		}
		return $found;
	}

	/**
	 * Blocking bookings, with the same rules as the SQL query.
	 *
	 * @param int                $product_id Product ID.
	 * @param \DateTimeImmutable $from       From.
	 * @param \DateTimeImmutable $to         To.
	 * @param \DateTimeImmutable $now        Now.
	 * @param int                $exclude_id Excluded ID.
	 * @return Booking[]
	 */
	public function find_blocking( int $product_id, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now, int $exclude_id = 0 ): array {
		$found = array();
		foreach ( $this->rows as $row ) {
			$active  = in_array( $row->status, Booking::blocking_statuses(), true )
				&& ( Booking::STATUS_HOLD !== $row->status || ( null !== $row->hold_expires && $row->hold_expires > $now ) );
			$overlap = $row->start < $to && ( $row->blocked_until > $from || ( $row->is_out() && $row->blocked_until <= $now ) );
			if ( $row->product_id === $product_id && $row->id !== $exclude_id && $active && $overlap ) {
				$found[] = clone $row;
			}
		}
		return $found;
	}

	/**
	 * Picked-up bookings past their end.
	 *
	 * @param \DateTimeImmutable $now   Now.
	 * @param int                $limit Limit.
	 * @return Booking[]
	 */
	public function find_past_end( \DateTimeImmutable $now, int $limit = 200 ): array {
		$found = array();
		foreach ( $this->rows as $row ) {
			if ( Booking::STATUS_PICKED_UP === $row->status && $row->end < $now ) {
				$found[] = clone $row;
			}
		}
		usort(
			$found,
			static function ( Booking $a, Booking $b ): int {
				return $a->end <=> $b->end;
			}
		);
		return array_slice( $found, 0, $limit );
	}

	/**
	 * No real lock in memory.
	 *
	 * @param int      $product_id Product ID.
	 * @param callable $callback   Callback.
	 * @return mixed
	 */
	public function with_product_lock( int $product_id, callable $callback ) {
		unset( $product_id );
		return $callback();
	}

	/**
	 * No real lock in memory.
	 *
	 * @param int      $booking_id Booking ID.
	 * @param callable $callback   Callback.
	 * @return mixed
	 */
	public function with_booking_lock( int $booking_id, callable $callback ) {
		unset( $booking_id );
		return $callback();
	}
}
