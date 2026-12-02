<?php
/**
 * Days and hours the store hands out and takes back rentals.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Closed weekdays, closed dates (holidays) and opening hours for pickups and returns.
 *
 * A rental may run through closed days; only its pickup and return must fall on open days
 * and, for hourly rentals, within opening hours. Until the store settings page exists the
 * schedule is always open; stores change it with the `rentpilot_store_schedule` filter.
 */
final class StoreSchedule {

	/**
	 * Closed weekdays, 0 (Sunday) to 6 (Saturday).
	 *
	 * @var int[]
	 */
	private $closed_weekdays;

	/**
	 * Closed dates, `Y-m-d`, as keys.
	 *
	 * @var array<string, true>
	 */
	private $closed_dates;

	/**
	 * Opening time in minutes after midnight.
	 *
	 * @var int
	 */
	private $opens;

	/**
	 * Closing time in minutes after midnight (1440 = midnight at the end of the day).
	 *
	 * @var int
	 */
	private $closes;

	/**
	 * Create a schedule.
	 *
	 * @param array<string, mixed> $schedule Keys: closed_weekdays (int[] 0–6), closed_dates (string[] Y-m-d),
	 *                                       opens and closes (`H:i`, closes may be `24:00`).
	 */
	public function __construct( array $schedule = array() ) {
		$weekdays = array_map( 'intval', (array) ( $schedule['closed_weekdays'] ?? array() ) );

		$this->closed_weekdays = array_values(
			array_filter(
				$weekdays,
				static function ( int $day ): bool {
					return $day >= 0 && $day <= 6;
				}
			)
		);
		$this->closed_dates    = array();
		foreach ( (array) ( $schedule['closed_dates'] ?? array() ) as $date ) {
			if ( is_string( $date ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				$this->closed_dates[ $date ] = true;
			}
		}

		$this->opens  = self::to_minutes( (string) ( $schedule['opens'] ?? '00:00' ), 0 );
		$this->closes = self::to_minutes( (string) ( $schedule['closes'] ?? '24:00' ), 1440 );
		if ( $this->closes <= $this->opens ) {
			$this->opens  = 0;
			$this->closes = 1440;
		}
	}

	/**
	 * The schedule that applies to a product.
	 *
	 * @param \WC_Product $product Product.
	 * @return self
	 */
	public static function for_product( \WC_Product $product ): self {
		$defaults = array(
			'closed_weekdays' => array(),
			'closed_dates'    => array(),
			'opens'           => '00:00',
			'closes'          => '24:00',
		);

		/**
		 * Filters the days and hours a store hands out and takes back rentals.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, mixed> $schedule {
		 *     @type int[]    $closed_weekdays Closed weekdays, 0 (Sunday) to 6 (Saturday).
		 *     @type string[] $closed_dates    Closed dates (holidays), `Y-m-d` in the store timezone.
		 *     @type string   $opens           Opening time, `H:i`.
		 *     @type string   $closes          Closing time, `H:i` (`24:00` for end of day).
		 * }
		 * @param \WC_Product          $product  Product.
		 */
		return new self( (array) apply_filters( 'rentpilot_store_schedule', $defaults, $product ) );
	}

	/**
	 * Whether the store is closed on a day.
	 *
	 * @param \DateTimeImmutable $local Any time on that day, in the store timezone.
	 * @return bool
	 */
	public function is_closed( \DateTimeImmutable $local ): bool {
		return in_array( (int) $local->format( 'w' ), $this->closed_weekdays, true )
			|| isset( $this->closed_dates[ $local->format( 'Y-m-d' ) ] );
	}

	/**
	 * Whether a time falls within opening hours (opening and closing time included).
	 *
	 * @param \DateTimeImmutable $local  Time in the store timezone.
	 * @param bool               $as_end Whether the time ends a rental: midnight then counts as 24:00 of the day before.
	 * @return bool
	 */
	public function is_within_hours( \DateTimeImmutable $local, bool $as_end = false ): bool {
		$minute = self::minute_of_day( $local );
		if ( $as_end && 0 === $minute ) {
			$minute = 1440;
		}
		return $minute >= $this->opens && $minute <= $this->closes;
	}

	/**
	 * Opening time in minutes after midnight.
	 *
	 * @return int
	 */
	public function opens(): int {
		return $this->opens;
	}

	/**
	 * Closing time in minutes after midnight (1440 = midnight at the end of the day).
	 *
	 * @return int
	 */
	public function closes(): int {
		return $this->closes;
	}

	/**
	 * Minutes after midnight of a local time.
	 *
	 * @param \DateTimeImmutable $local Time.
	 * @return int
	 */
	public static function minute_of_day( \DateTimeImmutable $local ): int {
		return (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
	}

	/**
	 * Closed weekdays, 0 (Sunday) to 6 (Saturday).
	 *
	 * @return int[]
	 */
	public function closed_weekdays(): array {
		return $this->closed_weekdays;
	}

	/**
	 * Closed dates, `Y-m-d`.
	 *
	 * @return string[]
	 */
	public function closed_dates(): array {
		return array_keys( $this->closed_dates );
	}

	/**
	 * Minutes after midnight of an `H:i` time.
	 *
	 * @param string $time     Time.
	 * @param int    $fallback Value used when the time is invalid.
	 * @return int
	 */
	private static function to_minutes( string $time, int $fallback ): int {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', $time, $parts ) ) {
			return $fallback;
		}
		$minutes = (int) $parts[1] * 60 + (int) $parts[2];
		return ( (int) $parts[2] < 60 && $minutes <= 1440 ) ? $minutes : $fallback;
	}
}
