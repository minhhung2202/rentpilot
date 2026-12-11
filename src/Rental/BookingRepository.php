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
	const FORMATS = array( '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

	/**
	 * Rows per statement or page for the bulk methods.
	 */
	const PAGE = 500;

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

		// Rows without an order (blocked dates) are never part of one.
		if ( $order_id <= 0 ) {
			return array();
		}

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id', Schema::bookings_table(), $order_id ), ARRAY_A );
		return array_map( array( $this, 'from_row' ), (array) $rows );
	}

	/**
	 * Rows of a source, such as the dates an imported calendar blocks, for one product or all.
	 *
	 * @param string $source     Source, such as `ical`.
	 * @param int    $product_id Product ID, 0 for all.
	 * @param int    $limit      Most rows.
	 * @return Booking[]
	 */
	public function find_by_source( string $source, int $product_id = 0, int $limit = 5000 ): array {
		global $wpdb;

		if ( '' === $source ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE source = %s AND ( %d = 0 OR product_id = %d ) ORDER BY product_id, start_gmt, id LIMIT %d',
				Schema::bookings_table(),
				$source,
				(int) ( $product_id > 0 ),
				$product_id,
				max( 1, $limit )
			),
			ARRAY_A
		);
		return array_map( array( $this, 'from_row' ), array_values( array_filter( (array) $rows, 'is_array' ) ) );
	}

	/**
	 * Every row of a source for one product, in ID order, read in pages so no limit cuts the
	 * list short (since 1.1.0).
	 *
	 * @param string $source     Source, such as `ical`.
	 * @param int    $product_id Product ID.
	 * @return Booking[]
	 */
	public function find_all_by_source( string $source, int $product_id ): array {
		global $wpdb;

		if ( '' === $source || $product_id <= 0 ) {
			return array();
		}
		$found = array();
		$after = 0;
		do {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE source = %s AND product_id = %d AND id > %d ORDER BY id LIMIT %d',
					Schema::bookings_table(),
					$source,
					$product_id,
					$after,
					self::PAGE
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				if ( is_array( $row ) ) {
					$booking = $this->from_row( $row );
					$found[] = $booking;
					$after   = $booking->id;
				}
			}
			$full = count( $rows ) === self::PAGE;
		} while ( $full );
		return $found;
	}

	/**
	 * Insert many bookings with a few multi-row statements. The bookings get no ID: read them
	 * again when the IDs are needed (since 1.1.0).
	 *
	 * @param Booking[] $bookings Bookings.
	 * @return int Rows inserted.
	 * @throws \RuntimeException When a statement fails; run it in transaction() to undo the rest.
	 */
	public function insert_many( array $bookings ): int {
		global $wpdb;

		$now      = $this->now();
		$inserted = 0;
		foreach ( array_chunk( $bookings, self::PAGE ) as $chunk ) {
			$columns = array();
			$tuples  = array();
			$values  = array();
			foreach ( $chunk as $booking ) {
				$booking->created = $now;
				$booking->updated = $now;
				$row              = $this->to_row( $booking );
				$columns          = array_keys( $row );
				$placeholders     = array();
				foreach ( array_values( $row ) as $index => $value ) {
					// NULL is written as a keyword: prepare() would turn null into '' or 0.
					if ( null === $value ) {
						$placeholders[] = 'NULL';
					} else {
						$placeholders[] = self::FORMATS[ $index ];
						$values[]       = $value;
					}
				}
				$tuples[] = '( ' . implode( ', ', $placeholders ) . ' )';
			}
			// The column list and the tuples hold only %i, %d, %s and NULL: every value is a placeholder.
			$sql    = 'INSERT INTO %i ( ' . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ' ) VALUES ' . implode( ', ', $tuples );
			$result = $wpdb->query( $wpdb->prepare( $sql, array_merge( array( Schema::bookings_table() ), $columns, $values ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from placeholders only, see above.
			if ( false === $result ) {
				throw new \RuntimeException( 'Could not insert the bookings.' );
			}
			$inserted += (int) $result;
		}
		return $inserted;
	}

	/**
	 * Delete many bookings by ID, a page of IDs per statement (since 1.1.0).
	 *
	 * @param int[] $ids Booking IDs.
	 * @return int Rows deleted.
	 * @throws \RuntimeException When a statement fails; run it in transaction() to undo the rest.
	 */
	public function delete_many( array $ids ): int {
		global $wpdb;

		$ids     = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$deleted = 0;
		foreach ( array_chunk( $ids, self::PAGE ) as $chunk ) {
			$result = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE id IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
					array_merge( array( Schema::bookings_table() ), $chunk )
				)
			);
			if ( false === $result ) {
				throw new \RuntimeException( 'Could not delete the bookings.' );
			}
			$deleted += (int) $result;
		}
		return $deleted;
	}

	/**
	 * Run a callback in a database transaction: committed when it returns, rolled back when it
	 * throws. Tables whose engine has no transactions write each statement at once (since 1.1.0).
	 *
	 * @template T
	 * @param callable(): T $callback Work to do.
	 * @return T
	 * @throws \Throwable What the callback threw, after the rollback.
	 */
	public function transaction( callable $callback ) {
		global $wpdb;

		$wpdb->query( 'START TRANSACTION' );
		try {
			$result = $callback();
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
		$wpdb->query( 'COMMIT' );
		return $result;
	}

	/**
	 * Cart holds of one shopper: holds whose source is `cart` and whose source UID is the owner key
	 * HoldService wrote, expired or not (since 1.1.0).
	 *
	 * @param string $source Source of cart holds.
	 * @param string $owner  Owner key.
	 * @return Booking[]
	 */
	public function find_cart_holds( string $source, string $owner ): array {
		global $wpdb;

		if ( '' === $source || '' === $owner ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE source = %s AND source_uid = %s AND status = %s ORDER BY id LIMIT %d',
				Schema::bookings_table(),
				$source,
				$owner,
				Booking::STATUS_HOLD,
				self::PAGE
			),
			ARRAY_A
		);
		return array_map( array( $this, 'from_row' ), array_values( array_filter( (array) $rows, 'is_array' ) ) );
	}

	/**
	 * Delete the rows of a source, for one product or all.
	 *
	 * @param string $source     Source, such as `ical`.
	 * @param int    $product_id Product ID, 0 for all.
	 * @return int Rows deleted.
	 */
	public function delete_by_source( string $source, int $product_id = 0 ): int {
		global $wpdb;

		if ( '' === $source ) {
			return 0;
		}
		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE source = %s AND ( %d = 0 OR product_id = %d )',
				Schema::bookings_table(),
				$source,
				(int) ( $product_id > 0 ),
				$product_id
			)
		);
	}

	/**
	 * IDs of the orders that have reserved (not yet picked up) bookings, in ascending order.
	 *
	 * @param int $after_id Only orders with a higher ID, for paging.
	 * @param int $limit    Most IDs to return.
	 * @return int[]
	 */
	public function reserved_order_ids( int $after_id, int $limit ): array {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT order_id FROM %i WHERE status = %s AND order_id > %d ORDER BY order_id LIMIT %d',
				Schema::bookings_table(),
				Booking::STATUS_RESERVED,
				max( 0, $after_id ),
				max( 1, $limit )
			)
		);
		return array_map( 'intval', (array) $ids );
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
	 * Bookings for the admin list: never cart holds. Filters are combined with AND.
	 *
	 * Query keys: statuses (string[], empty for all but hold), product_id (int, 0 for all),
	 * order_ids (int[] or null for all), start_from / start_to (UTC times, from inclusive, to
	 * exclusive), end_from / end_to (UTC times, from exclusive, to inclusive: a rental booked by
	 * the day ends at the next midnight, so "ends on a day" means after its first instant and up
	 * to midnight), orderby (start, end, order or id), order (ASC or DESC), limit and offset, and
	 * total (int): the number of matching rows when the caller already knows it (such as the sum of
	 * status_counts() for an unfiltered list), so they are not counted again.
	 *
	 * @param array<string, mixed> $query Query.
	 * @return array{items: Booking[], total: int}
	 */
	public function search( array $query ): array {
		global $wpdb;

		$asked    = array_values( array_filter( array_map( 'strval', (array) ( $query['statuses'] ?? array() ) ) ) );
		$statuses = array_values( array_diff( $asked, array( Booking::STATUS_HOLD ) ) );
		$ids      = null;
		if ( array() !== $asked && array() === $statuses ) {
			// Only cart holds were asked for: the list never shows them.
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		if ( isset( $query['order_ids'] ) && is_array( $query['order_ids'] ) ) {
			$ids = array_values( array_filter( array_map( 'intval', $query['order_ids'] ) ) );
			if ( array() === $ids ) {
				return array(
					'items' => array(),
					'total' => 0,
				);
			}
		}
		$product_id = (int) ( $query['product_id'] ?? 0 );

		// Only the filters in use go into the statement, so MySQL can count from a status index
		// alone and pick the index of the filters that are set. Every clause is a fixed string from
		// this method with placeholders for its values; a status list never holds `hold`, so
		// `status <> 'hold'` is only needed without one.
		if ( array() !== $statuses ) {
			$where = array( 'status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )' );
			$args  = $statuses;
		} else {
			$where = array( 'status <> %s' );
			$args  = array( Booking::STATUS_HOLD );
		}
		if ( $product_id > 0 ) {
			$where[] = 'product_id = %d';
			$args[]  = $product_id;
		}
		if ( null !== $ids ) {
			$where[] = 'order_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )';
			$args    = array_merge( $args, $ids );
		}
		$times = array(
			'start_from' => 'start_gmt >= %s',
			'start_to'   => 'start_gmt < %s',
			'end_from'   => 'end_gmt > %s',
			'end_to'     => 'end_gmt <= %s',
		);
		foreach ( $times as $key => $clause ) {
			if ( isset( $query[ $key ] ) && $query[ $key ] instanceof \DateTimeImmutable ) {
				$where[] = $clause;
				$args[]  = $this->format( $query[ $key ] );
			}
		}
		$where = implode( ' AND ', $where );

		$columns = array(
			'start' => 'start_gmt',
			'end'   => 'end_gmt',
			'order' => 'order_id',
			'id'    => 'id',
		);
		$orderby = $columns[ (string) ( $query['orderby'] ?? 'start' ) ] ?? 'start_gmt';
		$desc    = 'DESC' === strtoupper( (string) ( $query['order'] ?? 'ASC' ) );
		$limit   = max( 1, min( 100, (int) ( $query['limit'] ?? 20 ) ) );
		$offset  = max( 0, (int) ( $query['offset'] ?? 0 ) );
		$table   = Schema::bookings_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds only the fixed clauses above; every value is a placeholder.
		$total = isset( $query['total'] ) && is_int( $query['total'] )
			? max( 0, $query['total'] )
			: (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", array_merge( array( $table ), $args ) ) );

		// The sort column is an identifier placeholder (%i) from the allow-list above; each
		// direction has its own fixed clause.
		$sort = $desc ? 'ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d' : 'ORDER BY %i ASC, id ASC LIMIT %d OFFSET %d';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} {$sort}", array_merge( array( $table ), $args, array( $orderby, $limit, $offset ) ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'items' => array_map( array( $this, 'from_row' ), array_values( array_filter( (array) $rows, 'is_array' ) ) ),
			'total' => $total,
		);
	}

	/**
	 * Bookings that block items at any time in a window, for every product (or one): the same
	 * rule as find_blocking(), without cart holds. Ordered by product and start.
	 *
	 * @param \DateTimeImmutable $from       Window start.
	 * @param \DateTimeImmutable $to         Window end (exclusive).
	 * @param \DateTimeImmutable $now        Current time.
	 * @param int                $product_id Product, 0 for all.
	 * @param int                $limit      Most rows.
	 * @return Booking[]
	 */
	public function in_window( \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now, int $product_id = 0, int $limit = 2000 ): array {
		global $wpdb;

		$statuses = array_values( array_diff( Booking::blocking_statuses(), array( Booking::STATUS_HOLD ) ) );
		if ( array() === $statuses ) {
			return array();
		}
		$out   = array_values( array_intersect( Booking::out_statuses(), $statuses ) );
		$table = Schema::bookings_table();
		$limit = max( 1, $limit );

		if ( $product_id > 0 && array() !== $out ) {
			// One product: two disjoint branches (instead of OR) let each part use the product
			// index. The second branch: items still out after their time block until they are back.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE product_id = %d AND start_gmt < %s AND blocked_until_gmt > %s
					AND status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )
					UNION ALL
					SELECT * FROM %i WHERE product_id = %d AND start_gmt < %s AND blocked_until_gmt <= %s AND blocked_until_gmt <= %s
					AND status IN ( ' . implode( ', ', array_fill( 0, count( $out ), '%s' ) ) . ' )
					ORDER BY product_id, start_gmt, id LIMIT %d',
					array_merge(
						array( $table, $product_id, $this->format( $to ), $this->format( $from ) ),
						$statuses,
						array( $table, $product_id, $this->format( $to ), $this->format( $from ), $this->format( $now ) ),
						$out,
						array( $limit )
					)
				),
				ARRAY_A
			);
		} elseif ( array() !== $out ) {
			// All products: the same two disjoint branches. The first is served by blocked_start
			// (rows still blocked after the window start), the second by status_end (items still
			// out), so neither reads the whole history before the window.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE blocked_until_gmt > %s AND start_gmt < %s
					AND status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )
					UNION ALL
					SELECT * FROM %i WHERE status IN ( ' . implode( ', ', array_fill( 0, count( $out ), '%s' ) ) . ' )
					AND blocked_until_gmt <= %s AND blocked_until_gmt <= %s AND start_gmt < %s
					ORDER BY product_id, start_gmt, id LIMIT %d',
					array_merge(
						array( $table, $this->format( $from ), $this->format( $to ) ),
						$statuses,
						array( $table ),
						$out,
						array( $this->format( $from ), $this->format( $now ), $this->format( $to ), $limit )
					)
				),
				ARRAY_A
			);
		} else {
			// No status stays blocked after its time (a filter changed them): one branch only.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE ( %d = 0 OR product_id = %d ) AND blocked_until_gmt > %s AND start_gmt < %s
					AND status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )
					ORDER BY product_id, start_gmt, id LIMIT %d',
					array_merge(
						array( $table, (int) ( $product_id > 0 ), $product_id, $this->format( $from ), $this->format( $to ) ),
						$statuses,
						array( $limit )
					)
				),
				ARRAY_A
			);
		}

		return array_map( array( $this, 'from_row' ), array_values( array_filter( (array) $rows, 'is_array' ) ) );
	}

	/**
	 * Number of bookings in each status, without cart holds.
	 *
	 * @return array<string, int>
	 */
	public function status_counts(): array {
		global $wpdb;

		$rows   = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i WHERE status <> %s GROUP BY status', Schema::bookings_table(), Booking::STATUS_HOLD ),
			ARRAY_A
		);
		$counts = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$counts[ (string) $row['status'] ] = (int) $row['total'];
			}
		}
		return $counts;
	}

	/**
	 * Counts for the "today" summary: rentals to hand out (reserved, starting in the window),
	 * to collect (out, ending in the window; a day rental ends at the next midnight, so the end
	 * may equal the window end) and overdue. Missed pickups depend on the order status: see
	 * MissedPickups::by_order().
	 *
	 * @param \DateTimeImmutable $from Window start (today's local midnight, UTC).
	 * @param \DateTimeImmutable $to   Window end (next local midnight, UTC).
	 * @return array{handout: int, collect: int, overdue: int}
	 */
	public function today_counts( \DateTimeImmutable $from, \DateTimeImmutable $to ): array {
		global $wpdb;

		$from = $this->format( $from );
		$to   = $this->format( $to );
		// Three indexed counts (status_start, status_end) instead of one scan of the table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT
					( SELECT COUNT(*) FROM %i WHERE status = %s AND start_gmt >= %s AND start_gmt < %s ) AS handout,
					( SELECT COUNT(*) FROM %i WHERE status IN ( %s, %s ) AND end_gmt > %s AND end_gmt <= %s ) AS collect,
					( SELECT COUNT(*) FROM %i WHERE status = %s ) AS overdue',
				Schema::bookings_table(),
				Booking::STATUS_RESERVED,
				$from,
				$to,
				Schema::bookings_table(),
				Booking::STATUS_PICKED_UP,
				Booking::STATUS_OVERDUE,
				$from,
				$to,
				Schema::bookings_table(),
				Booking::STATUS_OVERDUE
			),
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : array();
		return array(
			'handout' => (int) ( $row['handout'] ?? 0 ),
			'collect' => (int) ( $row['collect'] ?? 0 ),
			'overdue' => (int) ( $row['overdue'] ?? 0 ),
		);
	}

	/**
	 * Reserved bookings whose rental has ended (no pickup recorded), counted by order.
	 *
	 * @param \DateTimeImmutable $now Current time.
	 * @return array<int, int> Order ID => bookings.
	 */
	public function ended_reserved_by_order( \DateTimeImmutable $now ): array {
		global $wpdb;

		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT order_id, COUNT(*) AS bookings FROM %i WHERE status = %s AND end_gmt <= %s AND order_id > 0 GROUP BY order_id',
				Schema::bookings_table(),
				Booking::STATUS_RESERVED,
				$this->format( $now )
			),
			ARRAY_A
		);
		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['order_id'] ] = (int) $row['bookings'];
		}
		return $counts;
	}

	/**
	 * Products that have an item still out after its blocked-until time (it may collide with
	 * later rentals).
	 *
	 * @param \DateTimeImmutable $now Current time.
	 * @return int[]
	 */
	public function products_with_late_items( \DateTimeImmutable $now ): array {
		global $wpdb;

		$out = Booking::out_statuses();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT product_id FROM %i WHERE status IN ( ' . implode( ', ', array_fill( 0, count( $out ), '%s' ) ) . ' ) AND blocked_until_gmt <= %s',
				array_merge( array( Schema::bookings_table() ), $out, array( $this->format( $now ) ) )
			)
		);
		return array_map( 'intval', (array) $ids );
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
	 * Run a callback while holding a lock on the cart holds of one shopper (see
	 * find_cart_holds()), waiting up to 10 seconds. Take it before a product lock, never inside
	 * one, so two locks are always taken in the same order (since 1.1.0).
	 *
	 * @template T
	 * @param string        $owner    Owner key of the holds.
	 * @param callable(): T $callback Work to do under the lock.
	 * @return T
	 * @throws \RuntimeException When the lock cannot be taken in time.
	 */
	public function with_owner_lock( string $owner, callable $callback ) {
		return $this->with_lock( 'owner|' . $owner, 10, $callback );
	}

	/**
	 * Run a callback while holding a lock on one order's rentals, waiting up to 10 seconds.
	 *
	 * @template T
	 * @param int           $order_id Order ID.
	 * @param callable(): T $callback Work to do under the lock.
	 * @return T
	 * @throws \RuntimeException When the lock cannot be taken in time.
	 */
	public function with_order_lock( int $order_id, callable $callback ) {
		return $this->with_lock( 'order|' . $order_id, 10, $callback );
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
		$booking->extras        = self::extras( $row['extras'] ?? null );
		$booking->source        = (string) ( $row['source'] ?? '' );
		$booking->source_uid    = (string) ( $row['source_uid'] ?? '' );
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
			'extras'            => array() === $booking->extras ? null : (string) wp_json_encode( $booking->extras ),
			'source'            => $booking->source,
			'source_uid'        => $booking->source_uid,
		);
	}

	/**
	 * Extra keys stored in a row: a JSON list, or null for none.
	 *
	 * @param mixed $value Column value.
	 * @return list<string>
	 */
	private static function extras( $value ): array {
		if ( ! is_string( $value ) || '' === $value ) {
			return array();
		}
		return Extras::keys( json_decode( $value, true ) );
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
