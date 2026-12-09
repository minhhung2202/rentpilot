<?php
/**
 * Availability calendar.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\Calendar;
use RentPilot\Rental\StoreSchedule;

/**
 * Tests for Calendar.
 */
final class CalendarTest extends TestCase {

	const TIMEZONE = 'Asia/Ho_Chi_Minh';

	/**
	 * Settings.
	 *
	 * @param string               $base_unit Base unit.
	 * @param int                  $units     Units.
	 * @param array<string, mixed> $rules     Rule overrides.
	 * @return array<string, mixed>
	 */
	private function settings( string $base_unit, int $units = 1, array $rules = array() ): array {
		$settings                          = RentalSettings::defaults();
		$settings['pricing']['base_unit']  = $base_unit;
		$settings['units']                 = $units;
		$settings['rules']['min_duration'] = array(
			'value' => 1,
			'unit'  => $base_unit,
		);
		$settings['rules']                 = array_merge( $settings['rules'], $rules );
		return $settings;
	}

	/**
	 * Calendar with a schedule.
	 *
	 * @param array<string, mixed> $schedule       Schedule.
	 * @param int                  $max_days_ahead Booking window.
	 * @return Calendar
	 */
	private function calendar( array $schedule = array(), int $max_days_ahead = 365 ): Calendar {
		return new Calendar( new BookingRules( new StoreSchedule( $schedule ), new \DateTimeZone( self::TIMEZONE ), $max_days_ahead ) );
	}

	/**
	 * Store-local time.
	 *
	 * @param string $time `Y-m-d H:i`.
	 * @return \DateTimeImmutable
	 */
	private function at( string $time ): \DateTimeImmutable {
		return new \DateTimeImmutable( $time, new \DateTimeZone( self::TIMEZONE ) );
	}

	/**
	 * A booking interval between two local times.
	 *
	 * @param string $start Start.
	 * @param string $end   End (buffer included).
	 * @param int    $qty   Quantity.
	 * @return array{start: int, end: int, qty: int}
	 */
	private function booked( string $start, string $end, int $qty = 1 ): array {
		return array(
			'start' => $this->at( $start )->getTimestamp(),
			'end'   => $this->at( $end )->getTimestamp(),
			'qty'   => $qty,
		);
	}

	/**
	 * Statuses of the days of a range.
	 *
	 * @param array<string, array{status: string, free: int}> $days Days.
	 * @return array<string, string>
	 */
	private function statuses( array $days ): array {
		return array_map(
			static function ( array $day ): string {
				return $day['status'];
			},
			$days
		);
	}

	/**
	 * Past days, lead time and the booking window.
	 */
	public function test_past_and_beyond(): void {
		$settings = $this->settings(
			'day',
			1,
			array(
				'lead_time' => array(
					'value' => 1,
					'unit'  => 'day',
				),
			)
		);
		$days     = $this->calendar( array(), 3 )->days( $settings, '2026-11-30', '2026-12-05', array(), $this->at( '2026-12-01 10:00' ) );

		$this->assertSame(
			array(
				'2026-11-30' => Calendar::PAST,
				'2026-12-01' => Calendar::PAST,
				'2026-12-02' => Calendar::AVAILABLE,
				'2026-12-03' => Calendar::AVAILABLE,
				'2026-12-04' => Calendar::AVAILABLE,
				'2026-12-05' => Calendar::BEYOND,
			),
			$this->statuses( $days )
		);
		$this->assertSame( 1, $days['2026-12-05']['free'] );
	}

	/**
	 * Closed weekdays and dates.
	 */
	public function test_closed_days(): void {
		$schedule = array(
			'closed_weekdays' => array( 0 ),
			'closed_dates'    => array( '2026-12-08' ),
		);
		$days     = $this->calendar( $schedule )->days( $this->settings( 'day' ), '2026-12-05', '2026-12-08', array(), $this->at( '2026-12-01 10:00' ) );

		$this->assertSame(
			array(
				'2026-12-05' => Calendar::AVAILABLE,
				'2026-12-06' => Calendar::CLOSED,
				'2026-12-07' => Calendar::AVAILABLE,
				'2026-12-08' => Calendar::CLOSED,
			),
			$this->statuses( $days )
		);
	}

	/**
	 * Fully and partly booked days.
	 */
	public function test_booked_and_partial(): void {
		$intervals = array(
			$this->booked( '2026-12-03 00:00', '2026-12-04 00:00', 3 ),
			$this->booked( '2026-12-04 00:00', '2026-12-05 00:00', 1 ),
		);
		$days      = $this->calendar()->days( $this->settings( 'day', 3 ), '2026-12-03', '2026-12-05', $intervals, $this->at( '2026-12-01 10:00' ) );

		$this->assertSame( Calendar::BOOKED, $days['2026-12-03']['status'] );
		$this->assertSame( 0, $days['2026-12-03']['free'] );
		$this->assertSame( Calendar::PARTIAL, $days['2026-12-04']['status'] );
		$this->assertSame( 2, $days['2026-12-04']['free'] );
		$this->assertSame( Calendar::AVAILABLE, $days['2026-12-05']['status'] );
	}

	/**
	 * The buffer after a rental reaches into the next day, so a day before a booking can be full.
	 */
	public function test_buffer_blocks_day_before_booking(): void {
		$intervals = array( $this->booked( '2026-12-04 06:00', '2026-12-04 12:00' ) );
		$buffer    = array(
			'buffer' => array(
				'value' => 12,
				'unit'  => 'hour',
			),
		);

		$without = $this->calendar()->days( $this->settings( 'day' ), '2026-12-03', '2026-12-03', $intervals, $this->at( '2026-12-01 10:00' ) );
		$with    = $this->calendar()->days( $this->settings( 'day', 1, $buffer ), '2026-12-03', '2026-12-03', $intervals, $this->at( '2026-12-01 10:00' ) );

		$this->assertSame( Calendar::AVAILABLE, $without['2026-12-03']['status'] );
		$this->assertSame( Calendar::BOOKED, $with['2026-12-03']['status'] );
	}

	/**
	 * A day with a daylight saving change is still one day.
	 */
	public function test_daylight_saving_day(): void {
		$calendar = new Calendar( new BookingRules( new StoreSchedule(), new \DateTimeZone( 'Europe/London' ), 365 ) );
		$days     = $calendar->days( $this->settings( 'day' ), '2027-03-27', '2027-03-29', array(), new \DateTimeImmutable( '2027-03-01 10:00', new \DateTimeZone( 'Europe/London' ) ) );

		$this->assertSame( array( '2027-03-27', '2027-03-28', '2027-03-29' ), array_keys( $days ) );
	}

	/**
	 * Hourly slots follow opening hours and show free items and possible starts.
	 */
	public function test_slots(): void {
		$schedule  = array(
			'opens'  => '09:00',
			'closes' => '12:00',
		);
		$intervals = array( $this->booked( '2026-12-02 10:00', '2026-12-02 11:00' ) );
		$slots     = $this->calendar( $schedule )->slots( $this->settings( 'hour' ), '2026-12-02', $intervals, $this->at( '2026-12-01 10:00' ) );

		$this->assertSame(
			array(
				array(
					'time'      => '09:00',
					'free'      => 1,
					'can_start' => true,
				),
				array(
					'time'      => '10:00',
					'free'      => 0,
					'can_start' => false,
				),
				array(
					'time'      => '11:00',
					'free'      => 1,
					'can_start' => true,
				),
			),
			$slots
		);
	}

	/**
	 * A start needs the minimum length free.
	 */
	public function test_slot_needs_minimum_length(): void {
		$schedule  = array(
			'opens'  => '09:00',
			'closes' => '12:00',
		);
		$settings  = $this->settings(
			'hour',
			1,
			array(
				'min_duration' => array(
					'value' => 2,
					'unit'  => 'hour',
				),
			)
		);
		$intervals = array( $this->booked( '2026-12-02 10:00', '2026-12-02 11:00' ) );
		$slots     = $this->calendar( $schedule )->slots( $settings, '2026-12-02', $intervals, $this->at( '2026-12-01 10:00' ) );

		$this->assertFalse( $slots[0]['can_start'] );
		$this->assertTrue( $slots[2]['can_start'] );
	}

	/**
	 * Hourly day statuses: full, partly taken, and over for today.
	 */
	public function test_hourly_day_statuses(): void {
		$schedule  = array(
			'opens'  => '09:00',
			'closes' => '12:00',
		);
		$intervals = array(
			$this->booked( '2026-12-02 09:00', '2026-12-02 12:00' ),
			$this->booked( '2026-12-03 09:00', '2026-12-03 10:00' ),
		);
		$days      = $this->calendar( $schedule )->days( $this->settings( 'hour' ), '2026-12-01', '2026-12-04', $intervals, $this->at( '2026-12-01 11:30' ) );

		$this->assertSame(
			array(
				'2026-12-01' => Calendar::PAST,
				'2026-12-02' => Calendar::BOOKED,
				'2026-12-03' => Calendar::PARTIAL,
				'2026-12-04' => Calendar::AVAILABLE,
			),
			$this->statuses( $days )
		);
	}

	/**
	 * The window covers the days plus buffer and, for hourly rentals, the minimum length.
	 */
	public function test_window(): void {
		$settings = $this->settings( 'hour' );
		$window   = $this->calendar()->window( $settings, '2026-12-01', '2026-12-31', 60 );

		$this->assertSame( '2026-12-01 00:00', $window[0]->setTimezone( new \DateTimeZone( self::TIMEZONE ) )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2027-01-01 01:00', $window[1]->setTimezone( new \DateTimeZone( self::TIMEZONE ) )->format( 'Y-m-d H:i' ) );
	}

	/**
	 * Invalid dates are rejected.
	 */
	public function test_invalid_date(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->calendar()->days( $this->settings( 'day' ), '2026-02-30', '2026-03-01', array(), $this->at( '2026-01-01 10:00' ) );
	}
}
