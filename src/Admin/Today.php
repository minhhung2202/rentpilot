<?php
/**
 * Today in the store's timezone.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Start and end of a day in the store's timezone, as UTC times for booking queries. Days are
 * worked out with calendar arithmetic, so days with a daylight-saving change are right.
 */
final class Today {

	/**
	 * From local midnight of a day (default today) to the next local midnight, in UTC.
	 *
	 * @param string $date Local `Y-m-d`, empty for today.
	 * @return array{from: \DateTimeImmutable, to: \DateTimeImmutable}
	 */
	public static function window( string $date = '' ): array {
		$zone  = wp_timezone();
		$start = '' === $date ? new \DateTimeImmutable( 'today', $zone ) : \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $zone );
		if ( false === $start ) {
			$start = new \DateTimeImmutable( 'today', $zone );
		}
		$utc = new \DateTimeZone( 'UTC' );
		return array(
			'from' => $start->setTimezone( $utc ),
			'to'   => $start->modify( '+1 day' )->setTimezone( $utc ),
		);
	}

	/**
	 * UTC start of a local day.
	 *
	 * @param string $date Local `Y-m-d`.
	 * @return \DateTimeImmutable
	 */
	public static function start_of( string $date ): \DateTimeImmutable {
		return self::window( $date )['from'];
	}

	/**
	 * UTC end (next midnight) of a local day.
	 *
	 * @param string $date Local `Y-m-d`.
	 * @return \DateTimeImmutable
	 */
	public static function end_of( string $date ): \DateTimeImmutable {
		return self::window( $date )['to'];
	}
}
