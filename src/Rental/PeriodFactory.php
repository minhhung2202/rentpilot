<?php
/**
 * Builds rental periods from customer input.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the dates or times a customer picked, in the store's timezone, into a RentalPeriod.
 *
 * Hourly rentals use a start and end time. Rentals by the day, week or month use dates only and
 * count both the pickup and the return day: picked up on the 1st and returned on the 3rd is 3 days.
 */
final class PeriodFactory {

	/**
	 * Date format of date-only input.
	 */
	const DATE_FORMAT = 'Y-m-d';

	/**
	 * Date and time format of hourly input.
	 */
	const DATETIME_FORMAT = 'Y-m-d H:i';

	/**
	 * Longest period read from input, in days (about five years), whatever the product allows:
	 * longer input is refused before any work is done with it (since 1.1.0).
	 */
	const MAX_DAYS = 1830;

	/**
	 * Store timezone.
	 *
	 * @var \DateTimeZone
	 */
	private $timezone;

	/**
	 * Create a factory for a timezone.
	 *
	 * @param \DateTimeZone $timezone Store timezone.
	 */
	public function __construct( \DateTimeZone $timezone ) {
		$this->timezone = $timezone;
	}

	/**
	 * A factory using the timezone set in Settings › General.
	 *
	 * @return self
	 */
	public static function for_store(): self {
		return new self( wp_timezone() );
	}

	/**
	 * Whether rentals with these settings are picked by time (hourly) rather than by date.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return bool
	 */
	public static function uses_time( array $settings ): bool {
		return 'hour' === ( $settings['pricing']['base_unit'] ?? '' );
	}

	/**
	 * Build a period from customer input, by time or by date depending on the product. Input that
	 * is not a valid period throws an \InvalidArgumentException (see from_dates() and from_times()).
	 *
	 * @param array<string, mixed> $settings    Rental settings.
	 * @param string               $start       Start, `Y-m-d H:i` for hourly rentals, otherwise `Y-m-d`.
	 * @param string               $end         End (hourly) or return date (inclusive), same format.
	 * @param int                  $max_minutes Longest period accepted, in minutes; never more than MAX_DAYS (since 1.1.0).
	 * @return RentalPeriod
	 * @throws PeriodTooLongException When the period is longer than the limit (an \InvalidArgumentException too).
	 */
	public function from_input( array $settings, string $start, string $end, int $max_minutes = self::MAX_DAYS * 1440 ): RentalPeriod {
		$period = self::uses_time( $settings ) ? $this->from_times( $start, $end ) : $this->from_dates( $start, $end );
		if ( $period->minutes() > max( 1, min( $max_minutes, self::MAX_DAYS * 1440 ) ) ) {
			throw new PeriodTooLongException( 'The period is longer than allowed.' );
		}
		return $period;
	}

	/**
	 * A period from a pickup date to a return date, both days included.
	 *
	 * @param string $start_date Pickup date, `Y-m-d`.
	 * @param string $end_date   Return date, `Y-m-d`.
	 * @return RentalPeriod
	 * @throws \InvalidArgumentException When a date is invalid or the return is before the pickup.
	 */
	public function from_dates( string $start_date, string $end_date ): RentalPeriod {
		$start = $this->parse( '!' . self::DATE_FORMAT, $start_date );
		$last  = $this->parse( '!' . self::DATE_FORMAT, $end_date );
		if ( $last < $start ) {
			throw new \InvalidArgumentException( 'The return date is before the pickup date.' );
		}

		$days = (int) $start->diff( $last )->days + 1;
		return new RentalPeriod( $start, $last->modify( '+1 day' ), $days * 1440 );
	}

	/**
	 * A period between two local times. The billed length is the elapsed time, in whole minutes.
	 *
	 * @param string $start Start, `Y-m-d H:i`.
	 * @param string $end   End, `Y-m-d H:i`.
	 * @return RentalPeriod
	 * @throws \InvalidArgumentException When a time is invalid or the end is not after the start.
	 */
	public function from_times( string $start, string $end ): RentalPeriod {
		$from = $this->parse( '!' . self::DATETIME_FORMAT, $start );
		$to   = $this->parse( '!' . self::DATETIME_FORMAT, $end );

		$minutes = intdiv( $to->getTimestamp() - $from->getTimestamp(), 60 );
		return new RentalPeriod( $from, $to, $minutes );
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
	 * Parse a local date or time strictly: values such as 2026-02-30 are rejected, not rolled over.
	 *
	 * @param string $format Format, starting with `!`.
	 * @param string $value  Value.
	 * @return \DateTimeImmutable
	 * @throws \InvalidArgumentException When the value does not match the format.
	 */
	private function parse( string $format, string $value ): \DateTimeImmutable {
		$date = \DateTimeImmutable::createFromFormat( $format, $value, $this->timezone );
		if ( false === $date || $date->format( ltrim( $format, '!' ) ) !== $value ) {
			throw new \InvalidArgumentException( 'Invalid date or time.' );
		}
		return $date;
	}
}
