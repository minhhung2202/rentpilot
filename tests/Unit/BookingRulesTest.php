<?php
/**
 * Booking rules for a requested period.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\PeriodFactory;
use RentPilot\Rental\StoreSchedule;

/**
 * Tests for BookingRules and StoreSchedule.
 */
final class BookingRulesTest extends TestCase {

	const TIMEZONE = 'Asia/Ho_Chi_Minh';

	/**
	 * Settings with a base unit and rule overrides.
	 *
	 * @param string               $base_unit Base unit.
	 * @param array<string, mixed> $rules     Rule overrides.
	 * @return array<string, mixed>
	 */
	private function settings( string $base_unit, array $rules = array() ): array {
		$settings                         = RentalSettings::defaults();
		$settings['pricing']['base_unit'] = $base_unit;

		$settings['rules']['min_duration'] = array(
			'value' => 1,
			'unit'  => $base_unit,
		);
		$settings['rules']                 = array_merge( $settings['rules'], $rules );
		return $settings;
	}

	/**
	 * Rules with a schedule.
	 *
	 * @param array<string, mixed> $schedule Schedule.
	 * @return BookingRules
	 */
	private function rules( array $schedule = array() ): BookingRules {
		return new BookingRules( new StoreSchedule( $schedule ), new \DateTimeZone( self::TIMEZONE ), 365 );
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
	 * Error codes for a date-only or hourly request.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $start    Start.
	 * @param string               $end      End.
	 * @param string               $now      Current local time.
	 * @param array<string, mixed> $schedule Schedule.
	 * @return string[]
	 */
	private function errors( array $settings, string $start, string $end, string $now = '2026-12-01 15:00', array $schedule = array() ): array {
		$period = ( new PeriodFactory( new \DateTimeZone( self::TIMEZONE ) ) )->from_input( $settings, $start, $end );
		return array_keys( $this->rules( $schedule )->check( $settings, $period, $this->at( $now ) ) );
	}

	/**
	 * A plain request passes; today is allowed for date-only rentals without lead time.
	 */
	public function test_valid_request_has_no_errors(): void {
		$this->assertSame( array(), $this->errors( $this->settings( 'day' ), '2026-12-01', '2026-12-03' ) );
	}

	/**
	 * Minimum and maximum length.
	 */
	public function test_min_and_max_length(): void {
		$settings = $this->settings(
			'day',
			array(
				'min_duration' => array(
					'value' => 2,
					'unit'  => 'day',
				),
				'max_duration' => array(
					'value' => 1,
					'unit'  => 'week',
				),
			)
		);

		$this->assertSame( array( 'too_short' ), $this->errors( $settings, '2026-12-05', '2026-12-05' ) );
		$this->assertSame( array(), $this->errors( $settings, '2026-12-05', '2026-12-06' ) );
		$this->assertSame( array(), $this->errors( $settings, '2026-12-05', '2026-12-11' ) );
		$this->assertSame( array( 'too_long' ), $this->errors( $settings, '2026-12-05', '2026-12-12' ) );
	}

	/**
	 * Lead time for date-only rentals compares days.
	 */
	public function test_lead_time_for_dates(): void {
		$settings = $this->settings(
			'day',
			array(
				'lead_time' => array(
					'value' => 24,
					'unit'  => 'hour',
				),
			)
		);

		$this->assertSame( array( 'too_soon' ), $this->errors( $settings, '2026-12-01', '2026-12-02' ) );
		$this->assertSame( array(), $this->errors( $settings, '2026-12-02', '2026-12-03' ) );
	}

	/**
	 * Hourly rentals cannot start in the past or inside the lead time.
	 */
	public function test_lead_time_for_hours(): void {
		$settings = $this->settings(
			'hour',
			array(
				'lead_time' => array(
					'value' => 2,
					'unit'  => 'hour',
				),
			)
		);

		$this->assertSame( array( 'too_soon' ), $this->errors( $settings, '2026-12-01 14:00', '2026-12-01 18:00' ) );
		$this->assertSame( array( 'too_soon' ), $this->errors( $settings, '2026-12-01 16:00', '2026-12-01 18:00' ) );
		$this->assertSame( array(), $this->errors( $settings, '2026-12-01 17:00', '2026-12-01 19:00' ) );
	}

	/**
	 * Rentals cannot start further ahead than the window.
	 */
	public function test_max_days_ahead(): void {
		$settings = $this->settings( 'day' );
		$this->assertSame( array(), $this->errors( $settings, '2027-12-01', '2027-12-01' ) );
		$this->assertSame( array( 'too_far' ), $this->errors( $settings, '2027-12-02', '2027-12-02' ) );
	}

	/**
	 * Pickup and return days must be open; days in between may be closed.
	 */
	public function test_closed_days(): void {
		$settings = $this->settings( 'day' );
		$schedule = array(
			'closed_weekdays' => array( 0 ),
			'closed_dates'    => array( '2026-12-25' ),
		);

		// 2026-12-06 is a Sunday.
		$this->assertSame( array( 'pickup_closed' ), $this->errors( $settings, '2026-12-06', '2026-12-07', '2026-12-01 15:00', $schedule ) );
		$this->assertSame( array( 'return_closed' ), $this->errors( $settings, '2026-12-04', '2026-12-06', '2026-12-01 15:00', $schedule ) );
		$this->assertSame( array(), $this->errors( $settings, '2026-12-05', '2026-12-07', '2026-12-01 15:00', $schedule ) );
		$this->assertSame( array( 'return_closed' ), $this->errors( $settings, '2026-12-24', '2026-12-25', '2026-12-01 15:00', $schedule ) );
	}

	/**
	 * Hourly pickups and returns must be within opening hours.
	 */
	public function test_opening_hours(): void {
		$settings = $this->settings( 'hour' );
		$schedule = array(
			'opens'  => '08:00',
			'closes' => '18:00',
		);

		$this->assertSame( array(), $this->errors( $settings, '2026-12-02 08:00', '2026-12-02 18:00', '2026-12-01 15:00', $schedule ) );
		$this->assertSame( array( 'pickup_hours' ), $this->errors( $settings, '2026-12-02 07:30', '2026-12-02 10:00', '2026-12-01 15:00', $schedule ) );
		$this->assertSame( array( 'return_hours' ), $this->errors( $settings, '2026-12-02 10:00', '2026-12-02 19:00', '2026-12-01 15:00', $schedule ) );
	}

	/**
	 * An hourly rental may end at midnight when the store closes at 24:00; it is returned on the day before.
	 */
	public function test_return_at_midnight(): void {
		$settings = $this->settings( 'hour' );
		$schedule = array(
			'opens'           => '08:00',
			'closes'          => '24:00',
			'closed_weekdays' => array( 4 ),
		);

		// 2026-12-02 is a Wednesday, 2026-12-03 a closed Thursday.
		$this->assertSame( array(), $this->errors( $settings, '2026-12-02 20:00', '2026-12-03 00:00', '2026-12-01 15:00', $schedule ) );
		$this->assertSame( array( 'return_closed', 'return_hours' ), $this->errors( $settings, '2026-12-02 20:00', '2026-12-03 01:00', '2026-12-01 15:00', $schedule ) );
	}

	/**
	 * Without a maximum length, a rental cannot be longer than the booking window.
	 */
	public function test_length_capped_by_booking_window(): void {
		$settings = $this->settings( 'day' );
		$this->assertSame( array(), $this->errors( $settings, '2026-12-01', '2027-11-30' ) );
		$this->assertSame( array( 'too_long' ), $this->errors( $settings, '2026-12-01', '2027-12-01' ) );
	}

	/**
	 * Earliest start and last start day.
	 */
	public function test_start_window(): void {
		$settings = $this->settings(
			'hour',
			array(
				'lead_time' => array(
					'value' => 3,
					'unit'  => 'hour',
				),
			)
		);
		$rules    = $this->rules();

		$this->assertSame( '2026-12-01 18:00', $rules->earliest_start( $settings, $this->at( '2026-12-01 15:00' ) )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2027-12-01 00:00', $rules->last_start_day( $this->at( '2026-12-01 15:00' ) )->format( 'Y-m-d H:i' ) );
	}

	/**
	 * Invalid schedule values fall back to always open.
	 */
	public function test_invalid_schedule_falls_back(): void {
		$schedule = new StoreSchedule(
			array(
				'closed_weekdays' => array( 9, '1' ),
				'closed_dates'    => array( 'tomorrow', '2026-12-25' ),
				'opens'           => '18:00',
				'closes'          => '08:00',
			)
		);

		$this->assertSame( array( 1 ), $schedule->closed_weekdays() );
		$this->assertSame( array( '2026-12-25' ), $schedule->closed_dates() );
		$this->assertTrue( $schedule->is_within_hours( $this->at( '2026-12-02 03:00' ) ) );
	}
}
