<?php
/**
 * Customer-facing price breakdown.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Tests\Support\TestDiscount;
use RentPilot\Frontend\QuoteSummary;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\PriceCalculator;
use RentPilot\Rental\Quote;

/**
 * Tests for QuoteSummary.
 */
final class QuoteSummaryTest extends TestCase {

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

	/**
	 * Builder that shows prices as they are, formatted as "£12" or "-£1".
	 *
	 * @return QuoteSummary
	 */
	private function summary(): QuoteSummary {
		return new QuoteSummary(
			static function ( float $price ): float {
				return $price;
			},
			static function ( float $amount ): string {
				return ( $amount < 0 ? '-' : '' ) . '£' . rtrim( rtrim( number_format( abs( $amount ), 2, '.', '' ), '0' ), '.' );
			}
		);
	}

	/**
	 * Hourly settings: £5 an hour, first 3 hours £12, 10% off from 2 hours, 20% from 5.
	 *
	 * @return array<string, mixed>
	 */
	private function hourly(): array {
		$settings                             = RentalSettings::defaults();
		$settings['pricing']                  = array_merge(
			$settings['pricing'],
			array(
				'base_unit'   => 'hour',
				'first_hours' => array(
					'hours' => 3,
					'price' => '12',
				),
				'tiers'       => array(
					array(
						'min'      => 2,
						'discount' => 10,
					),
					array(
						'min'      => 5,
						'discount' => 20,
					),
				),
			)
		);
		$settings['pricing']['rates']['hour'] = '5';
		return $settings;
	}

	/**
	 * Quote of a length, rounded to whole pounds like the test store.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param int                  $minutes  Length.
	 * @param int                  $qty      Quantity.
	 * @return Quote
	 */
	private function quote( array $settings, int $minutes, int $qty = 1 ): Quote {
		$quote = ( new PriceCalculator( 0 ) )->quote( $settings, $minutes, $qty );
		$this->assertNotNull( $quote );
		return $quote;
	}

	/**
	 * Lines as "label = amount".
	 *
	 * @param list<array{label: string, amount: array{amount: float, formatted: string}}> $lines Lines.
	 * @return string[]
	 */
	private function texts( array $lines ): array {
		return array_map(
			static function ( array $line ): string {
				return $line['label'] . ' = ' . $line['amount']['formatted'];
			},
			$lines
		);
	}

	/**
	 * Package with discount: the discount line makes the lines add up to the rounded price.
	 */
	public function test_package_with_discount(): void {
		$quote = $this->quote( $this->hourly(), 135 );

		$this->assertSame(
			array(
				'Starting package (first 3 hours) = £12',
				'Long rental discount (10%) = -£1',
			),
			$this->texts( $this->summary()->lines( $quote, 'hour', 1 ) )
		);
		$this->assertSame( 11.0, $quote->rental() );
	}

	/**
	 * Extra hours after the package.
	 */
	public function test_extra_hours(): void {
		$lines = $this->summary()->lines( $this->quote( $this->hourly(), 300 ), 'hour', 1 );

		$this->assertSame(
			array(
				'Starting package (first 3 hours) = £12',
				'Extra time: 2 hours at £5 / hour = £10',
				'Long rental discount (20%) = -£4',
			),
			$this->texts( $lines )
		);
		$this->assertSame( 18.0, array_sum( array_column( array_column( $lines, 'amount' ), 'amount' ) ) );
	}

	/**
	 * Part of an hour is charged exactly, and the rounded line matches the price without an adjustment line.
	 */
	public function test_part_of_an_hour(): void {
		$settings                     = $this->hourly();
		$settings['pricing']['tiers'] = array();

		$quote = ( new PriceCalculator( 2 ) )->quote( $settings, 200 );
		$this->assertNotNull( $quote );
		$this->assertSame( 13.67, $quote->rental() );
		$this->assertSame(
			array(
				'Starting package (first 3 hours) = £12',
				'Extra time: 20 minutes at £5 / hour = £1.67',
			),
			$this->texts( $this->summary()->lines( $quote, 'hour', 1 ) )
		);

		$settings['pricing']['first_hours'] = array(
			'hours' => 0,
			'price' => '',
		);
		$quote                              = ( new PriceCalculator( 2 ) )->quote( $settings, 150, 2 );
		$this->assertNotNull( $quote );
		$this->assertSame(
			array( 'Time: 2 hours 30 minutes at £5 / hour × 2 items = £25' ),
			$this->texts( $this->summary()->lines( $quote, 'hour', 2 ) )
		);
	}

	/**
	 * Cents lost by rounding each line go into the last line, never into a "Price adjustment" line.
	 */
	public function test_rounding_cents_stay_in_the_lines(): void {
		$settings                             = RentalSettings::defaults();
		$settings['pricing']['base_unit']     = 'hour';
		$settings['pricing']['rates']['hour'] = '3.33';

		$quote = ( new PriceCalculator( 2 ) )->quote( $settings, 30, 5 );
		$this->assertNotNull( $quote );
		$this->assertSame(
			array( 'Time: 30 minutes at £3.33 / hour × 5 items = £8.35' ),
			$this->texts( $this->summary()->lines( $quote, 'hour', 5 ) )
		);

		$settings['pricing']['rates']['hour'] = '5';
		$settings['pricing']['rates']['day']  = '40.50';
		$quote                                = ( new PriceCalculator( 0 ) )->quote( $settings, 1440 + 30 );
		$this->assertNotNull( $quote );
		$this->assertSame( 43.0, $quote->rental() );
		$lines = ( new QuoteSummary(
			static function ( float $price ): float {
				return $price;
			},
			static function ( float $amount ): string {
				return '£' . $amount;
			},
			0
		) )->lines( $quote, 'hour', 1 );
		$this->assertSame( array( 'Days: 1 × £40.5', 'Time: 30 minutes at £5 / hour' ), array_column( $lines, 'label' ) );
		$this->assertSame( 43.0, array_sum( array_column( array_column( $lines, 'amount' ), 'amount' ) ) );
	}

	/**
	 * Without package or discount there is only the unit line; quantity multiplies it.
	 */
	public function test_days_for_two_items(): void {
		$settings                            = RentalSettings::defaults();
		$settings['pricing']['rates']['day'] = '30';

		$this->assertSame(
			array( 'Days: 3 × £30 × 2 items = £180' ),
			$this->texts( $this->summary()->lines( $this->quote( $settings, 3 * 1440, 2 ), 'day', 2 ) )
		);
	}

	/**
	 * Rental time says when the length is rounded up, and how many items; hours are never rounded up.
	 */
	public function test_rental_time(): void {
		$summary = $this->summary();

		$this->assertSame( '2 hours 15 minutes', $summary->rental_time( 'hour', 135, 2.25, 1 ) );
		$this->assertSame( '3 hours', $summary->rental_time( 'hour', 180, 3, 1 ) );
		$this->assertSame( '45 minutes', $summary->rental_time( 'hour', 45, 0.75, 1 ) );
		$this->assertSame( '3 days, 2 items', $summary->rental_time( 'day', 3 * 1440, 3, 2 ) );
		$this->assertSame( '9 days, charged as 2 weeks', $summary->rental_time( 'week', 9 * 1440, 2, 1 ) );
	}

	/**
	 * "Charged as" names the units actually charged, such as a month, and is left out when the
	 * charged units are exactly the rental length (a month counts as 30 days).
	 */
	public function test_rental_time_uses_billed_units(): void {
		$summary = $this->summary();
		$month   = array(
			array(
				'unit'  => 'month',
				'count' => 1,
			),
		);
		$mixed   = array(
			array(
				'unit'  => 'month',
				'count' => 1,
			),
			array(
				'unit'  => 'week',
				'count' => 3,
			),
		);
		$weeks   = array(
			array(
				'unit'  => 'week',
				'count' => 2,
			),
		);

		$this->assertSame( '30 days', $summary->rental_time( 'week', 30 * 1440, 30 / 7, 1, $month ) );
		$this->assertSame( '25 days, charged as 1 month', $summary->rental_time( 'week', 25 * 1440, 30 / 7, 1, $month ) );
		$this->assertSame( '48 days, charged as 1 month and 3 weeks', $summary->rental_time( 'week', 48 * 1440, 51 / 7, 1, $mixed ) );
		$this->assertSame( '20 days, charged as 1 month', $summary->rental_time( 'week', 20 * 1440, 30 / 7, 1, $month ) );
		$this->assertSame( '14 days', $summary->rental_time( 'week', 14 * 1440, 2, 1, $weeks ) );
	}

	/**
	 * Billed units follow the cheapest mix the calculator charged, not the length.
	 */
	public function test_billed_units(): void {
		$settings                         = RentalSettings::defaults();
		$settings['pricing']['base_unit'] = 'week';
		$settings['pricing']['rates']     = array_merge(
			$settings['pricing']['rates'],
			array(
				'week'  => '200',
				'month' => '500',
			)
		);

		// 20 days: three weeks cost £600, one month £500.
		$this->assertSame(
			array(
				array(
					'unit'  => 'month',
					'count' => 1,
				),
			),
			QuoteSummary::billed_units( $this->quote( $settings, 20 * 1440 ) )
		);
		// 14 days: two weeks.
		$this->assertSame(
			array(
				array(
					'unit'  => 'week',
					'count' => 2,
				),
			),
			QuoteSummary::billed_units( $this->quote( $settings, 14 * 1440 ) )
		);

		$hourly                         = RentalSettings::defaults();
		$hourly['pricing']['base_unit'] = 'hour';
		$hourly['pricing']['rates']     = array_merge( $hourly['pricing']['rates'], array( 'hour' => '5' ) );
		$this->assertSame( array(), QuoteSummary::billed_units( $this->quote( $hourly, 150 ) ) );
	}
}
