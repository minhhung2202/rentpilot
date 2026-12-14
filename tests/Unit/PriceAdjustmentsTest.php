<?php
/**
 * Tests for price adjustments by rental dates.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Frontend\QuoteSummary;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\PriceCalculator;
use RentPilot\Rental\RentalPeriod;

/**
 * The `rentpilot_price_adjustments` filter, the quote it builds and the lines customers read.
 */
final class PriceAdjustmentsTest extends TestCase {

	/**
	 * Remove test filters.
	 */
	protected function tearDown(): void {
		remove_all_filters( 'rentpilot_price_adjustments' );
		remove_all_filters( 'rentpilot_length_discount' );
		parent::tearDown();
	}

	/**
	 * Daily settings at £100 a day.
	 *
	 * @return array<string, mixed>
	 */
	private function daily(): array {
		$settings                            = RentalSettings::defaults();
		$settings['pricing']['base_unit']    = 'day';
		$settings['pricing']['rates']['day'] = '100';
		return $settings;
	}

	/**
	 * A period of some days.
	 *
	 * @param int $days Days.
	 * @return RentalPeriod
	 */
	private function period( int $days ): RentalPeriod {
		$start = new \DateTimeImmutable( '2026-12-11 00:00', new \DateTimeZone( 'UTC' ) );
		return new RentalPeriod( $start, $start->modify( '+' . $days . ' days' ), $days * 1440 );
	}

	/**
	 * Add a filter that returns fixed adjustments and records the price it was given.
	 *
	 * @param array<int, mixed> $adjustments Adjustments to return.
	 * @param float|null        $seen        Price the filter saw (filled in).
	 */
	private function adjust( array $adjustments, ?float &$seen = null ): void {
		add_filter(
			'rentpilot_price_adjustments',
			static function ( $current, $settings, $period, $price ) use ( $adjustments, &$seen ) {
				$seen = $price;
				return array_merge( $current, $adjustments );
			},
			10,
			4
		);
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
	 * Adjustments change the price only when the period is given.
	 */
	public function test_only_with_period(): void {
		$this->adjust(
			array(
				array(
					'label'  => 'Weekend',
					'amount' => 40,
				),
			)
		);
		$calculator = new PriceCalculator( 2 );

		$without = $calculator->quote( $this->daily(), 3 * 1440, 2 );
		$with    = $calculator->quote( $this->daily(), 3 * 1440, 2, $this->period( 3 ) );
		$this->assertNotNull( $without );
		$this->assertNotNull( $with );
		$this->assertSame( 600.0, $without->rental() );
		$this->assertSame( array(), $without->adjustments() );
		$this->assertSame( 680.0, $with->rental() );
	}

	/**
	 * Unusable adjustments are dropped; the price never goes below zero.
	 */
	public function test_cleans_adjustments(): void {
		$this->adjust(
			array(
				array( 'amount' => 10 ),
				array(
					'label'  => 'Zero',
					'amount' => 0,
				),
				array(
					'label'  => 'Text',
					'amount' => 'abc',
				),
				'junk',
				array(
					'label'  => 'Low season',
					'amount' => -500,
				),
			)
		);
		$quote = ( new PriceCalculator( 2 ) )->quote( $this->daily(), 2 * 1440, 1, $this->period( 2 ) );
		$this->assertNotNull( $quote );
		$this->assertSame( array( 'Low season' ), array_column( $quote->adjustments(), 'label' ) );
		$this->assertSame( 0.0, $quote->rental() );
	}

	/**
	 * The filter gets the price after the long rental discount; the lines show the units, the
	 * discount, then the adjustments, and add up to the price.
	 */
	public function test_lines_after_discount(): void {
		add_filter(
			'rentpilot_length_discount',
			static function () {
				return 10.0;
			}
		);
		$seen = null;
		$this->adjust(
			array(
				array(
					'label'  => 'Weekend: 2 days, +20%',
					'amount' => 36,
				),
			),
			$seen
		);
		$quote = ( new PriceCalculator( 2 ) )->quote( $this->daily(), 3 * 1440, 1, $this->period( 3 ) );
		$this->assertNotNull( $quote );
		$this->assertSame( 270.0, $seen );
		$this->assertSame( 306.0, $quote->rental() );

		$lines = $this->summary()->lines( $quote, 'day', 1 );
		$this->assertSame(
			array(
				'Days: 3 × £100 = £300 (unit)',
				'Long rental discount (10%) = -£30 (discount)',
				'Weekend: 2 days, +20% = £36 (adjustment)',
			),
			array_map(
				static function ( array $line ): string {
					return $line['label'] . ' = ' . $line['amount']['formatted'] . ' (' . $line['type'] . ')';
				},
				$lines
			)
		);
		$this->assertSame( 306.0, array_sum( array_column( array_column( $lines, 'amount' ), 'amount' ) ) );
	}

	/**
	 * Rounding cents go into the last adjustment, so the lines add up to the price.
	 */
	public function test_rounding_goes_to_adjustment(): void {
		$this->adjust(
			array(
				array(
					'label'  => 'Holiday',
					'amount' => 10.004,
				),
				array(
					'label'  => 'Weekend',
					'amount' => 10.004,
				),
			)
		);
		$quote = ( new PriceCalculator( 2 ) )->quote( $this->daily(), 1440, 1, $this->period( 1 ) );
		$this->assertNotNull( $quote );
		$this->assertSame( 120.01, $quote->rental() );

		$lines = $this->summary()->lines( $quote, 'day', 1 );
		$this->assertSame( array( 100.0, 10.0, 10.01 ), array_column( array_column( $lines, 'amount' ), 'amount' ) );
	}

	/**
	 * A negative adjustment keeps its amount even when the display callback turns negative
	 * prices into 0 like WooCommerce, and the discount line stays right.
	 */
	public function test_negative_adjustment_with_clamping_display(): void {
		add_filter(
			'rentpilot_length_discount',
			static function () {
				return 10.0;
			}
		);
		$this->adjust(
			array(
				array(
					'label'  => 'Weekend +20% (2 days)',
					'amount' => 11,
				),
				array(
					'label'  => 'Low season £20 / day (2 days)',
					'amount' => -18,
				),
			)
		);
		$settings                            = $this->daily();
		$settings['pricing']['rates']['day'] = '30';
		$quote                               = ( new PriceCalculator( 2 ) )->quote( $settings, 5 * 1440, 2, $this->period( 5 ) );
		$this->assertNotNull( $quote );
		$this->assertSame( 256.0, $quote->rental() );

		$summary = new QuoteSummary(
			static function ( float $price ): float {
				return max( 0.0, $price );
			},
			static function ( float $amount ): string {
				return ( $amount < 0 ? '-' : '' ) . '£' . rtrim( rtrim( number_format( abs( $amount ), 2, '.', '' ), '0' ), '.' );
			}
		);
		$lines   = $summary->lines( $quote, 'day', 2 );
		$this->assertSame(
			array(
				'Days: 5 × £30 × 2 items = £300 (unit)',
				'Long rental discount (10%) = -£30 (discount)',
				'Weekend +20% (2 days) = £22 (adjustment)',
				'Low season £20 / day (2 days) = -£36 (adjustment)',
			),
			array_map(
				static function ( array $line ): string {
					return $line['label'] . ' = ' . $line['amount']['formatted'] . ' (' . $line['type'] . ')';
				},
				$lines
			)
		);
		$this->assertSame( 256.0, array_sum( array_column( array_column( $lines, 'amount' ), 'amount' ) ) );
	}

	/**
	 * A rate on an adjustment fills in {rate} in its label, shown like the unit rates.
	 */
	public function test_rate_in_label(): void {
		$this->adjust(
			array(
				array(
					'label'  => 'Christmas {rate} / day (1 day)',
					'amount' => -60,
					'rate'   => 40,
				),
				array(
					'label'  => 'Promo {rate}',
					'amount' => 5,
					'rate'   => 'abc',
				),
			)
		);
		$quote = ( new PriceCalculator( 2 ) )->quote( $this->daily(), 1440, 1, $this->period( 1 ) );
		$this->assertNotNull( $quote );
		$this->assertSame( 40.0, $quote->adjustments()[0]['rate'] );
		$this->assertArrayNotHasKey( 'rate', $quote->adjustments()[1] );

		$summary = new QuoteSummary(
			static function ( float $price ): float {
				return $price * 1.2;
			},
			static function ( float $amount ): string {
				return '£' . number_format( $amount, 2, '.', '' );
			}
		);
		$labels  = array_column( $summary->lines( $quote, 'day', 1 ), 'label' );
		$this->assertSame( array( 'Days: 1 × £120.00', 'Christmas £48.00 / day (1 day)', 'Promo {rate}' ), $labels );
	}
}
