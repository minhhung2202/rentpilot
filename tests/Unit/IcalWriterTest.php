<?php
/**
 * Tests for the iCal writer.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Ical\IcalWriter;

/**
 * Calendar text: escaping, folding, all-day and timed events.
 */
final class IcalWriterTest extends TestCase {

	/**
	 * Commas, semicolons, backslashes and line breaks are escaped.
	 */
	public function test_text_is_escaped(): void {
		$this->assertSame( 'a\\, b\; c\\\\ d\\ne', IcalWriter::text( "a, b; c\\ d\ne" ) );
	}

	/**
	 * Long lines fold at 75 octets without splitting a UTF-8 character.
	 */
	public function test_long_lines_fold_on_characters(): void {
		$line   = 'SUMMARY:' . str_repeat( 'é', 60 );
		$folded = IcalWriter::fold( $line );
		$parts  = explode( "\r\n ", $folded );

		$this->assertGreaterThan( 1, count( $parts ) );
		foreach ( $parts as $index => $part ) {
			$this->assertLessThanOrEqual( 0 === $index ? 75 : 74, strlen( $part ) );
			$this->assertSame( 1, preg_match( '//u', $part ) );
		}
		$this->assertSame( $line, implode( '', $parts ) );
	}

	/**
	 * All-day events use dates; timed events use UTC times; lines end with CRLF.
	 */
	public function test_calendar_events(): void {
		$zone = new \DateTimeZone( 'Europe/London' );
		$text = IcalWriter::calendar(
			'Bike, red',
			array(
				array(
					'uid'     => 'rentpilot-booking-1@example.com',
					'start'   => new \DateTimeImmutable( '2027-01-10 00:00', $zone ),
					'end'     => new \DateTimeImmutable( '2027-01-13 00:00', $zone ),
					'all_day' => true,
					'summary' => 'Bike: booked',
					'stamp'   => new \DateTimeImmutable( '2026-12-01 10:00', new \DateTimeZone( 'UTC' ) ),
				),
				array(
					'uid'     => 'rentpilot-booking-2@example.com',
					'start'   => new \DateTimeImmutable( '2027-07-01 09:30', $zone ),
					'end'     => new \DateTimeImmutable( '2027-07-01 12:00', $zone ),
					'all_day' => false,
					'summary' => 'Bike: booked × 2',
					'stamp'   => null,
				),
			)
		);

		$this->assertStringStartsWith( "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $text );
		$this->assertStringEndsWith( "END:VCALENDAR\r\n", $text );
		$this->assertStringContainsString( "X-WR-CALNAME:Bike\\, red\r\n", $text );
		$this->assertStringContainsString( "DTSTART;VALUE=DATE:20270110\r\nDTEND;VALUE=DATE:20270113\r\n", $text );
		$this->assertStringContainsString( "DTSTAMP:20261201T100000Z\r\n", $text );
		// British summer time: 9:30 in London is 8:30 UTC.
		$this->assertStringContainsString( "DTSTART:20270701T083000Z\r\nDTEND:20270701T110000Z\r\n", $text );
		$this->assertSame( 2, substr_count( $text, 'BEGIN:VEVENT' ) );
		$this->assertStringNotContainsString( "\n\n", $text );
	}
}
