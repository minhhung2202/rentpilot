<?php
/**
 * A rental period.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * The time a customer has the item: start (inclusive) and end (exclusive), both in UTC,
 * plus the length that is billed.
 *
 * The billed length is kept apart from the clock time between start and end so that a
 * daily rental over a daylight saving change is still billed as whole days.
 */
final class RentalPeriod {

	/**
	 * Start, UTC.
	 *
	 * @var \DateTimeImmutable
	 */
	private $start;

	/**
	 * End (exclusive), UTC.
	 *
	 * @var \DateTimeImmutable
	 */
	private $end;

	/**
	 * Billed length in minutes.
	 *
	 * @var int
	 */
	private $minutes;

	/**
	 * Create a period.
	 *
	 * @param \DateTimeImmutable $start   Start.
	 * @param \DateTimeImmutable $end     End (exclusive).
	 * @param int                $minutes Billed length in minutes.
	 * @throws \InvalidArgumentException When the end is not after the start or the length is not positive.
	 */
	public function __construct( \DateTimeImmutable $start, \DateTimeImmutable $end, int $minutes ) {
		if ( $end <= $start || $minutes <= 0 ) {
			throw new \InvalidArgumentException( 'A rental period must end after it starts.' );
		}
		$utc           = new \DateTimeZone( 'UTC' );
		$this->start   = $start->setTimezone( $utc );
		$this->end     = $end->setTimezone( $utc );
		$this->minutes = $minutes;
	}

	/**
	 * Start, UTC.
	 *
	 * @return \DateTimeImmutable
	 */
	public function start(): \DateTimeImmutable {
		return $this->start;
	}

	/**
	 * End (exclusive), UTC.
	 *
	 * @return \DateTimeImmutable
	 */
	public function end(): \DateTimeImmutable {
		return $this->end;
	}

	/**
	 * Billed length in minutes.
	 *
	 * @return int
	 */
	public function minutes(): int {
		return $this->minutes;
	}

	/**
	 * Until when the item is unavailable to others: the end plus the preparation buffer.
	 *
	 * @param int $buffer_minutes Buffer after the rental, in minutes.
	 * @return \DateTimeImmutable
	 */
	public function blocked_until( int $buffer_minutes ): \DateTimeImmutable {
		return $this->end->modify( '+' . max( 0, $buffer_minutes ) . ' minutes' );
	}
}
