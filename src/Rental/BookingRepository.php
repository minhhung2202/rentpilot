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
	const FORMATS = array( '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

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

		return false !== $wpdb->update( Schema::bookings_table(), $this->to_row( $booking ), array( 'id' => $booking->id ), self::FORMATS, array( '%d' ) );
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
	 * unexpired hold, and start/blocked-until overlapping the window.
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

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				WHERE product_id = %d AND id <> %d
				AND start_gmt < %s AND blocked_until_gmt > %s
				AND ( status <> %s OR hold_expires_gmt > %s )',
				Schema::bookings_table(),
				$product_id,
				$exclude_id,
				$this->format( $to ),
				$this->format( $from ),
				Booking::STATUS_HOLD,
				$this->format( $now )
			),
			ARRAY_A
		);

		// Few rows per product and window: filter the statuses here rather than with a variable IN list.
		$rows = array_filter(
			(array) $rows,
			static function ( $row ) use ( $statuses ): bool {
				return is_array( $row ) && in_array( (string) $row['status'], $statuses, true );
			}
		);

		return array_values( array_map( array( $this, 'from_row' ), $rows ) );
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
