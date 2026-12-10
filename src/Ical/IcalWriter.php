<?php
/**
 * Calendar text in the iCalendar format (RFC 5545).
 *
 * @package RentPilot
 */

namespace RentPilot\Ical;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a calendar of events as iCalendar text: CRLF line ends, escaped text and lines folded
 * at 75 octets, as RFC 5545 asks.
 */
final class IcalWriter {

	/**
	 * Longest line, in octets, before it is folded.
	 */
	const LINE_OCTETS = 75;

	/**
	 * A calendar.
	 *
	 * Each event: uid (string), start and end (\DateTimeImmutable; end exclusive), all_day (bool:
	 * the dates of start and end are written as they are, in their own time zone), summary (string),
	 * stamp (\DateTimeImmutable, when the event last changed).
	 *
	 * @param string                     $name    Calendar name.
	 * @param list<array<string, mixed>> $events Events.
	 * @return string
	 */
	public static function calendar( string $name, array $events ): string {
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//RentPilot//RentPilot ' . ( defined( 'RENTPILOT_VERSION' ) ? RENTPILOT_VERSION : '' ) . '//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . self::text( $name ),
		);

		foreach ( $events as $event ) {
			$start = $event['start'];
			$end   = $event['end'];
			if ( ! $start instanceof \DateTimeImmutable || ! $end instanceof \DateTimeImmutable ) {
				continue;
			}
			$stamp   = $event['stamp'] instanceof \DateTimeImmutable ? $event['stamp'] : $start;
			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:' . self::text( (string) $event['uid'] );
			$lines[] = 'DTSTAMP:' . self::utc( $stamp );
			if ( ! empty( $event['all_day'] ) ) {
				$lines[] = 'DTSTART;VALUE=DATE:' . $start->format( 'Ymd' );
				$lines[] = 'DTEND;VALUE=DATE:' . $end->format( 'Ymd' );
			} else {
				$lines[] = 'DTSTART:' . self::utc( $start );
				$lines[] = 'DTEND:' . self::utc( $end );
			}
			$lines[] = 'SUMMARY:' . self::text( (string) $event['summary'] );
			$lines[] = 'TRANSP:OPAQUE';
			$lines[] = 'STATUS:CONFIRMED';
			$lines[] = 'END:VEVENT';
		}
		$lines[] = 'END:VCALENDAR';

		return implode( "\r\n", array_map( array( self::class, 'fold' ), $lines ) ) . "\r\n";
	}

	/**
	 * A time in UTC, in the iCalendar form.
	 *
	 * @param \DateTimeImmutable $time Time.
	 * @return string
	 */
	public static function utc( \DateTimeImmutable $time ): string {
		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
	}

	/**
	 * Escape a text value: backslash, semicolon, comma and line breaks.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function text( string $value ): string {
		$value = str_replace( array( '\\', ';', ',' ), array( '\\\\', '\\;', '\\,' ), $value );
		return str_replace( array( "\r\n", "\r", "\n" ), '\\n', $value );
	}

	/**
	 * Fold a line longer than 75 octets: CRLF and a space before each part after the first,
	 * never inside a UTF-8 character.
	 *
	 * @param string $line Line.
	 * @return string
	 */
	public static function fold( string $line ): string {
		if ( strlen( $line ) <= self::LINE_OCTETS ) {
			return $line;
		}
		$parts = array();
		$part  = '';
		$limit = self::LINE_OCTETS;
		$chars = preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY );
		// Not valid UTF-8: fold by octets.
		$chars = false === $chars ? str_split( $line ) : $chars;
		foreach ( $chars as $char ) {
			$char = (string) $char;
			if ( strlen( $part ) + strlen( $char ) > $limit ) {
				$parts[] = $part;
				$part    = '';
				// Later parts start with a space, which counts toward their 75 octets.
				$limit = self::LINE_OCTETS - 1;
			}
			$part .= $char;
		}
		$parts[] = $part;
		return implode( "\r\n ", $parts );
	}
}
