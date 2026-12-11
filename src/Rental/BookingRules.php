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
	 * Store timezone.
	 *
	 * @return \DateTimeZone
	 */
	public function timezone(): \DateTimeZone {
		return $this->timezone;
	}

	/**
	 * Store schedule.
	 *
	 * @return StoreSchedule
	 */
	public function schedule(): StoreSchedule {
		return $this->schedule;
	}

	/**
	 * Earliest moment a rental may start (now plus the lead time), in the store timezone.
	 * Date-only rentals may start on that day.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @param \DateTimeImmutable   $now      Current time.
	 * @return \DateTimeImmutable
	 */
	public function earliest_start( array $settings, \DateTimeImmutable $now ): \DateTimeImmutable {
		$lead = $this->minutes( $settings['rules']['lead_time'] ?? null );
		return $now->modify( '+' . $lead . ' minutes' )->setTimezone( $this->timezone );
	}

	/**
	 * Last day a rental may start, midnight in the store timezone.
	 *
	 * @param \DateTimeImmutable $now Current time.
	 * @return \DateTimeImmutable
	 */
	public function last_start_day( \DateTimeImmutable $now ): \DateTimeImmutable {
		return $now->setTimezone( $this->timezone )->setTime( 0, 0 )->modify( '+' . $this->max_days_ahead . ' days' );
	}

	/**
	 * Longest allowed rental in minutes: the maximum length, or the booking window when there is none.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return int
	 */
	public function max_minutes( array $settings ): int {
		$max = $this->minutes( $settings['rules']['max_duration'] ?? null );
		return $max > 0 ? $max : $this->max_days_ahead * 1440;
	}

	/**
	 * Longest period worth reading from a request, in minutes: the booking window plus the longest
	 * allowed rental, and never more than PeriodFactory::MAX_DAYS. Anything longer can never be
	 * booked, so it is refused before it is checked or priced (since 1.1.0).
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return int
	 */
	public function input_max_minutes( array $settings ): int {
		return min( PeriodFactory::MAX_DAYS * 1440, ( $this->max_days_ahead + 1 ) * 1440 + $this->max_minutes( $settings ) );
	}

	/**
	 * Longest rental the merchant set, in minutes; 0 when none was set (then only the booking
	 * window limits it).
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return int
	 */
	public function set_max_minutes( array $settings ): int {
		return $this->minutes( $settings['rules']['max_duration'] ?? null );
	}

	/**
	 * Shortest allowed rental in minutes.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return int
	 */
	public function min_minutes( array $settings ): int {
		return $this->minutes( $settings['rules']['min_duration'] ?? null );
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
		$hourly   = PeriodFactory::uses_time( $settings );
		$start    = $period->start()->setTimezone( $this->timezone );
		$end      = $period->end()->setTimezone( $this->timezone );
		$earliest = $this->earliest_start( $settings, $now );

		if ( $period->minutes() < $this->min_minutes( $settings ) ) {
			$errors['too_short'] = __( 'The rental period is shorter than the minimum rental length.', 'rentpilot' );
		}
		if ( $period->minutes() > $this->max_minutes( $settings ) ) {
			$errors['too_long'] = self::too_long_message();
		}

		// Date-only rentals start at the beginning of the pickup day, so compare days, not times.
		$too_soon = $hourly ? $start < $earliest : $start < $earliest->setTime( 0, 0 );
		if ( $too_soon ) {
			$errors['too_soon'] = __( 'This start time is too soon. Please choose a later start.', 'rentpilot' );
		}
		if ( $start->setTime( 0, 0 ) > $this->last_start_day( $now ) ) {
			$errors['too_far'] = __( 'This start date is too far ahead.', 'rentpilot' );
		}

		// The end is exclusive: a date-only rental ends at midnight after its return day, and an
		// hourly rental ending at midnight is returned on the day before, at closing time 24:00.
		$return = $end->modify( $hourly ? '-1 minute' : '-1 day' );
		if ( $this->schedule->is_closed( $start ) ) {
			$errors['pickup_closed'] = __( 'The store is closed on the pickup day.', 'rentpilot' );
		}
		if ( $this->schedule->is_closed( $return ) ) {
			$errors['return_closed'] = __( 'The store is closed on the return day.', 'rentpilot' );
		}
		if ( $hourly && ! $this->schedule->is_within_hours( $start ) ) {
			$errors['pickup_hours'] = __( 'The pickup time is outside opening hours.', 'rentpilot' );
		}
		if ( $hourly && ! $this->schedule->is_within_hours( $end, true ) ) {
			$errors['return_hours'] = __( 'The return time is outside opening hours.', 'rentpilot' );
		}

		return $errors;
	}

	/**
	 * Message for a period longer than the maximum rental length.
	 *
	 * @since 1.1.0
	 *
	 * @return string
	 */
	public static function too_long_message(): string {
		return __( 'The rental period is longer than the maximum rental length.', 'rentpilot' );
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
