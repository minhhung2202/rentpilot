<?php
/**
 * Availability calendar of a rental product.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Works out, for a range of days, which days can be picked and how many items are free,
 * and for hourly rentals which start times are free on a day.
 *
 * It only does arithmetic on bookings already loaded (see AvailabilityService::intervals()),
 * so a whole month costs one query. The quote stays the final check before booking.
 */
final class Calendar {

	/**
	 * Before the earliest pickup (lead time included).
	 */
	const PAST = 'past';

	/**
	 * After the last day a rental may start; it may still be a return day.
	 */
	const BEYOND = 'beyond';

	/**
	 * The store does not hand out or take back rentals on this day.
	 */
	const CLOSED = 'closed';

	/**
	 * No item is free.
	 */
	const BOOKED = 'booked';

	/**
	 * Some items, or some hours, are taken.
	 */
	const PARTIAL = 'partial';

	/**
	 * Every item is free.
	 */
	const AVAILABLE = 'available';

	/**
	 * Booking rules.
	 *
	 * @var BookingRules
	 */
	private $rules;

	/**
	 * Create a calendar.
	 *
	 * @param BookingRules $rules Booking rules of the product.
	 */
	public function __construct( BookingRules $rules ) {
		$this->rules = $rules;
	}

	/**
	 * Time window (UTC) whose bookings days() or slots() need for a range of days.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @param string               $from     First day, `Y-m-d`.
	 * @param string               $to       Last day, `Y-m-d`.
	 * @param int                  $step     Time slot length in minutes (hourly rentals).
	 * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
	 * @throws \InvalidArgumentException When a date is invalid.
	 */
	public function window( array $settings, string $from, string $to, int $step ): array {
		$tail = AvailabilityService::buffer_minutes( $settings );
		if ( PeriodFactory::uses_time( $settings ) ) {
			$tail += max( $this->rules->min_minutes( $settings ), $step );
		}

		return array(
			$this->day( $from ),
			$this->day( $to )->modify( '+1 day' )->modify( '+' . $tail . ' minutes' ),
		);
	}

	/**
	 * Status and free items of each day in a range.
	 *
	 * `free` is the number of items free for the whole day; for date-only rentals the buffer
	 * after the day is included, so the lowest `free` of the days of a range is what that
	 * range has free.
	 *
	 * @param array<string, mixed>                                           $settings  Rental settings.
	 * @param string                                                         $from      First day, `Y-m-d`.
	 * @param string                                                         $to        Last day, `Y-m-d`.
	 * @param list<array{start: int, end: int, qty: int, extras?: string[]}> $intervals Bookings in window().
	 * @param \DateTimeImmutable                                             $now       Current time.
	 * @param int                                                            $step      Time slot length in minutes (hourly rentals).
	 * @return array<string, array{status: string, free: int}>
	 * @throws \InvalidArgumentException When a date is invalid.
	 */
	public function days( array $settings, string $from, string $to, array $intervals, \DateTimeImmutable $now, int $step = 60 ): array {
		$hourly   = PeriodFactory::uses_time( $settings );
		$required = Extras::required_stocks( $settings );
		$units    = AvailabilityService::units( $settings );
		$capacity = AvailabilityService::capacity( $units, $required );
		$buffer   = $hourly ? 0 : AvailabilityService::buffer_minutes( $settings );
		$earliest = $this->rules->earliest_start( $settings, $now )->setTime( 0, 0 );
		$last     = $this->rules->last_start_day( $now );
		$schedule = $this->rules->schedule();

		$days = array();
		$day  = $this->day( $from );
		$end  = $this->day( $to );
		while ( $day <= $end ) {
			$next = $day->modify( '+1 day' );
			$free = AvailabilityService::free_in( $units, $required, $intervals, $day->getTimestamp(), $next->modify( '+' . $buffer . ' minutes' )->getTimestamp() );

			if ( $day < $earliest ) {
				$status = self::PAST;
			} elseif ( $schedule->is_closed( $day ) ) {
				$status = self::CLOSED;
			} elseif ( $hourly ) {
				$status = $day > $last ? self::BEYOND : $this->hourly_status( $settings, $day, $intervals, $now, $step );
			} elseif ( 0 === $free ) {
				$status = self::BOOKED;
			} elseif ( $day > $last ) {
				$status = self::BEYOND;
			} else {
				$status = $free < $capacity ? self::PARTIAL : self::AVAILABLE;
			}

			$days[ $day->format( 'Y-m-d' ) ] = array(
				'status' => $status,
				'free'   => $free,
			);
			$day                             = $next;
		}

		return $days;
	}

	/**
	 * Time slots of an hourly rental on a day, from opening time to the last start before closing.
	 *
	 * `free` is the number of items free during the slot; `can_start` tells whether a rental
	 * of the minimum length (plus buffer) may start then.
	 *
	 * @param array<string, mixed>                                           $settings  Rental settings.
	 * @param string                                                         $date      Day, `Y-m-d`.
	 * @param list<array{start: int, end: int, qty: int, extras?: string[]}> $intervals Bookings in window().
	 * @param \DateTimeImmutable                                             $now       Current time.
	 * @param int                                                            $step      Slot length in minutes.
	 * @return list<array{time: string, free: int, can_start: bool}>
	 * @throws \InvalidArgumentException When the date is invalid.
	 */
	public function slots( array $settings, string $date, array $intervals, \DateTimeImmutable $now, int $step = 60 ): array {
		return $this->day_slots( $settings, $this->day( $date ), $intervals, $now, $step );
	}

	/**
	 * Slots of a day.
	 *
	 * @param array<string, mixed>                                           $settings  Rental settings.
	 * @param \DateTimeImmutable                                             $day       Midnight of the day, store timezone.
	 * @param list<array{start: int, end: int, qty: int, extras?: string[]}> $intervals Bookings.
	 * @param \DateTimeImmutable                                             $now       Current time.
	 * @param int                                                            $step      Slot length in minutes.
	 * @return list<array{time: string, free: int, can_start: bool}>
	 */
	private function day_slots( array $settings, \DateTimeImmutable $day, array $intervals, \DateTimeImmutable $now, int $step ): array {
		$step     = max( 5, $step );
		$schedule = $this->rules->schedule();
		$required = Extras::required_stocks( $settings );
		$units    = AvailabilityService::units( $settings );
		$earliest = $this->rules->earliest_start( $settings, $now );
		$bookable = ! $schedule->is_closed( $day ) && $day <= $this->rules->last_start_day( $now );
		$needed   = ( max( $this->rules->min_minutes( $settings ), $step ) + AvailabilityService::buffer_minutes( $settings ) ) * 60;

		$slots  = array();
		$closes = $schedule->closes();
		for ( $minute = $schedule->opens(); $minute + $step <= $closes; $minute += $step ) {
			$time = $day->setTime( intdiv( $minute, 60 ), $minute % 60 );
			if ( StoreSchedule::minute_of_day( $time ) !== $minute ) {
				continue; // Skipped by a daylight saving change.
			}

			$start   = $time->getTimestamp();
			$free    = AvailabilityService::free_in( $units, $required, $intervals, $start, $start + $step * 60 );
			$slots[] = array(
				'time'      => $time->format( 'H:i' ),
				'free'      => $free,
				'can_start' => $bookable && $time >= $earliest
					&& AvailabilityService::free_in( $units, $required, $intervals, $start, $start + $needed ) > 0,
			);
		}

		return $slots;
	}

	/**
	 * Status of an open day of an hourly rental, from its slots.
	 *
	 * @param array<string, mixed>                                           $settings  Rental settings.
	 * @param \DateTimeImmutable                                             $day       Midnight of the day.
	 * @param list<array{start: int, end: int, qty: int, extras?: string[]}> $intervals Bookings.
	 * @param \DateTimeImmutable                                             $now       Current time.
	 * @param int                                                            $step      Slot length in minutes.
	 * @return string
	 */
	private function hourly_status( array $settings, \DateTimeImmutable $day, array $intervals, \DateTimeImmutable $now, int $step ): string {
		$units    = AvailabilityService::capacity( AvailabilityService::units( $settings ), Extras::required_stocks( $settings ) );
		$slots    = $this->day_slots( $settings, $day, $intervals, $now, $step );
		$earliest = $this->rules->earliest_start( $settings, $now );
		$started  = false;
		$taken    = false;

		foreach ( $slots as $slot ) {
			$started = $started || $slot['can_start'];
			$taken   = $taken || $slot['free'] < $units;
		}

		if ( $started ) {
			return $taken ? self::PARTIAL : self::AVAILABLE;
		}

		// No start left: because the day's hours are over (lead time) or because it is full.
		$last_slot = end( $slots );
		if ( false === $last_slot || $day->setTime( 0, 0 )->modify( $last_slot['time'] ) < $earliest ) {
			return self::PAST;
		}
		return self::BOOKED;
	}

	/**
	 * Midnight of a day in the store timezone.
	 *
	 * @param string $date `Y-m-d`.
	 * @return \DateTimeImmutable
	 * @throws \InvalidArgumentException When the date is invalid.
	 */
	private function day( string $date ): \DateTimeImmutable {
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $this->rules->timezone() );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			throw new \InvalidArgumentException( 'Invalid date.' );
		}
		return $day;
	}
}
