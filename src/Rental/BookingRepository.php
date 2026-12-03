<?php
/**
 * Bookings table access.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

use RentPilot\Install\Schema;

defined( 'ABSPATH' ) || exit;

// Bookings must be read live (availability) and the table is our own, so the direct-query
// sniffs are disabled for this class; every query is prepared.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Reads and writes bookings in the `{prefix}rentpilot_bookings` table.
 */
class BookingRepository {

	/**
	 * MySQL datetime format.
	 */
	const DATETIME = 'Y-m-d H:i:s';

	/**
	 * Column formats, in the order of to_row(). wpdb writes NULL for null values whatever the format.
	 */
	const FORMATS = array( '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

	/**
	 * Insert a booking and set its ID.
	 *
	 * @param Booking $booking Booking.
	 * @return int New ID, 0 on failure.
	 */
	public function insert( Booking $booking ): int {
		global $wpdb;

		$now              = $this->now();
		$booking->created = $now;
		$booking->updated = $now;

		$inserted = $wpdb->insert( Schema::bookings_table(), $this->to_row( $booking ), self::FORMATS );
		if ( false === $inserted ) {
			return 0;
		}

		$booking->id = (int) $wpdb->insert_id;
		return $booking->id;
	}

	/**
	 * Save changes to an existing booking.
	 *
	 * @param Booking $booking Booking with an ID.
	 * @return bool
	 */
	public function update( Booking $booking ): bool {
		global $wpdb;

		if ( $booking->id <= 0 ) {
			return false;
		}
		$booking->updated = $this->now();

		$updated = $wpdb->update( Schema::bookings_table(), $this->to_row( $booking ), array( 'id' => $booking->id ), self::FORMATS, array( '%d' ) );
		if ( false === $updated ) {
			return false;
		}
		// 0 rows: either nothing changed, or the row is gone (deleted by the hold cleanup).
		return $updated > 0 || null !== $this->get( $booking->id );
	}

	/**
	 * Delete a booking.
	 *
	 * @param int $id Booking ID.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( Schema::bookings_table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * A booking by ID.
	 *
	 * @param int $id Booking ID.
	 * @return Booking|null
	 */
	public function get( int $id ): ?Booking {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::bookings_table(), $id ), ARRAY_A );
		return is_array( $row ) ? $this->from_row( $row ) : null;
	}

	/**
	 * Bookings of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return Booking[]
	 */
	public function find_by_order( int $order_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id', Schema::bookings_table(), $order_id ), ARRAY_A );
		return array_map( array( $this, 'from_row' ), (array) $rows );
	}

	/**
	 * Bookings of a product that block any part of a time window: blocking status,
	 * unexpired hold, and start/blocked-until overlapping the window. An item that is still
	 * out (picked up or overdue) after its blocked-until time blocks every later window.
	 *
	 * @param int                $product_id Product ID.
	 * @param \DateTimeImmutable $from       Window start.
	 * @param \DateTimeImmutable $to         Window end (exclusive).
	 * @param \DateTimeImmutable $now        Current time, to skip expired holds.
	 * @param int                $exclude_id Booking ID to leave out (when changing that booking), 0 for none.
	 * @return Booking[]
	 */
	public function find_blocking( int $product_id, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now, int $exclude_id = 0 ): array {
		global $wpdb;

		$statuses = Booking::blocking_statuses();
		if ( array() === $statuses ) {
			return array();
		}

		$out  = Booking::out_statuses();
		$args = array_merge(
			array( Schema::bookings_table(), $product_id, $exclude_id, $this->format( $to ), $this->format( $from ) ),
			$out,
			array( $this->format( $now ) ),
			$statuses,
			array( Booking::STATUS_HOLD, $this->format( $now ) )
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				WHERE product_id = %d AND id <> %d
				AND start_gmt < %s
				AND ( blocked_until_gmt > %s OR ( status IN ( ' . implode( ', ', array_fill( 0, count( $out ), '%s' ) ) . ' ) AND blocked_until_gmt <= %s ) )
				AND status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )
				AND ( status <> %s OR hold_expires_gmt > %s )',
				$args
			),
			ARRAY_A
		);

		return array_map( array( $this, 'from_row' ), array_values( array_filter( (array) $rows, 'is_array' ) ) );
	}

	/**
	 * Picked-up bookings whose end has passed, oldest end first: candidates for overdue.
	 *
	 * @param \DateTimeImmutable $now   Current time.
	 * @param int                $limit Most rows.
	 * @return Booking[]
	 */
	public function find_past_end( \DateTimeImmutable $now, int $limit = 200 ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE status = %s AND end_gmt < %s ORDER BY end_gmt ASC LIMIT %d',
				Schema::bookings_table(),
				Booking::STATUS_PICKED_UP,
				$this->format( $now ),
				max( 1, $limit )
			),
			ARRAY_A
		);
		return array_map( array( $this, 'from_row' ), array_values( array_filter( (array) $rows, 'is_array' ) ) );
	}

	/**
	 * Delete cart holds that have expired, or that never had an expiry.
	 *
	 * @param \DateTimeImmutable $now   Current time.
	 * @param int                $limit Most rows to delete in one go.
	 * @return int Rows deleted.
	 */
	public function delete_expired_holds( \DateTimeImmutable $now, int $limit = 500 ): int {
		global $wpdb;

		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE status = %s AND ( hold_expires_gmt IS NULL OR hold_expires_gmt <= %s ) LIMIT %d',
				Schema::bookings_table(),
				Booking::STATUS_HOLD,
				$this->format( $now ),
				max( 1, $limit )
			)
		);
		return (int) $deleted;
	}

	/**
	 * Delete a booking only while it is still a cart hold, so a booking that became part of an
	 * order is never removed by a cart change.
	 *
	 * @param int $id Booking ID.
	 * @return bool
	 */
	public function delete_hold( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete(
			Schema::bookings_table(),
			array(
				'id'     => $id,
				'status' => Booking::STATUS_HOLD,
			),
			array( '%d', '%s' )
		);
	}

	/**
	 * Run a callback while holding a database lock on a product's bookings, so two requests
	 * cannot both see the same free item and book it.
	 *
	 * @template T
	 * @param int           $product_id Product ID.
	 * @param callable(): T $callback   Work to do under the lock.
	 * @return T
	 * @throws \RuntimeException When the lock cannot be taken in time.
	 */
	public function with_product_lock( int $product_id, callable $callback ) {
		return $this->with_lock( 'product|' . $product_id, 10, $callback );
	}

	/**
	 * Run a callback while holding a lock on one booking, without waiting: a second request
	 * for the same booking (double click, two admins) fails at once instead of repeating work
	 * such as a refund.
	 *
	 * @template T
	 * @param int           $booking_id Booking ID.
	 * @param callable(): T $callback   Work to do under the lock.
	 * @return T
	 * @throws \RuntimeException When the booking is locked by another request.
	 */
	public function with_booking_lock( int $booking_id, callable $callback ) {
		return $this->with_lock( 'booking|' . $booking_id, 0, $callback );
	}

	/**
	 * Run a callback under a named MySQL lock.
	 *
	 * @template T
	 * @param string        $key      Lock key.
	 * @param int           $timeout  Seconds to wait for the lock.
	 * @param callable(): T $callback Work to do under the lock.
	 * @return T
	 * @throws \RuntimeException When the lock cannot be taken in time.
	 */
	private function with_lock( string $key, int $timeout, callable $callback ) {
		global $wpdb;

		// Lock names are server-wide: include the table name so sites on one server do not collide.
		$name = 'rentpilot_' . md5( Schema::bookings_table() . '|' . $key );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, $timeout ) ) ) {
			throw new \RuntimeException( 'Could not lock the bookings.' );
		}

		try {
			return $callback();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		}
	}

	/**
	 * A booking from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return Booking
	 */
	private function from_row( array $row ): Booking {
		$booking                = new Booking();
		$booking->id            = (int) $row['id'];
		$booking->product_id    = (int) $row['product_id'];
		$booking->variation_id  = (int) $row['variation_id'];
		$booking->order_id      = (int) $row['order_id'];
		$booking->order_item_id = (int) $row['order_item_id'];
		$booking->unit_id       = null === $row['unit_id'] ? null : (int) $row['unit_id'];
		$booking->qty           = (int) $row['qty'];
		$booking->status        = (string) $row['status'];
		$booking->start         = $this->parse( (string) $row['start_gmt'] );
		$booking->end           = $this->parse( (string) $row['end_gmt'] );
		$booking->blocked_until = $this->parse( (string) $row['blocked_until_gmt'] );
		$booking->hold_expires  = null === $row['hold_expires_gmt'] ? null : $this->parse( (string) $row['hold_expires_gmt'] );
		$booking->picked_up     = empty( $row['picked_up_gmt'] ) ? null : $this->parse( (string) $row['picked_up_gmt'] );
		$booking->returned      = empty( $row['returned_gmt'] ) ? null : $this->parse( (string) $row['returned_gmt'] );
		$booking->created       = $this->parse( (string) $row['created_gmt'] );
		$booking->updated       = $this->parse( (string) $row['updated_gmt'] );
		return $booking;
	}

	/**
	 * Column values of a booking.
	 *
	 * @param Booking $booking Booking.
	 * @return array<string, int|string|null>
	 */
	private function to_row( Booking $booking ): array {
		return array(
			'product_id'        => $booking->product_id,
			'variation_id'      => $booking->variation_id,
			'order_id'          => $booking->order_id,
			'order_item_id'     => $booking->order_item_id,
			'unit_id'           => $booking->unit_id,
			'qty'               => $booking->qty,
			'status'            => $booking->status,
			'start_gmt'         => $this->format( $booking->start ),
			'end_gmt'           => $this->format( $booking->end ),
			'blocked_until_gmt' => $this->format( $booking->blocked_until ),
			'hold_expires_gmt'  => null === $booking->hold_expires ? null : $this->format( $booking->hold_expires ),
			'picked_up_gmt'     => null === $booking->picked_up ? null : $this->format( $booking->picked_up ),
			'returned_gmt'      => null === $booking->returned ? null : $this->format( $booking->returned ),
			'created_gmt'       => $this->format( $booking->created ?? $this->now() ),
			'updated_gmt'       => $this->format( $booking->updated ?? $this->now() ),
		);
	}

	/**
	 * Current time, UTC.
	 *
	 * @return \DateTimeImmutable
	 */
	private function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * A UTC time as a MySQL datetime.
	 *
	 * @param \DateTimeImmutable $time Time.
	 * @return string
	 */
	private function format( \DateTimeImmutable $time ): string {
		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::DATETIME );
	}

	/**
	 * A MySQL datetime stored as UTC.
	 *
	 * @param string $value Value.
	 * @return \DateTimeImmutable
	 */
	private function parse( string $value ): \DateTimeImmutable {
		$time = \DateTimeImmutable::createFromFormat( '!' . self::DATETIME, $value, new \DateTimeZone( 'UTC' ) );
		return false === $time ? new \DateTimeImmutable( '@0' ) : $time;
	}
}
