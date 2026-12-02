<?php
/**
 * Validation of REST arguments.
 *
 * @package RentPilot
 */

namespace RentPilot\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Format checks for dates and times sent to the booking routes. Whether a date really
 * exists (no 30 February) is checked again where it is parsed.
 */
final class Args {

	/**
	 * Whether a value is a `Y-m-d` date.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_date( $value ): bool {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
			return false;
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Whether a value is a `Y-m-d` date or a `Y-m-d H:i` date and time.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_date_or_datetime( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?: ([01]\d|2[0-3]):([0-5]\d))?$/', $value, $parts ) ) {
			return false;
		}
		return self::is_date( $parts[1] );
	}

	/**
	 * Number of days from one `Y-m-d` date to another, both included; 0 when the range is invalid.
	 *
	 * @param string $from First day.
	 * @param string $to   Last day.
	 * @return int
	 */
	public static function days_in_range( string $from, string $to ): int {
		if ( ! self::is_date( $from ) || ! self::is_date( $to ) || $to < $from ) {
			return 0;
		}
		$utc = new \DateTimeZone( 'UTC' );
		return (int) ( new \DateTimeImmutable( $from, $utc ) )->diff( new \DateTimeImmutable( $to, $utc ) )->days + 1;
	}
}
