<?php
/**
 * Decimal separators in submitted rental settings.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Product\Admin\ProductPanel;

/**
 * Tests for ProductPanel::normalize_decimals().
 */
final class ProductPanelDecimalsTest extends TestCase {

	/**
	 * Reset the decimal separator.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['rentpilot_test_decimal_separator'] );
		parent::tearDown();
	}

	/**
	 * Normalize submitted settings like the product panel does.
	 *
	 * @param mixed $input Sanitized input.
	 * @return mixed
	 */
	private function normalize( $input ) {
		$panel  = ( new \ReflectionClass( ProductPanel::class ) )->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod( ProductPanel::class, 'normalize_decimals' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( $panel, $input );
	}

	/**
	 * With a comma separator, numbers get a dot; text fields keep their commas, digits or not.
	 */
	public function test_comma_separator(): void {
		$GLOBALS['rentpilot_test_decimal_separator'] = ',';

		$result = $this->normalize(
			array(
				'pricing' => array(
					'rates'   => array( 'day' => '22,75' ),
					'seasons' => array(
						array(
							'name'  => '2,5',
							'value' => '-12,5',
						),
						array(
							'name'  => 'Summer, peak',
							'value' => '+20,5',
						),
					),
				),
				'units'   => '3',
			)
		);

		$this->assertSame( '22.75', $result['pricing']['rates']['day'] );
		$this->assertSame( '2,5', $result['pricing']['seasons'][0]['name'] );
		$this->assertSame( '-12.5', $result['pricing']['seasons'][0]['value'] );
		$this->assertSame( 'Summer, peak', $result['pricing']['seasons'][1]['name'] );
		$this->assertSame( '+20.5', $result['pricing']['seasons'][1]['value'] );
		$this->assertSame( '3', $result['units'] );
	}

	/**
	 * With a dot separator nothing changes.
	 */
	public function test_dot_separator(): void {
		$input = array(
			'pricing' => array(
				'rates' => array( 'day' => '1,000' ),
				'name'  => '2,5',
			),
		);
		$this->assertSame( $input, $this->normalize( $input ) );
	}
}
