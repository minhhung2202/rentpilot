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
	 * The rental period as one labelled row. One row, not separate pickup and return rows,
	 * because the Cart and Checkout blocks join item data rows with " / ", which reads like a
	 * date separator next to dates such as 07/12/2026.
	 *
	 * @param string $start     Start input (`Y-m-d H:i` for hourly rentals, otherwise `Y-m-d`).
	 * @param string $end       End input (the return date of date rentals).
	 * @param bool   $uses_time Whether the rental is picked by time.
	 * @return list<array{label: string, value: string}>
	 */
	public static function rows( string $start, string $end, bool $uses_time ): array {
		return array(
			array(
				'label' => __( 'Rental period', 'rentpilot' ),
				'value' => self::range( $start, $end, $uses_time ),
			),
		);
	}

	/**
	 * Pickup and return as one range, e.g. "07/12/2026, 10:30 AM – 2:30 PM". The date is not
	 * repeated when both fall on the same day; a one-day date rental shows its date once.
	 *
	 * @param string $start     Start input.
	 * @param string $end       End input.
	 * @param bool   $uses_time Whether the rental is picked by time.
	 * @return string
	 */
	public static function range( string $start, string $end, bool $uses_time ): string {
		$from = self::parse( $start, $uses_time );
		$to   = self::parse( $end, $uses_time );
		if ( null !== $from && null !== $to && $from->format( 'Y-m-d' ) === $to->format( 'Y-m-d' ) ) {
			if ( ! $uses_time ) {
				return self::format( $start, false );
			}
			$to_text = (string) wp_date( (string) get_option( 'time_format' ), $to->getTimestamp() );
		} else {
			$to_text = self::format( $end, $uses_time );
		}

		/* translators: 1: pickup date (and time), 2: return date and/or time. */
		return sprintf( _x( '%1$s – %2$s', 'rental period', 'rentpilot' ), self::format( $start, $uses_time ), $to_text );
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
		$date = self::parse( $input, $uses_time );
		if ( null === $date ) {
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
	 * A short date, or a short date and time, such as "9 Dec, 3:00 AM", for labels that must stay
	 * on one line. The input is returned as is when it cannot be read.
	 *
	 * @param string $input     Input.
	 * @param bool   $uses_time Whether the input has a time.
	 * @return string
	 */
	public static function short( string $input, bool $uses_time ): string {
		$date = self::parse( $input, $uses_time );
		if ( null === $date ) {
			return $input;
		}

		/* translators: Short date format without the year, see https://www.php.net/manual/datetime.format.php */
		$day = (string) wp_date( _x( 'j M', 'short rental date format', 'rentpilot' ), $date->getTimestamp() );
		if ( ! $uses_time ) {
			return $day;
		}
		/* translators: 1: date, 2: time. */
		return sprintf( _x( '%1$s, %2$s', 'rental date and time', 'rentpilot' ), $day, (string) wp_date( (string) get_option( 'time_format' ), $date->getTimestamp() ) );
	}

	/**
	 * Read a start or end input in the site's timezone.
	 *
	 * @param string $input     Input.
	 * @param bool   $uses_time Whether the input has a time.
	 * @return \DateTimeImmutable|null
	 */
	private static function parse( string $input, bool $uses_time ): ?\DateTimeImmutable {
		$format = $uses_time ? PeriodFactory::DATETIME_FORMAT : PeriodFactory::DATE_FORMAT;
		$date   = \DateTimeImmutable::createFromFormat( '!' . $format, $input, wp_timezone() );
		return false === $date ? null : $date;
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
