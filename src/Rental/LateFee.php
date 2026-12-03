<?php
/**
 * Late return fee.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Works out the late fee of a rental from its planned end and the actual return time.
 *
 * The grace period is a tolerance: a return up to that many minutes late costs nothing; a later
 * return is charged from the planned end. Every started hour (or day) late is charged in full.
 */
final class LateFee {

	/**
	 * Store decimals.
	 *
	 * @var int
	 */
	private $decimals;

	/**
	 * Create the calculator.
	 *
	 * @param int $decimals Store price decimals.
	 */
	public function __construct( int $decimals ) {
		$this->decimals = max( 0, $decimals );
	}

	/**
	 * Calculator with the store's decimals.
	 *
	 * @return self
	 */
	public static function for_store(): self {
		return new self( wc_get_price_decimals() );
	}

	/**
	 * Minutes between the planned end and the return, 0 for an on-time or early return.
	 *
	 * @param \DateTimeImmutable $end      Planned end.
	 * @param \DateTimeImmutable $returned Actual return.
	 * @return int
	 */
	public static function minutes_late( \DateTimeImmutable $end, \DateTimeImmutable $returned ): int {
		$seconds = $returned->getTimestamp() - $end->getTimestamp();
		return $seconds > 0 ? (int) ceil( $seconds / 60 ) : 0;
	}

	/**
	 * Whether a return at this time is late enough to be charged (and to be overdue).
	 *
	 * @param array<string, mixed> $rule Late fee rule: type, amount, grace_minutes.
	 * @param \DateTimeImmutable   $end  Planned end.
	 * @param \DateTimeImmutable   $time Return time, or now.
	 * @return bool
	 */
	public static function is_past_grace( array $rule, \DateTimeImmutable $end, \DateTimeImmutable $time ): bool {
		$late = self::minutes_late( $end, $time );
		return $late > 0 && $late > max( 0, (int) ( $rule['grace_minutes'] ?? 0 ) );
	}

	/**
	 * Number of charged units (started hours or days late), 0 when none.
	 *
	 * @param array<string, mixed> $rule     Late fee rule.
	 * @param \DateTimeImmutable   $end      Planned end.
	 * @param \DateTimeImmutable   $returned Actual return.
	 * @return int
	 */
	public static function units( array $rule, \DateTimeImmutable $end, \DateTimeImmutable $returned ): int {
		$type = (string) ( $rule['type'] ?? 'none' );
		if ( ! in_array( $type, array( 'hour', 'day' ), true ) || ! self::is_past_grace( $rule, $end, $returned ) ) {
			return 0;
		}
		$size = 'hour' === $type ? 60 : 1440;
		return (int) ceil( self::minutes_late( $end, $returned ) / $size );
	}

	/**
	 * Late fee for all items of a booking.
	 *
	 * @param array<string, mixed> $rule     Late fee rule.
	 * @param \DateTimeImmutable   $end      Planned end.
	 * @param \DateTimeImmutable   $returned Actual return.
	 * @param int                  $qty      Number of items.
	 * @return float
	 */
	public function fee( array $rule, \DateTimeImmutable $end, \DateTimeImmutable $returned, int $qty ): float {
		$amount = (float) ( $rule['amount'] ?? 0 );
		$units  = self::units( $rule, $end, $returned );
		$fee    = $amount > 0 ? round( $units * $amount * max( 1, $qty ), $this->decimals ) : 0.0;

		/**
		 * Filters the late fee of a returned rental.
		 *
		 * @since 0.1.0
		 *
		 * @param float                $fee      Late fee.
		 * @param array<string, mixed> $rule     Late fee rule: type, amount, grace_minutes.
		 * @param \DateTimeImmutable   $end      Planned end, UTC.
		 * @param \DateTimeImmutable   $returned Actual return, UTC.
		 * @param int                  $qty      Number of items.
		 */
		return max( 0.0, (float) apply_filters( 'rentpilot_late_fee', $fee, $rule, $end, $returned, $qty ) );
	}
}
