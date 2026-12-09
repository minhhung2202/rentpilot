<?php
/**
 * Rental settings validation.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RentPilot\Product\RentalSettings;
use RentPilot\Product\RentalSettingsValidator;

/**
 * Tests for RentalSettingsValidator.
 */
final class RentalSettingsValidatorTest extends TestCase {

	/**
	 * A complete, valid submission.
	 *
	 * @return array<string, mixed>
	 */
	private function valid_input(): array {
		return array(
			'pricing' => array(
				'base_unit'   => 'hour',
				'rates'       => array(
					'hour'  => '5',
					'day'   => '30.50',
					'week'  => '',
					'month' => '',
				),
				'first_hours' => array(
					'hours' => '3',
					'price' => '12',
				),
			),
			'rules'   => array(
				'min_duration' => array(
					'value' => '4',
					'unit'  => 'hour',
				),
				'max_duration' => array(
					'value' => '2',
					'unit'  => 'week',
				),
				'buffer'       => array(
					'value' => '2',
					'unit'  => 'hour',
				),
				'lead_time'    => array(
					'value' => '1',
					'unit'  => 'day',
				),
				'pickup_step'  => '15',
			),
			'units'   => '5',
		);
	}

	/**
	 * Validate an input.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array{settings: array<string, mixed>, errors: array<string, string>}
	 */
	private function validate( array $input ): array {
		return ( new RentalSettingsValidator() )->validate( $input );
	}

	/**
	 * A valid submission is cleaned up: types cast. Discount tiers are left to add-ons.
	 */
	public function test_valid_input_is_normalized(): void {
		$result = $this->validate( $this->valid_input() );

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( '30.50', $result['settings']['pricing']['rates']['day'] );
		$this->assertSame( 3, $result['settings']['pricing']['first_hours']['hours'] );
		$this->assertArrayNotHasKey( 'tiers', $result['settings']['pricing'] );
		$this->assertSame(
			array(
				'value' => 4,
				'unit'  => 'hour',
			),
			$result['settings']['rules']['min_duration']
		);
		$this->assertSame( 5, $result['settings']['units'] );
		$this->assertSame( 15, $result['settings']['rules']['pickup_step'] );
	}

	/**
	 * The validated array has the same keys as the defaults, so it can be stored as is.
	 */
	public function test_output_shape_matches_defaults(): void {
		$settings = $this->validate( $this->valid_input() )['settings'];
		$defaults = RentalSettings::defaults();

		$this->assertSame( array_keys( $defaults ), array_keys( $settings ) );
		foreach ( array( 'pricing', 'rules' ) as $section ) {
			$this->assertSame( array_keys( $defaults[ $section ] ), array_keys( $settings[ $section ] ), $section );
		}
	}

	/**
	 * Invalid submissions and the field that must get the error.
	 *
	 * @return array<string, array{0: callable(array<string, mixed>): array<string, mixed>, 1: string}>
	 */
	public static function invalid_cases(): array {
		return array(
			'missing base rate'         => array(
				static function ( array $i ) {
					$i['pricing']['rates']['hour'] = '';
					return $i;
				},
				'pricing.rates.hour',
			),
			'negative rate'             => array(
				static function ( array $i ) {
					$i['pricing']['rates']['week'] = '-3';
					return $i;
				},
				'pricing.rates.week',
			),
			'currency symbol in rate'   => array(
				static function ( array $i ) {
					$i['pricing']['rates']['day'] = '$30';
					return $i;
				},
				'pricing.rates.day',
			),
			'unknown base unit'         => array(
				static function ( array $i ) {
					$i['pricing']['base_unit'] = 'year';
					return $i;
				},
				'pricing.base_unit',
			),
			'first hours without price' => array(
				static function ( array $i ) {
					$i['pricing']['first_hours']['price'] = '';
					return $i;
				},
				'pricing.first_hours.price',
			),
			'max shorter than min'      => array(
				static function ( array $i ) {
					$i['rules']['max_duration'] = array(
						'value' => '2',
						'unit'  => 'hour',
					);
					return $i;
				},
				'rules.max_duration.value',
			),
			'buffer in weeks'           => array(
				static function ( array $i ) {
					$i['rules']['buffer']['unit'] = 'week';
					return $i;
				},
				'rules.buffer.unit',
			),
			'zero units'                => array(
				static function ( array $i ) {
					$i['units'] = '0';
					return $i;
				},
				'units',
			),
			'fractional units'          => array(
				static function ( array $i ) {
					$i['units'] = '2.5';
					return $i;
				},
				'units',
			),
			'pickup step not offered'   => array(
				static function ( array $i ) {
					$i['rules']['pickup_step'] = '45';
					return $i;
				},
				'rules.pickup_step',
			),
		);
	}

	/**
	 * Each invalid value is reported on its own field.
	 *
	 * @param callable $mutate Changes the valid input.
	 * @param string   $field  Expected error key.
	 */
	#[DataProvider( 'invalid_cases' )]
	public function test_invalid_input_reports_field( callable $mutate, string $field ): void {
		$errors = $this->validate( $mutate( $this->valid_input() ) )['errors'];

		$this->assertArrayHasKey( $field, $errors );
		$this->assertCount( 1, $errors, 'Only the broken field should report an error: ' . implode( ', ', array_keys( $errors ) ) );
	}

	/**
	 * Prices of units shorter than the base unit are cleared without errors, even when invalid.
	 */
	public function test_rates_shorter_than_base_unit_are_cleared(): void {
		$input                                    = $this->valid_input();
		$input['pricing']['base_unit']            = 'week';
		$input['pricing']['rates']                = array(
			'hour'  => 'abc',
			'day'   => '30',
			'week'  => '150',
			'month' => '500',
		);
		$input['pricing']['first_hours']['hours'] = '3';

		$result = $this->validate( $input );

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame(
			array(
				'hour'  => '',
				'day'   => '',
				'week'  => '150',
				'month' => '500',
			),
			$result['settings']['pricing']['rates']
		);
	}

	/**
	 * "First hours" pricing is ignored, and cleared, unless renting by the hour.
	 */
	public function test_first_hours_only_apply_to_hourly_rentals(): void {
		$input                           = $this->valid_input();
		$input['pricing']['base_unit']   = 'day';
		$input['pricing']['first_hours'] = array(
			'hours' => 'x',
			'price' => '',
		);

		$result = $this->validate( $input );

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame(
			array(
				'hours' => 0,
				'price' => '',
			),
			$result['settings']['pricing']['first_hours']
		);
	}

	/**
	 * An empty submission reports the missing base price and falls back to safe values.
	 */
	public function test_empty_input(): void {
		$result = $this->validate( array() );

		$this->assertSame( array( 'pricing.rates.day' ), array_keys( $result['errors'] ) );
		$this->assertSame( 1, $result['settings']['units'] );
		$this->assertSame( 1, $result['settings']['rules']['min_duration']['value'] );
	}

	/**
	 * An hourly rental with no minimum unit given gets its minimum in hours; others in days.
	 */
	public function test_hourly_minimum_defaults_to_hours(): void {
		$input = $this->valid_input();
		unset( $input['rules']['min_duration'] );
		$this->assertSame(
			array(
				'value' => 1,
				'unit'  => 'hour',
			),
			$this->validate( $input )['settings']['rules']['min_duration']
		);

		$input['pricing']['base_unit']     = 'day';
		$input['pricing']['first_hours']   = array(
			'hours' => '',
			'price' => '',
		);
		$input['pricing']['rates']['hour'] = '';
		$this->assertSame( 'day', $this->validate( $input )['settings']['rules']['min_duration']['unit'] );
	}
}
