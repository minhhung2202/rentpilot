<?php
/**
 * Store schedule settings.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Rental\StoreSchedule;

/**
 * Tests for the closed-dates parser and time check used by the settings.
 */
final class StoreSettingsTest extends TestCase {

	/**
	 * Valid dates are kept sorted without duplicates; other parts are reported.
	 */
	public function test_parse_dates(): void {
		$parsed = StoreSchedule::parse_dates( "2026-12-25\n2026-01-01, 2026-12-25\r\n\n2026-02-30 hello 2026-1-5" );
		$this->assertSame( array( '2026-01-01', '2026-12-25' ), $parsed['dates'] );
		$this->assertSame( array( '2026-02-30', 'hello', '2026-1-5' ), $parsed['invalid'] );
	}

	/**
	 * Empty text gives nothing.
	 */
	public function test_parse_empty(): void {
		$this->assertSame(
			array(
				'dates'   => array(),
				'invalid' => array(),
			),
			StoreSchedule::parse_dates( "  \n " )
		);
	}

	/**
	 * Times are H:i from 00:00 to 23:59.
	 */
	public function test_is_time(): void {
		$this->assertTrue( StoreSchedule::is_time( '08:30' ) );
		$this->assertTrue( StoreSchedule::is_time( '23:59' ) );
		$this->assertFalse( StoreSchedule::is_time( '24:00' ) );
		$this->assertFalse( StoreSchedule::is_time( '8:30' ) );
		$this->assertFalse( StoreSchedule::is_time( '' ) );
	}

	/**
	 * Weekday keys cover the whole week.
	 */
	public function test_weekdays(): void {
		$this->assertSame( range( 0, 6 ), array_values( StoreSchedule::WEEKDAYS ) );
	}
}
