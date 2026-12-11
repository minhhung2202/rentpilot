<?php
/**
 * Building rental periods from customer input.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Rental\PeriodFactory;
use RentPilot\Rental\PeriodTooLongException;

/**
 * Tests for PeriodFactory and RentalPeriod.
 */
final class PeriodFactoryTest extends TestCase {

	/**
	 * Factory in a timezone.
	 *
	 * @param string $timezone Timezone name.
	 * @return PeriodFactory
	 */
	private function factory( string $timezone = 'Asia/Ho_Chi_Minh' ): PeriodFactory {
		return new PeriodFactory( new \DateTimeZone( $timezone ) );
	}

	/**
	 * Pickup and return day both count.
	 */
	public function test_dates_count_both_days(): void {
		$period = $this->factory()->from_dates( '2026-12-01', '2026-12-03' );
		$this->assertSame( 3 * 1440, $period->minutes() );

		$same_day = $this->factory()->from_dates( '2026-12-01', '2026-12-01' );
		$this->assertSame( 1440, $same_day->minutes() );
	}

	/**
	 * Local midnight is stored as UTC; the end is midnight after the return day.
	 */
	public function test_dates_are_stored_in_utc(): void {
		$period = $this->factory()->from_dates( '2026-12-01', '2026-12-03' );
		$this->assertSame( '2026-11-30 17:00', $period->start()->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-12-03 17:00', $period->end()->format( 'Y-m-d H:i' ) );
		$this->assertSame( 'UTC', $period->start()->getTimezone()->getName() );
	}

	/**
	 * A day with a daylight saving change is still billed as one day.
	 */
	public function test_daylight_saving_day_is_one_day(): void {
		$period = $this->factory( 'Europe/London' )->from_dates( '2026-03-29', '2026-03-29' );
		$this->assertSame( 1440, $period->minutes() );
		$this->assertSame( 23 * 3600, $period->end()->getTimestamp() - $period->start()->getTimestamp() );
	}

	/**
	 * Hourly periods bill the elapsed minutes.
	 */
	public function test_times(): void {
		$period = $this->factory()->from_times( '2026-12-01 10:00', '2026-12-01 12:30' );
		$this->assertSame( 150, $period->minutes() );
		$this->assertSame( '2026-12-01 03:00', $period->start()->format( 'Y-m-d H:i' ) );
	}

	/**
	 * The product's base unit decides between dates and times.
	 */
	public function test_from_input_follows_base_unit(): void {
		$hourly = array( 'pricing' => array( 'base_unit' => 'hour' ) );
		$daily  = array( 'pricing' => array( 'base_unit' => 'day' ) );

		$this->assertTrue( PeriodFactory::uses_time( $hourly ) );
		$this->assertFalse( PeriodFactory::uses_time( $daily ) );
		$this->assertSame( 120, $this->factory()->from_input( $hourly, '2026-12-01 08:00', '2026-12-01 10:00' )->minutes() );
		$this->assertSame( 2880, $this->factory()->from_input( $daily, '2026-12-01', '2026-12-02' )->minutes() );
	}

	/**
	 * Buffer extends the blocked time after the end.
	 */
	public function test_blocked_until_adds_buffer(): void {
		$period = $this->factory( 'UTC' )->from_times( '2026-12-01 10:00', '2026-12-01 12:00' );
		$this->assertSame( '2026-12-01 14:00', $period->blocked_until( 120 )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-12-01 12:00', $period->blocked_until( -5 )->format( 'Y-m-d H:i' ) );
	}

	/**
	 * Invalid input.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function invalid_input(): array {
		return array(
			'impossible date'          => array( 'dates', '2026-02-30', '2026-03-01' ),
			'wrong format'             => array( 'dates', '01/12/2026', '2026-12-02' ),
			'return before pickup'     => array( 'dates', '2026-12-03', '2026-12-01' ),
			'end equals start'         => array( 'times', '2026-12-01 10:00', '2026-12-01 10:00' ),
			'end before start'         => array( 'times', '2026-12-01 10:00', '2026-12-01 09:00' ),
			'date instead of datetime' => array( 'times', '2026-12-01', '2026-12-02' ),
		);
	}

	/**
	 * Invalid input throws.
	 *
	 * @param string $kind  dates or times.
	 * @param string $start Start.
	 * @param string $end   End.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_input' )]
	public function test_invalid_input_throws( string $kind, string $start, string $end ): void {
		$this->expectException( \InvalidArgumentException::class );
		if ( 'dates' === $kind ) {
			$this->factory()->from_dates( $start, $end );
		} else {
			$this->factory()->from_times( $start, $end );
		}
	}

	/**
	 * A period longer than the limit is refused; without a limit, the five-year ceiling applies.
	 */
	public function test_too_long_input_throws(): void {
		$factory  = new PeriodFactory( new \DateTimeZone( 'UTC' ) );
		$settings = array( 'pricing' => array( 'base_unit' => 'day' ) );

		$this->assertSame( 10 * 1440, $factory->from_input( $settings, '2026-12-01', '2026-12-10', 10 * 1440 )->minutes() );

		$refused = 0;
		foreach ( array( array( '2026-12-01', '2026-12-11', 10 * 1440 ), array( '2026-12-01', '9999-12-30', PHP_INT_MAX ) ) as $case ) {
			try {
				$factory->from_input( $settings, $case[0], $case[1], $case[2] );
			} catch ( PeriodTooLongException $e ) {
				++$refused;
			}
		}
		$this->assertSame( 2, $refused );

		$this->expectException( PeriodTooLongException::class );
		$factory->from_input( $settings, '2026-12-01', '2031-12-31' );
	}
}
