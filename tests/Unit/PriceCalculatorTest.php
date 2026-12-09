<?php
/**
 * Rental price calculation.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RentPilot\Tests\Support\TestDiscount;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\PriceCalculator;

/**
 * Tests for PriceCalculator.
 */
final class PriceCalculatorTest extends TestCase {

	/**
	 * Long-rental discounts come from an add-on: use a test one.
	 */
	protected function setUp(): void {
		parent::setUp();
		TestDiscount::add();
	}

	/**
	 * Remove the test discount.
	 */
	protected function tearDown(): void {
		TestDiscount::remove();
		parent::tearDown();
	}

	const HOUR  = 60;
	const DAY   = 1440;
	const WEEK  = 10080;
	const MONTH = 43200;

	/**
	 * Settings with the given pricing, other sections at their defaults.
	 *
	 * @param string                $base_unit Base unit.
	 * @param array<string, string> $rates     Rates by unit.
	 * @param array<string, mixed>  $extra     Extra pricing keys (first_hours, tiers).
	 * @return array<string, mixed>
	 */
	private function settings( string $base_unit, array $rates, array $extra = array() ): array {
		$settings                         = RentalSettings::defaults();
		$settings['pricing']['base_unit'] = $base_unit;
		$settings['pricing']['rates']     = array_merge( $settings['pricing']['rates'], $rates );
		$settings['pricing']              = array_merge( $settings['pricing'], $extra );
		return $settings;
	}

	/**
	 * Price for a length with the default calculator.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param int                  $minutes  Length.
	 * @return float
	 */
	private function price( array $settings, int $minutes ): float {
		$quote = ( new PriceCalculator() )->quote( $settings, $minutes );
		$this->assertNotNull( $quote );
		return $quote->rental();
	}

	/**
	 * Day and week prices: the cheapest mix wins.
	 *
	 * @return array<string, array{int, float}>
	 */
	public static function day_week_cases(): array {
		return array(
			'1 day'                          => array( 1, 100.0 ),
			'4 days'                         => array( 4, 400.0 ),
			'6 days rounds up to a week'     => array( 6, 500.0 ),
			'7 days is one week'             => array( 7, 500.0 ),
			'9 days is a week and two days'  => array( 9, 700.0 ),
			'13 days rounds up to two weeks' => array( 13, 1000.0 ),
			'14 days is two weeks'           => array( 14, 1000.0 ),
		);
	}

	/**
	 * Day and week prices.
	 *
	 * @param int   $days     Rental days.
	 * @param float $expected Expected price.
	 */
	#[DataProvider( 'day_week_cases' )]
	public function test_day_and_week_prices( int $days, float $expected ): void {
		$settings = $this->settings(
			'day',
			array(
				'day'  => '100',
				'week' => '500',
			)
		);
		$this->assertSame( $expected, $this->price( $settings, $days * self::DAY ) );
	}

	/**
	 * A month and a day beats weeks and days.
	 */
	public function test_month_with_leftover_days(): void {
		$settings = $this->settings(
			'day',
			array(
				'day'   => '100',
				'week'  => '500',
				'month' => '1500',
			)
		);
		$this->assertSame( 1600.0, $this->price( $settings, 31 * self::DAY ) );
	}

	/**
	 * Weekly base unit rounds up to whole weeks.
	 */
	public function test_weekly_base_unit_rounds_up(): void {
		$settings = $this->settings(
			'week',
			array(
				'week'  => '500',
				'month' => '1800',
			)
		);
		$this->assertSame( 1000.0, $this->price( $settings, 10 * self::DAY ) );
		$this->assertSame( 1800.0, $this->price( $settings, 30 * self::DAY ) );
	}

	/**
	 * Part of an hour is billed by the minute.
	 */
	public function test_part_of_an_hour_is_billed_by_the_minute(): void {
		$settings = $this->settings( 'hour', array( 'hour' => '10' ) );
		$this->assertSame( 10.17, $this->price( $settings, 61 ) );
		$this->assertSame( 0.17, $this->price( $settings, 1 ) );
	}

	/**
	 * Starting package cases.
	 *
	 * @return array<string, array{int, float}>
	 */
	public static function package_cases(): array {
		return array(
			'shorter than the package pays the package' => array( 1, 120.0 ),
			'exactly the package'                       => array( 3, 120.0 ),
			'package plus extra hours'                  => array( 5, 220.0 ),
			'day price is cheaper than hours'           => array( 10, 300.0 ),
			'a day plus leftover hours at hourly rate'  => array( 26, 400.0 ),
		);
	}

	/**
	 * Hourly rentals with a starting package (3 hours for 120, then 50 per hour, 300 per day).
	 *
	 * @param int   $hours    Rental hours.
	 * @param float $expected Expected price.
	 */
	#[DataProvider( 'package_cases' )]
	public function test_starting_package( int $hours, float $expected ): void {
		$settings = $this->settings(
			'hour',
			array(
				'hour' => '50',
				'day'  => '300',
			),
			array(
				'first_hours' => array(
					'hours' => 3,
					'price' => '120',
				),
			)
		);
		$this->assertSame( $expected, $this->price( $settings, $hours * self::HOUR ) );
	}

	/**
	 * A discount never stacks on a longer-unit price: the cheaper one wins.
	 */
	public function test_discount_and_week_price_do_not_stack(): void {
		$rates = array(
			'day'  => '100',
			'week' => '500',
		);
		$tier  = static function ( float $discount ): array {
			return array(
				'tiers' => array(
					array(
						'min'      => 7,
						'discount' => $discount,
					),
				),
			);
		};

		$week_wins = ( new PriceCalculator() )->quote( $this->settings( 'day', $rates, $tier( 20.0 ) ), 7 * self::DAY );
		$this->assertNotNull( $week_wins );
		$this->assertSame( 500.0, $week_wins->rental() );
		$this->assertSame( 0.0, $week_wins->discount() );

		$discount_wins = ( new PriceCalculator() )->quote( $this->settings( 'day', $rates, $tier( 30.0 ) ), 7 * self::DAY );
		$this->assertNotNull( $discount_wins );
		$this->assertSame( 490.0, $discount_wins->rental() );
		$this->assertSame( 30.0, $discount_wins->discount() );
	}

	/**
	 * Quantity multiplies the rental price. RentPilot charges no deposit; an add-on's deposit
	 * per item (from the filter, with the item price) is multiplied by the quantity.
	 */
	public function test_quantity_and_deposit_filter(): void {
		$settings = $this->settings( 'day', array( 'day' => '100' ) );

		$quote = ( new PriceCalculator() )->quote( $settings, 2 * self::DAY, 2 );
		$this->assertNotNull( $quote );
		$this->assertSame( 400.0, $quote->rental() );
		$this->assertSame( 0.0, $quote->deposit() );
		$this->assertSame( 2.0, $quote->base_units() );

		add_filter(
			'rentpilot_deposit',
			static function ( $deposit, $settings, $per_item ) {
				return $per_item / 4;
			},
			10,
			3
		);
		$quote = ( new PriceCalculator() )->quote( $settings, 2 * self::DAY, 2 );
		remove_all_filters( 'rentpilot_deposit' );

		$this->assertNotNull( $quote );
		$this->assertSame( 100.0, $quote->deposit() );
		$this->assertSame( 500.0, $quote->total() );
	}

	/**
	 * Prices are rounded to the store decimals.
	 */
	public function test_rounding_to_decimals(): void {
		$settings = $this->settings( 'day', array( 'day' => '33.335' ) );

		$two = ( new PriceCalculator( 2 ) )->quote( $settings, self::DAY );
		$this->assertNotNull( $two );
		$this->assertSame( 33.34, $two->rental() );

		$none = ( new PriceCalculator( 0 ) )->quote( $settings, self::DAY );
		$this->assertNotNull( $none );
		$this->assertSame( 33.0, $none->rental() );
	}

	/**
	 * No quote without a base price or a positive length.
	 */
	public function test_no_quote_without_base_rate_or_length(): void {
		$calculator = new PriceCalculator();
		$this->assertNull( $calculator->quote( $this->settings( 'day', array( 'week' => '500' ) ), self::DAY ) );
		$this->assertNull( $calculator->quote( $this->settings( 'day', array( 'day' => '100' ) ), 0 ) );
		$this->assertNull( $calculator->quote( $this->settings( 'day', array( 'day' => '100' ) ), self::DAY, 0 ) );
	}

	/**
	 * Rates shorter than the base unit are ignored.
	 */
	public function test_shorter_rates_are_ignored(): void {
		$settings = $this->settings(
			'day',
			array(
				'hour' => '1',
				'day'  => '100',
			)
		);
		$this->assertSame( 100.0, $this->price( $settings, 2 * self::HOUR ) );
		$this->assertSame( 4 * 100.0, $this->price( $settings, 4 * self::DAY ) );
		$this->assertSame( 1500.0, $this->price( $this->settings( 'month', array( 'month' => '1500' ) ), self::WEEK ) );
		$this->assertSame( 3000.0, $this->price( $this->settings( 'month', array( 'month' => '1500' ) ), self::MONTH + 1 ) );
	}
}
