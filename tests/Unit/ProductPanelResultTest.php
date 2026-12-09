<?php
/**
 * Add-on validation results of the product panel.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Product\Admin\ProductPanel;

/**
 * Tests for ProductPanel::checked_result().
 */
final class ProductPanelResultTest extends TestCase {

	/**
	 * Core settings validated by RentPilot.
	 *
	 * @return array{settings: array<string, mixed>, errors: array<string, string>}
	 */
	private function core(): array {
		return array(
			'settings' => array(
				'pricing' => array(
					'base_unit' => 'day',
					'rates'     => array(
						'day'  => '10',
						'week' => '',
					),
				),
				'rules'   => array(
					'min_duration' => array(
						'value' => 1,
						'unit'  => 'day',
					),
				),
				'units'   => 2,
			),
			'errors'   => array( 'units' => 'Core error.' ),
		);
	}

	/**
	 * An add-on keeps its own keys, also inside core sections, and its errors.
	 */
	public function test_keeps_added_settings(): void {
		$filtered                                 = $this->core();
		$filtered['settings']['pricing']['tiers'] = array(
			array(
				'min'      => 7,
				'discount' => 10.0,
			),
		);
		$filtered['settings']['deposit']          = array( 'type' => 'fixed' );
		$filtered['errors']['deposit.amount']     = 'Add-on error.';
		$result                                   = ProductPanel::checked_result( $filtered, $this->core() );

		$this->assertSame( 10.0, $result['settings']['pricing']['tiers'][0]['discount'] );
		$this->assertSame( 'fixed', $result['settings']['deposit']['type'] );
		$this->assertSame( 'Add-on error.', $result['errors']['deposit.amount'] );
		$this->assertSame( 'Core error.', $result['errors']['units'] );
	}

	/**
	 * Core settings and errors changed or removed by a filter are put back.
	 */
	public function test_restores_core_settings(): void {
		$filtered                                        = $this->core();
		$filtered['settings']['pricing']['rates']['day'] = '<script>';
		$filtered['settings']['rules']['min_duration']   = 'bad';
		$filtered['settings']['units']                   = -5;
		unset( $filtered['settings']['pricing']['base_unit'], $filtered['errors']['units'] );
		$result = ProductPanel::checked_result( $filtered, $this->core() );

		// Same values; key order does not matter.
		$this->assertEquals( $this->core()['settings'], $result['settings'] );
		$this->assertSame( 'Core error.', $result['errors']['units'] );
	}

	/**
	 * A filter that breaks the shape is ignored.
	 */
	public function test_broken_shape_falls_back(): void {
		$this->assertSame( $this->core(), ProductPanel::checked_result( 'nope', $this->core() ) );
		$this->assertSame( $this->core(), ProductPanel::checked_result( array( 'settings' => array() ), $this->core() ) );
	}
}
