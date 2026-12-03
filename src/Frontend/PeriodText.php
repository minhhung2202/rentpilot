<?php
/**
 * Pickup and return as text.
 *
 * @package RentPilot
 */

namespace RentPilot\Frontend;

use RentPilot\Rental\PeriodFactory;

defined( 'ABSPATH' ) || exit;

/**
 * Formats the pickup and return of a rental with the site's date and time formats, for the
 * cart, checkout, orders and emails.
 */
final class PeriodText {

	/**
	 * "Pickup" and "Return" with their formatted values.
	 *
	 * @param string $start     Start input (`Y-m-d H:i` for hourly rentals, otherwise `Y-m-d`).
	 * @param string $end       End input (the return date of date rentals).
	 * @param bool   $uses_time Whether the rental is picked by time.
	 * @return list<array{label: string, value: string}>
	 */
	public static function rows( string $start, string $end, bool $uses_time ): array {
		return array(
			array(
				'label' => __( 'Pickup', 'rentpilot' ),
				'value' => self::format( $start, $uses_time ),
			),
			array(
				'label' => __( 'Return', 'rentpilot' ),
				'value' => self::format( $end, $uses_time ),
			),
		);
	}

	/**
	 * A date, or a date and time, in the site's formats and timezone. The input is returned as
	 * is when it cannot be read.
	 *
	 * @param string $input     Input.
	 * @param bool   $uses_time Whether the input has a time.
	 * @return string
	 */
	public static function format( string $input, bool $uses_time ): string {
		$format = $uses_time ? PeriodFactory::DATETIME_FORMAT : PeriodFactory::DATE_FORMAT;
		$date   = \DateTimeImmutable::createFromFormat( '!' . $format, $input, wp_timezone() );
		if ( false === $date ) {
			return $input;
		}

		$day = (string) wp_date( (string) get_option( 'date_format' ), $date->getTimestamp() );
		if ( ! $uses_time ) {
			return $day;
		}
		/* translators: 1: date, 2: time. */
		return sprintf( _x( '%1$s, %2$s', 'rental date and time', 'rentpilot' ), $day, (string) wp_date( (string) get_option( 'time_format' ), $date->getTimestamp() ) );
	}

	/**
	 * A moment in the site's date and time formats and timezone.
	 *
	 * @param \DateTimeInterface $time Time.
	 * @return string
	 */
	public static function date_time( \DateTimeInterface $time ): string {
		return sprintf(
			/* translators: 1: date, 2: time. */
			_x( '%1$s, %2$s', 'rental date and time', 'rentpilot' ),
			(string) wp_date( (string) get_option( 'date_format' ), $time->getTimestamp() ),
			(string) wp_date( (string) get_option( 'time_format' ), $time->getTimestamp() )
		);
	}
}
