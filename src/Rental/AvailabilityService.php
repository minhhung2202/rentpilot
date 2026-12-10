<?php
/**
 * Rental availability.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

use RentPilot\Product\RentalSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Works out how many items of a product are free for a period.
 *
 * A request needs its items from its start until its end plus the product's buffer. Existing
 * bookings hold theirs until their own end plus buffer. Free items = units − the largest number
 * of items booked at the same moment within the requested window, so two bookings that do not
 * overlap each other only count once.
 */
final class AvailabilityService {

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Create the service.
	 *
	 * @param BookingRepository $bookings Bookings storage.
	 */
	public function __construct( BookingRepository $bookings ) {
		$this->bookings = $bookings;
	}

	/**
	 * Number of items free for the whole period, never below 0.
	 *
	 * @param int                     $product_id Product ID.
	 * @param array<string, mixed>    $settings   Rental settings of the product.
	 * @param RentalPeriod            $period     Requested period.
	 * @param \DateTimeImmutable|null $now        Current time; defaults to now.
	 * @param int                     $exclude_id Booking to leave out (when changing it), 0 for none.
	 * @return int
	 */
	public function available_units( int $product_id, array $settings, RentalPeriod $period, ?\DateTimeImmutable $now = null, int $exclude_id = 0 ): int {
		$from     = $period->start();
		$to       = $period->blocked_until( self::buffer_minutes( $settings ) );
		$now      = $now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$bookings = $this->bookings->find_blocking( $product_id, $from, $to, $now, $exclude_id );

		$free = self::units( $settings ) - self::peak_usage( self::to_intervals( $bookings, $now ), $from->getTimestamp(), $to->getTimestamp() );

		/**
		 * Filters how many items of a rental product are free for a period.
		 *
		 * @since 1.0.0
		 *
		 * @param int          $free       Free items.
		 * @param int          $product_id Product ID.
		 * @param RentalPeriod $period     Requested period.
		 * @param Booking[]    $bookings   Bookings that overlap the period.
		 */
		return max( 0, (int) apply_filters( 'rentpilot_available_units', $free, $product_id, $period, $bookings ) );
	}

	/**
	 * How many of each extra with a stock are free for the whole period, never below 0. An extra
	 * is booked once per item, so a booking of 2 items with a helmet uses 2 helmets, from its
	 * start until its end plus the buffer (or for as long as its items are out), like the items.
	 *
	 * @param int                     $product_id Product ID.
	 * @param array<string, mixed>    $settings   Rental settings of the product.
	 * @param RentalPeriod            $period     Requested period.
	 * @param array<string, int>      $stocks     Stock of each extra to check, keyed by extra key.
	 * @param \DateTimeImmutable|null $now        Current time; defaults to now.
	 * @param int                     $exclude_id Booking to leave out (when changing it), 0 for none.
	 * @return array<string, int> Free count, keyed by extra key.
	 */
	public function free_extras( int $product_id, array $settings, RentalPeriod $period, array $stocks, ?\DateTimeImmutable $now = null, int $exclude_id = 0 ): array {
		if ( array() === $stocks ) {
			return array();
		}
		$from     = $period->start();
		$to       = $period->blocked_until( self::buffer_minutes( $settings ) );
		$now      = $now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$bookings = $this->bookings->find_blocking( $product_id, $from, $to, $now, $exclude_id );

		$free = array();
		foreach ( $stocks as $key => $stock ) {
			$with_extra            = array_filter(
				$bookings,
				static function ( Booking $booking ) use ( $key ): bool {
					return in_array( (string) $key, $booking->extras, true );
				}
			);
			$free[ (string) $key ] = max( 0, (int) $stock - self::peak_usage( self::to_intervals( $with_extra, $now ), $from->getTimestamp(), $to->getTimestamp() ) );
		}
		return $free;
	}

	/**
	 * Whether a quantity is free for the whole period.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $settings   Rental settings of the product.
	 * @param RentalPeriod         $period     Requested period.
	 * @param int                  $qty        Quantity wanted.
	 * @return bool
	 */
	public function is_available( int $product_id, array $settings, RentalPeriod $period, int $qty = 1 ): bool {
		return $qty > 0 && $this->available_units( $product_id, $settings, $period ) >= $qty;
	}

	/**
	 * Whether a booking's items are not all available any more: together with the other
	 * bookings of its product (for example an earlier rental that is overdue) more items are
	 * needed at some moment of its period than the product has.
	 *
	 * @param Booking                 $booking  Booking.
	 * @param array<string, mixed>    $settings Rental settings of the product.
	 * @param \DateTimeImmutable|null $now      Current time; defaults to now.
	 * @return bool
	 */
	public function is_overbooked( Booking $booking, array $settings, ?\DateTimeImmutable $now = null ): bool {
		$now               = $now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		list( $from, $to ) = self::blocked_window( $booking );
		return $this->is_overbooked_in( $booking, $settings, $this->intervals( $booking->product_id, $from, $to, $now ) );
	}

	/**
	 * Whether more items are booked than the product has while a booking blocks its items,
	 * from blocking intervals already read (see intervals()) that cover the booking's window.
	 *
	 * @param Booking                                     $booking   Booking.
	 * @param array<string, mixed>                        $settings  Rental settings of the product.
	 * @param list<array{start: int, end: int, qty: int}> $intervals Blocking intervals of the product.
	 * @return bool
	 */
	public function is_overbooked_in( Booking $booking, array $settings, array $intervals ): bool {
		list( $from, $to ) = self::blocked_window( $booking );
		return self::peak_usage( $intervals, $from->getTimestamp(), $to->getTimestamp() ) > self::units( $settings );
	}

	/**
	 * When a booking blocks its items: from its start to its blocked-until time (or its end).
	 *
	 * @param Booking $booking Booking.
	 * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
	 */
	public static function blocked_window( Booking $booking ): array {
		return array( $booking->start, $booking->blocked_until > $booking->start ? $booking->blocked_until : $booking->end );
	}

	/**
	 * Bookings that block any part of a window, as Unix-timestamp intervals, read with one query.
	 * Used by the availability calendar, which works out many days or time slots at once.
	 *
	 * @param int                     $product_id Product ID.
	 * @param \DateTimeImmutable      $from       Window start.
	 * @param \DateTimeImmutable      $to         Window end (exclusive), buffer included.
	 * @param \DateTimeImmutable|null $now        Current time; defaults to now.
	 * @return list<array{start: int, end: int, qty: int, extras: list<string>}>
	 */
	public function intervals( int $product_id, \DateTimeImmutable $from, \DateTimeImmutable $to, ?\DateTimeImmutable $now = null ): array {
		$now = $now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		return self::to_intervals( $this->bookings->find_blocking( $product_id, $from, $to, $now ), $now );
	}

	/**
	 * Number of identical items a product has.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return int
	 */
	public static function units( array $settings ): int {
		return max( 0, (int) ( $settings['units'] ?? 1 ) );
	}

	/**
	 * Preparation buffer after each rental, in minutes.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return int
	 */
	public static function buffer_minutes( array $settings ): int {
		$buffer = $settings['rules']['buffer'] ?? null;
		return is_array( $buffer ) && isset( $buffer['value'], $buffer['unit'] ) ? max( 0, RentalSettings::to_minutes( $buffer ) ) : 0;
	}

	/**
	 * Bookings as intervals from their start until the end of their buffer, or open-ended for
	 * an item that is still out after that time.
	 *
	 * @param Booking[]          $bookings Bookings.
	 * @param \DateTimeImmutable $now      Current time.
	 * @return list<array{start: int, end: int, qty: int, extras: list<string>}>
	 */
	private static function to_intervals( array $bookings, \DateTimeImmutable $now ): array {
		$intervals = array();
		foreach ( $bookings as $booking ) {
			$intervals[] = array(
				'start'  => $booking->start->getTimestamp(),
				'end'    => $booking->blocks_until( $now ),
				'qty'    => $booking->qty,
				'extras' => $booking->extras,
			);
		}
		return $intervals;
	}

	/**
	 * Items free during a window of the calendar: the items not in use, and no more than the
	 * required extras with a stock that are not in use (each item needs one of each). Works on
	 * intervals already read (see intervals()), so it adds no query.
	 *
	 * @param int                                                            $units     Items the product has.
	 * @param array<string, int>                                             $required  Stock of the required extras that have one (see Extras::required_stocks()).
	 * @param list<array{start: int, end: int, qty: int, extras?: string[]}> $intervals Blocking intervals.
	 * @param int                                                            $from      Window start.
	 * @param int                                                            $to        Window end (exclusive).
	 * @return int
	 */
	public static function free_in( int $units, array $required, array $intervals, int $from, int $to ): int {
		$free = $units - self::peak_usage( $intervals, $from, $to );
		foreach ( $required as $key => $stock ) {
			$with_extra = array_filter(
				$intervals,
				static function ( array $interval ) use ( $key ): bool {
					return in_array( (string) $key, (array) ( $interval['extras'] ?? array() ), true );
				}
			);
			$free       = min( $free, $stock - self::peak_usage( array_values( $with_extra ), $from, $to ) );
		}
		return max( 0, $free );
	}

	/**
	 * Most items that can be rented at the same time: the product's items, or fewer when a
	 * required extra has a smaller stock.
	 *
	 * @param int                $units    Items the product has.
	 * @param array<string, int> $required Stock of the required extras that have one.
	 * @return int
	 */
	public static function capacity( int $units, array $required ): int {
		return max( 0, array() === $required ? $units : min( $units, min( $required ) ) );
	}

	/**
	 * Largest number of items in use at the same moment within a window.
	 *
	 * Intervals are half-open: one that ends exactly when another starts does not overlap it.
	 *
	 * @param list<array{start: int, end: int, qty: int}> $intervals Bookings as Unix timestamps.
	 * @param int                                         $from      Window start.
	 * @param int                                         $to        Window end (exclusive).
	 * @return int
	 */
	public static function peak_usage( array $intervals, int $from, int $to ): int {
		$events = array();
		foreach ( $intervals as $interval ) {
			$start = max( $from, $interval['start'] );
			$end   = min( $to, $interval['end'] );
			if ( $start >= $end || $interval['qty'] <= 0 ) {
				continue;
			}
			$events[] = array( $start, $interval['qty'] );
			$events[] = array( $end, -$interval['qty'] );
		}

		// By time; at the same moment, releases come before new bookings.
		usort(
			$events,
			static function ( array $a, array $b ): int {
				return array( $a[0], $a[1] ) <=> array( $b[0], $b[1] );
			}
		);

		$in_use = 0;
		$peak   = 0;
		foreach ( $events as $event ) {
			$in_use += $event[1];
			$peak    = max( $peak, $in_use );
		}
		return $peak;
	}
}
