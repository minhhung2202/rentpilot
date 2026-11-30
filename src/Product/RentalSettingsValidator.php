<?php
/**
 * Validates rental settings.
 *
 * @package RentPilot
 */

namespace RentPilot\Product;

defined( 'ABSPATH' ) || exit;

/**
 * Turns submitted rental settings into a clean settings array plus a list of field errors.
 *
 * Input is expected to be unslashed, with decimals already normalized to a dot separator.
 * Error keys are dotted field paths such as `pricing.rates.day`, so each message can be shown
 * next to its field.
 */
final class RentalSettingsValidator {

	/**
	 * Field errors found by the last validate() call.
	 *
	 * @var array<string, string>
	 */
	private $errors = array();

	/**
	 * Validate submitted settings.
	 *
	 * @param array<string, mixed> $input Submitted settings.
	 * @return array{settings: array<string, mixed>, errors: array<string, string>}
	 */
	public function validate( array $input ): array {
		$this->errors = array();
		$defaults     = RentalSettings::defaults();

		$settings = array(
			'pricing'  => $this->pricing( (array) ( $input['pricing'] ?? array() ) ),
			'rules'    => $this->rules( (array) ( $input['rules'] ?? array() ), $defaults['rules'] ),
			'units'    => $this->integer( $input['units'] ?? 1, 'units', 1, 9999 ),
			'deposit'  => $this->deposit( (array) ( $input['deposit'] ?? array() ) ),
			'late_fee' => $this->late_fee( (array) ( $input['late_fee'] ?? array() ) ),
		);

		return array(
			'settings' => $settings,
			'errors'   => $this->errors,
		);
	}

	/**
	 * Pricing section.
	 *
	 * @param array<string, mixed> $input Submitted pricing.
	 * @return array<string, mixed>
	 */
	private function pricing( array $input ): array {
		$base_unit = $this->choice( $input['base_unit'] ?? '', array_keys( RentalSettings::UNIT_MINUTES ), 'pricing.base_unit', 'day' );

		// Only the base unit and longer units can have a price; shorter ones are hidden in the form and cleared here.
		$rates = array_fill_keys( array_keys( RentalSettings::UNIT_MINUTES ), '' );
		foreach ( RentalSettings::priced_units( $base_unit ) as $unit ) {
			$rates[ $unit ] = $this->decimal( $input['rates'][ $unit ] ?? '', "pricing.rates.{$unit}" );
		}
		if ( '' === $rates[ $base_unit ] && ! isset( $this->errors[ "pricing.rates.{$base_unit}" ] ) ) {
			$this->errors[ "pricing.rates.{$base_unit}" ] = __( 'Enter a price for the base rental unit.', 'rentpilot' );
		}

		// The starting package ("first hours") only applies to hourly rentals, where the hourly price is the base price.
		$first_hours = array(
			'hours' => 0,
			'price' => '',
		);
		if ( 'hour' === $base_unit ) {
			$first_hours = array(
				'hours' => $this->integer( $input['first_hours']['hours'] ?? 0, 'pricing.first_hours.hours', 0, 9999 ),
				'price' => $this->decimal( $input['first_hours']['price'] ?? '', 'pricing.first_hours.price' ),
			);
			if ( $first_hours['hours'] > 0 && '' === $first_hours['price'] && ! isset( $this->errors['pricing.first_hours.price'] ) ) {
				$this->errors['pricing.first_hours.price'] = __( 'Enter the starting package price.', 'rentpilot' );
			}
		}

		return array(
			'base_unit'   => $base_unit,
			'rates'       => $rates,
			'first_hours' => $first_hours,
			'tiers'       => $this->tiers( (array) ( $input['tiers'] ?? array() ) ),
		);
	}

	/**
	 * Duration discount tiers. Empty rows are dropped; the result is sorted by minimum length.
	 *
	 * @param array<int|string, mixed> $rows Submitted rows.
	 * @return list<array{min: int, discount: float}>
	 */
	private function tiers( array $rows ): array {
		$tiers = array();
		$seen  = array();

		foreach ( array_values( $rows ) as $index => $row ) {
			$row      = (array) $row;
			$min      = trim( (string) ( $row['min'] ?? '' ) );
			$discount = trim( (string) ( $row['discount'] ?? '' ) );
			if ( '' === $min && '' === $discount ) {
				continue;
			}

			$min_value      = $this->integer( $min, "pricing.tiers.{$index}.min", 2, 9999 );
			$discount_value = $this->decimal( $discount, "pricing.tiers.{$index}.discount" );

			if ( '' === $discount_value || (float) $discount_value <= 0 || (float) $discount_value >= 100 ) {
				$this->errors[ "pricing.tiers.{$index}.discount" ] = __( 'Enter a discount between 0 and 100 percent.', 'rentpilot' );
				continue;
			}
			if ( isset( $seen[ $min_value ] ) ) {
				$this->errors[ "pricing.tiers.{$index}.min" ] = __( 'Another discount already starts at this length.', 'rentpilot' );
				continue;
			}

			$seen[ $min_value ] = true;
			$tiers[]            = array(
				'min'      => $min_value,
				'discount' => (float) $discount_value,
			);
		}

		usort(
			$tiers,
			static function ( array $a, array $b ): int {
				return $a['min'] <=> $b['min'];
			}
		);

		return $tiers;
	}

	/**
	 * Booking rules section.
	 *
	 * @param array<string, mixed> $input    Submitted rules.
	 * @param array<string, mixed> $defaults Default rules.
	 * @return array<string, mixed>
	 */
	private function rules( array $input, array $defaults ): array {
		$units = array_keys( RentalSettings::UNIT_MINUTES );

		$rules = array(
			'min_duration'     => $this->duration( (array) ( $input['min_duration'] ?? array() ), 'rules.min_duration', $units, 1, $defaults['min_duration']['unit'] ),
			'max_duration'     => $this->duration( (array) ( $input['max_duration'] ?? array() ), 'rules.max_duration', $units, 0, $defaults['max_duration']['unit'] ),
			'buffer'           => $this->duration( (array) ( $input['buffer'] ?? array() ), 'rules.buffer', RentalSettings::SHORT_UNITS, 0, $defaults['buffer']['unit'] ),
			'lead_time'        => $this->duration( (array) ( $input['lead_time'] ?? array() ), 'rules.lead_time', RentalSettings::SHORT_UNITS, 0, $defaults['lead_time']['unit'] ),
			'max_advance_days' => $this->integer( $input['max_advance_days'] ?? 0, 'rules.max_advance_days', 0, 3650 ),
		);

		$max_minutes = RentalSettings::to_minutes( $rules['max_duration'] );
		if ( $max_minutes > 0 && $max_minutes < RentalSettings::to_minutes( $rules['min_duration'] ) && ! isset( $this->errors['rules.max_duration'] ) ) {
			$this->errors['rules.max_duration'] = __( 'The maximum rental length must be longer than the minimum.', 'rentpilot' );
		}

		$lead_minutes = RentalSettings::to_minutes( $rules['lead_time'] );
		if ( $rules['max_advance_days'] > 0 && $rules['max_advance_days'] * 1440 < $lead_minutes && ! isset( $this->errors['rules.max_advance_days'] ) ) {
			$this->errors['rules.max_advance_days'] = __( 'Customers must be able to book further ahead than the minimum notice.', 'rentpilot' );
		}

		return $rules;
	}

	/**
	 * Deposit section.
	 *
	 * @param array<string, mixed> $input Submitted deposit.
	 * @return array{type: string, amount: string}
	 */
	private function deposit( array $input ): array {
		$type   = $this->choice( $input['type'] ?? 'none', RentalSettings::DEPOSIT_TYPES, 'deposit.type', 'none' );
		$amount = $this->decimal( $input['amount'] ?? '', 'deposit.amount' );

		if ( 'none' === $type ) {
			unset( $this->errors['deposit.amount'] );
			return array(
				'type'   => 'none',
				'amount' => '',
			);
		}
		if ( '' === $amount || (float) $amount <= 0 ) {
			$this->errors['deposit.amount'] = __( 'Enter a deposit amount greater than zero.', 'rentpilot' );
		} elseif ( 'percent' === $type && (float) $amount > 100 ) {
			$this->errors['deposit.amount'] = __( 'A percentage deposit cannot be more than 100%.', 'rentpilot' );
		}

		return array(
			'type'   => $type,
			'amount' => $amount,
		);
	}

	/**
	 * Late fee section.
	 *
	 * @param array<string, mixed> $input Submitted late fee.
	 * @return array{type: string, amount: string, grace_minutes: int}
	 */
	private function late_fee( array $input ): array {
		$type   = $this->choice( $input['type'] ?? 'none', RentalSettings::LATE_FEE_TYPES, 'late_fee.type', 'none' );
		$amount = $this->decimal( $input['amount'] ?? '', 'late_fee.amount' );
		$grace  = $this->integer( $input['grace_minutes'] ?? 0, 'late_fee.grace_minutes', 0, 10080 );

		if ( 'none' === $type ) {
			unset( $this->errors['late_fee.amount'], $this->errors['late_fee.grace_minutes'] );
			return array(
				'type'          => 'none',
				'amount'        => '',
				'grace_minutes' => 0,
			);
		}
		if ( '' === $amount || (float) $amount <= 0 ) {
			$this->errors['late_fee.amount'] = __( 'Enter a late fee greater than zero.', 'rentpilot' );
		}

		return array(
			'type'          => $type,
			'amount'        => $amount,
			'grace_minutes' => $grace,
		);
	}

	/**
	 * A duration: a whole number and a unit.
	 *
	 * @param array<string, mixed> $input        Submitted value and unit.
	 * @param string               $field        Field path.
	 * @param string[]             $units        Allowed units.
	 * @param int                  $min          Smallest allowed value.
	 * @param string               $default_unit Unit used when the submitted one is not allowed.
	 * @return array{value: int, unit: string}
	 */
	private function duration( array $input, string $field, array $units, int $min, string $default_unit ): array {
		return array(
			'value' => $this->integer( $input['value'] ?? $min, "{$field}.value", $min, 9999 ),
			'unit'  => $this->choice( $input['unit'] ?? '', $units, "{$field}.unit", $default_unit ),
		);
	}

	/**
	 * A whole number in a range. Records an error and returns the minimum when invalid.
	 *
	 * @param mixed  $value Submitted value.
	 * @param string $field Field path.
	 * @param int    $min   Smallest allowed value.
	 * @param int    $max   Largest allowed value.
	 * @return int
	 */
	private function integer( $value, string $field, int $min, int $max ): int {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			$value = (string) $min;
		}
		if ( ! preg_match( '/^\d+$/', $value ) || (int) $value < $min || (int) $value > $max ) {
			$this->errors[ $field ] = sprintf(
				/* translators: 1: smallest allowed number, 2: largest allowed number. */
				__( 'Enter a whole number from %1$d to %2$d.', 'rentpilot' ),
				$min,
				$max
			);
			return $min;
		}
		return (int) $value;
	}

	/**
	 * A non-negative decimal as a string, or '' when empty. Records an error when invalid.
	 *
	 * @param mixed  $value Submitted value, with a dot as decimal separator.
	 * @param string $field Field path.
	 * @return string
	 */
	private function decimal( $value, string $field ): string {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^\d+(\.\d+)?$/', $value ) ) {
			$this->errors[ $field ] = __( 'Enter a number of zero or more, without currency symbols.', 'rentpilot' );
			return '';
		}
		return $value;
	}

	/**
	 * One of a list of allowed values. A missing value falls back silently; an unknown one records an error.
	 *
	 * @param mixed    $value    Submitted value.
	 * @param string[] $allowed  Allowed values.
	 * @param string   $field    Field path.
	 * @param string   $fallback Value used when the submitted one is not allowed.
	 * @return string
	 */
	private function choice( $value, array $allowed, string $field, string $fallback ): string {
		$value = (string) $value;
		if ( '' === $value ) {
			return $fallback;
		}
		if ( in_array( $value, $allowed, true ) ) {
			return $value;
		}
		$this->errors[ $field ] = __( 'Choose one of the listed options.', 'rentpilot' );
		return $fallback;
	}
}
