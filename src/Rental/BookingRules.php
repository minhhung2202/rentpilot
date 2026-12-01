<?php
/**
 * Checks a requested period against a product's booking rules.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

use RentPilot\Product\RentalSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Minimum and maximum length, lead time, how far ahead, and the store's days and hours.
 *
 * Stock (whether an item is free) is checked separately by AvailabilityService.
 */
final class BookingRules {

	/**
	 * Store schedule.
	 *
	 * @var StoreSchedule
	 */
	private $schedule;

	/**
	 * Store timezone.
	 *
	 * @var \DateTimeZone
	 */
	private $timezone;

	/**
	 * How many days ahead the rental may start.
	 *
	 * @var int
	 */
	private $max_days_ahead;

	/**
	 * Create the rules.
	 *
	 * @param StoreSchedule $schedule       Store schedule.
	 * @param \DateTimeZone $timezone       Store timezone.
	 * @param int           $max_days_ahead How many days ahead the rental may start.
	 */
	public function __construct( StoreSchedule $schedule, \DateTimeZone $timezone, int $max_days_ahead ) {
		$this->schedule       = $schedule;
		$this->timezone       = $timezone;
		$this->max_days_ahead = max( 1, $max_days_ahead );
	}

	/**
	 * The rules of a product, with the store timezone.
	 *
	 * @param \WC_Product $product Product.
	 * @return self
	 */
	public static function for_product( \WC_Product $product ): self {
		return new self( StoreSchedule::for_product( $product ), wp_timezone(), RentalSettings::max_days_ahead( $product ) );
	}

	/**
	 * Problems with a requested period, keyed by a short code. Empty when the period is allowed.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @param RentalPeriod         $period   Requested period.
	 * @param \DateTimeImmutable   $now      Current time.
	 * @return array<string, string>
	 */
	public function check( array $settings, RentalPeriod $period, \DateTimeImmutable $now ): array {
		$errors   = array();
		$rules    = (array) ( $settings['rules'] ?? array() );
		$hourly   = PeriodFactory::uses_time( $settings );
		$start    = $period->start()->setTimezone( $this->timezone );
		$end      = $period->end()->setTimezone( $this->timezone );
		$today    = $now->setTimezone( $this->timezone )->setTime( 0, 0 );
		$lead     = $this->minutes( $rules['lead_time'] ?? null );
		$earliest = $now->modify( '+' . $lead . ' minutes' )->setTimezone( $this->timezone );

		$min = $this->minutes( $rules['min_duration'] ?? null );
		$max = $this->minutes( $rules['max_duration'] ?? null );
		if ( $period->minutes() < $min ) {
			$errors['too_short'] = __( 'The rental period is shorter than the minimum rental length.', 'rentpilot' );
		}
		if ( $max > 0 && $period->minutes() > $max ) {
			$errors['too_long'] = __( 'The rental period is longer than the maximum rental length.', 'rentpilot' );
		}

		// Date-only rentals start at the beginning of the pickup day, so compare days, not times.
		$too_soon = $hourly ? $start < $earliest : $start < $earliest->setTime( 0, 0 );
		if ( $too_soon ) {
			$errors['too_soon'] = __( 'This start time is too soon. Please choose a later start.', 'rentpilot' );
		}
		if ( $start->setTime( 0, 0 ) > $today->modify( '+' . $this->max_days_ahead . ' days' ) ) {
			$errors['too_far'] = __( 'This start date is too far ahead.', 'rentpilot' );
		}

		// The return day of a date-only rental is its last day; the end is midnight after it.
		$return = $hourly ? $end : $end->modify( '-1 day' );
		if ( $this->schedule->is_closed( $start ) ) {
			$errors['pickup_closed'] = __( 'The store is closed on the pickup day.', 'rentpilot' );
		}
		if ( $this->schedule->is_closed( $return ) ) {
			$errors['return_closed'] = __( 'The store is closed on the return day.', 'rentpilot' );
		}
		if ( $hourly && ! $this->schedule->is_within_hours( $start ) ) {
			$errors['pickup_hours'] = __( 'The pickup time is outside opening hours.', 'rentpilot' );
		}
		if ( $hourly && ! $this->schedule->is_within_hours( $end ) ) {
			$errors['return_hours'] = __( 'The return time is outside opening hours.', 'rentpilot' );
		}

		return $errors;
	}

	/**
	 * Minutes of a stored duration setting.
	 *
	 * @param mixed $duration Duration array (value, unit) or anything else.
	 * @return int
	 */
	private function minutes( $duration ): int {
		if ( ! is_array( $duration ) || ! isset( $duration['value'], $duration['unit'] ) ) {
			return 0;
		}
		return max( 0, RentalSettings::to_minutes( $duration ) );
	}
}
