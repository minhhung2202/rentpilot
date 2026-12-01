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
		$units  = max( 0, (int) ( $settings['units'] ?? 1 ) );
		$buffer = $settings['rules']['buffer'] ?? null;
		$buffer = is_array( $buffer ) && isset( $buffer['value'], $buffer['unit'] ) ? RentalSettings::to_minutes( $buffer ) : 0;

		$from     = $period->start();
		$to       = $period->blocked_until( $buffer );
		$now      = $now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$bookings = $this->bookings->find_blocking( $product_id, $from, $to, $now, $exclude_id );

		$intervals = array();
		foreach ( $bookings as $booking ) {
			$intervals[] = array(
				'start' => $booking->start->getTimestamp(),
				'end'   => $booking->blocked_until->getTimestamp(),
				'qty'   => $booking->qty,
			);
		}

		$free = $units - self::peak_usage( $intervals, $from->getTimestamp(), $to->getTimestamp() );

		/**
		 * Filters how many items of a rental product are free for a period.
		 *
		 * @since 0.1.0
		 *
		 * @param int          $free       Free items.
		 * @param int          $product_id Product ID.
		 * @param RentalPeriod $period     Requested period.
		 * @param Booking[]    $bookings   Bookings that overlap the period.
		 */
		return max( 0, (int) apply_filters( 'rentpilot_available_units', $free, $product_id, $period, $bookings ) );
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
