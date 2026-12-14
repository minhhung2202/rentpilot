<?php
/**
 * Rental price calculation.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

use RentPilot\Product\RentalSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Works out the price of a rental from a product's rental settings.
 *
 * The customer always pays the cheapest of these, never a combination of discounts:
 *
 * - Base unit only: the length in base units times the base rate. Hourly rentals are charged
 *   for the exact time (2 hours 30 minutes is 2.5 hours); days, weeks and months are rounded
 *   up to whole units. Hourly rentals with a starting package pay the package price for the
 *   first hours (also when the rental is shorter) plus the hourly rate after it. A duration
 *   discount, if one applies, is taken off this price only.
 * - Longer units: any mix of the offered longer units (week, month…) and base units, such as
 *   1 week + 2 days, or one more longer unit when that is cheaper than the remainder.
 *
 * When the period is known, add-ons may then add price adjustments for the dates rented (such
 * as a weekend surcharge) through `rentpilot_price_adjustments`.
 *
 * Extras chosen with the rental (such as a helmet) are priced by add-ons through
 * `rentpilot_extra_lines`, after the rental price: no discount applies to them, and the
 * deposit is worked out on the rental price alone.
 */
final class PriceCalculator {

	/**
	 * Decimals prices are rounded to.
	 *
	 * @var int
	 */
	private $decimals;

	/**
	 * Create a calculator.
	 *
	 * @param int $decimals Decimals prices are rounded to.
	 */
	public function __construct( int $decimals = 2 ) {
		$this->decimals = max( 0, $decimals );
	}

	/**
	 * A calculator using the store's price decimals.
	 *
	 * @return self
	 */
	public static function for_store(): self {
		return new self( wc_get_price_decimals() );
	}

	/**
	 * Price and deposit of a rental, or null when the product has no base price.
	 *
	 * @param array<string, mixed> $settings Rental settings (as returned by RentalSettings::get()).
	 * @param int                  $minutes  Billed length in minutes.
	 * @param int                  $quantity Number of items rented.
	 * @param RentalPeriod|null    $period   Dates rented, when known. Needed for adjustments by date.
	 * @param string[]             $extras   Keys of the extras chosen (see Extras::selection()); extras the
	 *                                       product does not offer are left out (since 1.1.0).
	 * @return Quote|null
	 */
	public function quote( array $settings, int $minutes, int $quantity = 1, ?RentalPeriod $period = null, array $extras = array() ): ?Quote {
		$pricing   = (array) ( $settings['pricing'] ?? array() );
		$base_unit = (string) ( $pricing['base_unit'] ?? '' );
		$rates     = $this->offered_rates( $pricing, $base_unit );

		if ( $minutes <= 0 || $quantity <= 0 || ! isset( $rates[ $base_unit ] ) ) {
			return null;
		}

		$base_units = self::count( $minutes, $base_unit );
		$package    = $this->package( $pricing, $base_unit );

		/**
		 * Filters the long-rental discount of a rental, in percent off its price in base units. A
		 * discount never stacks on longer-unit prices: the cheaper of the two is charged.
		 *
		 * @since 1.0.0
		 *
		 * @param float                $discount   Discount in percent. Default 0.
		 * @param array<string, mixed> $settings   Rental settings.
		 * @param float                $base_units Length in base units.
		 */
		$discount     = min( 100.0, max( 0.0, (float) apply_filters( 'rentpilot_length_discount', 0.0, $settings, $base_units ) ) );
		$base_only    = $this->base_mix( $base_units, $base_unit, $rates[ $base_unit ], $package );
		$discounted   = $base_only['price'] * ( 1 - $discount / 100 );
		$longer_units = $this->cheapest_mix( $minutes, array_reverse( array_keys( $rates ) ), $rates, $package );

		if ( $discount > 0 && $discounted < $longer_units['price'] ) {
			$price = $discounted;
			$mix   = $base_only;
		} else {
			$price    = $longer_units['price'];
			$mix      = $longer_units;
			$discount = 0.0;
		}

		$breakdown = array(
			'package'     => $mix['package'] ? $package : null,
			'units'       => array(),
			'adjustments' => array(),
		);
		foreach ( $mix['units'] as $unit => $count ) {
			$breakdown['units'][] = array(
				'unit'  => $unit,
				'count' => $count,
				'rate'  => $rates[ $unit ],
			);
		}

		if ( null !== $period ) {
			/**
			 * Filters the price adjustments of a rental for the dates it covers, such as a weekend
			 * surcharge or a low-season discount. Runs after the long-rental discount. Each
			 * adjustment is an amount for one item, added to the price; a negative amount lowers it.
			 * An adjustment may also have a `rate`, a price per unit (such as a fixed daily price):
			 * `{rate}` in its label is then replaced with that rate shown like the unit rates of the
			 * price lines (with or without tax as the screen shows prices, in the store currency).
			 *
			 * @since 1.1.0
			 *
			 * @param list<array{label: string, amount: float, rate?: float}> $adjustments Adjustments. Default none.
			 * @param array<string, mixed>                      $settings    Rental settings.
			 * @param RentalPeriod                              $period      Dates rented.
			 * @param float                                     $price       Price of one item so far, after the discount.
			 * @param array<string, mixed>                      $context     Billed `minutes`, `base_units`, `discount`
			 *                                                               (percent) and the `breakdown` (package, units).
			 */
			$adjustments              = apply_filters(
				'rentpilot_price_adjustments',
				array(),
				$settings,
				$period,
				$price,
				array(
					'minutes'    => $minutes,
					'base_units' => $base_units,
					'discount'   => $discount,
					'breakdown'  => $breakdown,
				)
			);
			$breakdown['adjustments'] = self::clean_adjustments( $adjustments );
			$price                   += array_sum( array_column( $breakdown['adjustments'], 'amount' ) );
		}

		/**
		 * Filters the rental price of a rental, before rounding and before the deposit is worked out.
		 * The result is split evenly over the items and rounded per item, so that a cart line
		 * (item price × quantity) always matches the quote.
		 *
		 * @since 1.0.0
		 *
		 * @param float                $price    Rental price for all items.
		 * @param array<string, mixed> $settings Rental settings.
		 * @param int                  $minutes  Billed length in minutes.
		 * @param int                  $quantity Number of items rented.
		 * @param RentalPeriod|null    $period   Dates rented, when known (since 1.1.0).
		 */
		$price = (float) apply_filters( 'rentpilot_rental_price', max( 0.0, $price ) * $quantity, $settings, $minutes, $quantity, $period );

		// Rounded per item, so a cart line (item price × quantity) always matches the quote.
		$per_item = $this->money( max( 0.0, $price ) / $quantity );
		$rental   = round( $per_item * $quantity, $this->decimals );

		$breakdown['extras'] = $this->extra_lines( $settings, $extras, $minutes, $quantity, $period, $per_item );
		$extras_per_item     = array_sum( array_column( $breakdown['extras'], 'amount' ) );

		/**
		 * Filters the security deposit of one item. RentPilot itself charges none.
		 *
		 * @since 1.0.0
		 *
		 * @param float                $deposit  Deposit of one item.
		 * @param array<string, mixed> $settings Rental settings.
		 * @param float                $per_item Rental price of one item, without extras.
		 * @param array<string, mixed> $context  `extras`: price of the extras of one item (since 1.1.0).
		 */
		$deposit = max( 0.0, (float) apply_filters( 'rentpilot_deposit', 0.0, $settings, $per_item, array( 'extras' => $extras_per_item ) ) );
		$deposit = round( $this->money( $deposit ) * $quantity, $this->decimals );

		return new Quote( $rental, $deposit, $base_units, $discount, $breakdown, round( $extras_per_item * $quantity, $this->decimals ) );
	}

	/**
	 * Price lines of every extra the product offers, chosen or not, for one item: what each one
	 * would cost with this rental, so the booking form can show it next to every extra. Priced
	 * through `rentpilot_extra_lines` like the chosen ones; quotes and totals are not changed.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @param int                  $minutes  Billed length in minutes.
	 * @param int                  $quantity Number of items rented.
	 * @param RentalPeriod|null    $period   Dates rented, when known.
	 * @param float                $per_item Rental price of one item.
	 * @return list<array{key: string, label: string, amount: float, rate?: float, meta?: array<string, scalar>}>
	 */
	public function offered_extra_lines( array $settings, int $minutes, int $quantity, ?RentalPeriod $period, float $per_item ): array {
		return $this->extra_lines( $settings, array_keys( Extras::definitions( $settings ) ), $minutes, max( 1, $quantity ), $period, $per_item );
	}

	/**
	 * Price lines of the chosen extras, for one item, each rounded to the price decimals.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @param string[]             $keys     Chosen extra keys.
	 * @param int                  $minutes  Billed length in minutes.
	 * @param int                  $quantity Number of items rented.
	 * @param RentalPeriod|null    $period   Dates rented, when known.
	 * @param float                $per_item Rental price of one item.
	 * @return list<array{key: string, label: string, amount: float, rate?: float, meta?: array<string, scalar>}>
	 */
	private function extra_lines( array $settings, array $keys, int $minutes, int $quantity, ?RentalPeriod $period, float $per_item ): array {
		$keys = Extras::keys( $keys );
		if ( array() === $keys ) {
			return array();
		}
		$chosen = array_intersect_key( Extras::definitions( $settings ), array_flip( $keys ) );
		if ( array() === $chosen ) {
			return array();
		}

		/**
		 * Filters the price lines of the extras chosen with a rental. Return one line per extra:
		 * its `key`, a `label` for customers (such as "Helmet ({rate} / day × 3 days)"), and the
		 * `amount` for one item, which is charged once per item rented. Optional: a `rate` (a
		 * price per unit, shown in place of `{rate}` like the unit rates of the price lines) and
		 * `meta`, plain values kept with the order item (such as the unit price and how it is
		 * charged), so later changes to the product do not change past orders. Lines for extras
		 * that were not chosen, or with an amount below 0, are left out.
		 *
		 * @since 1.1.0
		 *
		 * @param list<array<string, mixed>>           $lines    Lines. Default none: RentPilot does not price extras.
		 * @param array<string, array<string, mixed>>  $chosen   Chosen extras, keyed by key (see `rentpilot_rental_extras`).
		 * @param array<string, mixed>                 $settings Rental settings.
		 * @param RentalPeriod|null                    $period   Dates rented, when known.
		 * @param array<string, mixed>                 $context  Billed `minutes`, `quantity` and the rental price
		 *                                                       of one item (`price`).
		 */
		$filtered = apply_filters(
			'rentpilot_extra_lines',
			array(),
			$chosen,
			$settings,
			$period,
			array(
				'minutes'  => $minutes,
				'quantity' => $quantity,
				'price'    => $per_item,
			)
		);
		return $this->clean_extra_lines( $filtered, $chosen );
	}

	/**
	 * Extra lines from the filter that can be used, in the order of the chosen extras: one per
	 * chosen extra, with an amount of 0 or more rounded to the price decimals.
	 *
	 * @param mixed                               $filtered Filtered lines.
	 * @param array<string, array<string, mixed>> $chosen   Chosen extras, keyed by key.
	 * @return list<array{key: string, label: string, amount: float, rate?: float, meta?: array<string, scalar>}>
	 */
	private function clean_extra_lines( $filtered, array $chosen ): array {
		$lines = array();
		foreach ( (array) $filtered as $line ) {
			$key = is_array( $line ) && is_string( $line['key'] ?? null ) ? $line['key'] : '';
			if ( ! isset( $chosen[ $key ] ) || isset( $lines[ $key ] ) || ! is_numeric( $line['amount'] ?? null ) ) {
				continue;
			}
			$amount = $this->money( (float) $line['amount'] );
			if ( ! is_finite( $amount ) || $amount < 0 ) {
				continue;
			}
			$label = is_scalar( $line['label'] ?? null ) ? trim( (string) $line['label'] ) : '';
			$clean = array(
				'key'    => $key,
				'label'  => '' === $label ? (string) $chosen[ $key ]['label'] : $label,
				'amount' => $amount,
			);
			if ( is_numeric( $line['rate'] ?? null ) && is_finite( (float) $line['rate'] ) ) {
				$clean['rate'] = (float) $line['rate'];
			}
			$meta = array_filter( (array) ( $line['meta'] ?? array() ), 'is_scalar' );
			if ( array() !== $meta ) {
				$clean['meta'] = $meta;
			}
			$lines[ $key ] = $clean;
		}

		// In the product's order, whatever order the filter returned them in.
		$ordered = array();
		foreach ( array_keys( $chosen ) as $key ) {
			if ( isset( $lines[ $key ] ) ) {
				$ordered[] = $lines[ $key ];
			}
		}
		return $ordered;
	}

	/**
	 * Adjustments from the filter that can be used: a label and a finite, non-zero amount, with
	 * the rate when it is a finite number.
	 *
	 * @param mixed $adjustments Filtered adjustments.
	 * @return list<array{label: string, amount: float, rate?: float}>
	 */
	private static function clean_adjustments( $adjustments ): array {
		$clean = array();
		foreach ( (array) $adjustments as $adjustment ) {
			if ( ! is_array( $adjustment ) || ! is_numeric( $adjustment['amount'] ?? null ) ) {
				continue;
			}
			$label  = trim( (string) ( $adjustment['label'] ?? '' ) );
			$amount = round( (float) $adjustment['amount'], 8 );
			if ( '' === $label || ! is_finite( $amount ) || 0.0 === $amount ) {
				continue;
			}
			$item = array(
				'label'  => $label,
				'amount' => $amount,
			);
			if ( is_numeric( $adjustment['rate'] ?? null ) && is_finite( (float) $adjustment['rate'] ) ) {
				$item['rate'] = (float) $adjustment['rate'];
			}
			$clean[] = $item;
		}
		return $clean;
	}

	/**
	 * An amount rounded to the price decimals. Float noise is cut off first, so an amount that is
	 * exactly half a cent (such as 1.5 hours × 1.15 = 1.725) rounds up as it should.
	 *
	 * @param float $amount Amount.
	 * @return float
	 */
	private function money( float $amount ): float {
		return round( round( $amount, 8 ), $this->decimals );
	}

	/**
	 * Length in a unit: exact for hours, rounded up to whole units for days, weeks and months.
	 *
	 * @param int    $minutes Length in minutes.
	 * @param string $unit    Unit.
	 * @return float
	 */
	private static function count( int $minutes, string $unit ): float {
		$length = RentalSettings::UNIT_MINUTES[ $unit ];
		return 'hour' === $unit ? $minutes / $length : (float) ceil( $minutes / $length );
	}

	/**
	 * A unit count as stored in the breakdown: hours keep their fraction, other units are whole.
	 *
	 * @param string $unit  Unit.
	 * @param float  $count Count.
	 * @return int|float
	 */
	private static function stored_count( string $unit, float $count ) {
		return 'hour' === $unit ? $count : (int) round( $count );
	}

	/**
	 * Rates that are offered (non-empty, positive or zero) for the base unit and longer units, shortest first.
	 *
	 * @param array<string, mixed> $pricing   Pricing settings.
	 * @param string               $base_unit Base unit.
	 * @return array<string, float>
	 */
	private function offered_rates( array $pricing, string $base_unit ): array {
		if ( ! isset( RentalSettings::UNIT_MINUTES[ $base_unit ] ) ) {
			return array();
		}

		$stored = (array) ( $pricing['rates'] ?? array() );
		$rates  = array();
		foreach ( RentalSettings::priced_units( $base_unit ) as $unit ) {
			$rate = $stored[ $unit ] ?? '';
			if ( is_numeric( $rate ) && (float) $rate >= 0 ) {
				$rates[ $unit ] = (float) $rate;
			}
		}
		return $rates;
	}

	/**
	 * The starting package of an hourly rental.
	 *
	 * @param array<string, mixed> $pricing   Pricing settings.
	 * @param string               $base_unit Base unit.
	 * @return array{hours: int, price: float}|null
	 */
	private function package( array $pricing, string $base_unit ): ?array {
		$first = (array) ( $pricing['first_hours'] ?? array() );
		$hours = (int) ( $first['hours'] ?? 0 );
		$price = $first['price'] ?? '';

		if ( 'hour' !== $base_unit || $hours <= 0 || ! is_numeric( $price ) ) {
			return null;
		}
		return array(
			'hours' => $hours,
			'price' => (float) $price,
		);
	}

	/**
	 * Price of a number of base units, with the starting package when given.
	 *
	 * @param float                                $units     Base units (hours may have a fraction).
	 * @param string                               $base_unit Base unit.
	 * @param float                                $rate      Base rate.
	 * @param array{hours: int, price: float}|null $package   Starting package.
	 * @return array{price: float, package: bool, units: array<string, int|float>}
	 */
	private function base_mix( float $units, string $base_unit, float $rate, ?array $package ): array {
		if ( null === $package ) {
			return array(
				'price'   => $units * $rate,
				'package' => false,
				'units'   => array( $base_unit => self::stored_count( $base_unit, $units ) ),
			);
		}

		$extra = max( 0.0, $units - $package['hours'] );
		return array(
			'price'   => $package['price'] + $extra * $rate,
			'package' => true,
			'units'   => $extra > 0 ? array( $base_unit => self::stored_count( $base_unit, $extra ) ) : array(),
		);
	}

	/**
	 * Cheapest way to price a length using the offered units, longest unit first.
	 *
	 * The starting package only counts when the rental is priced in base units alone; once a
	 * longer unit is used, leftover hours are charged at the hourly rate.
	 *
	 * @param int                                  $minutes Length left to price, in minutes.
	 * @param string[]                             $units   Offered units, longest first; the base unit is last.
	 * @param array<string, float>                 $rates   Offered rates.
	 * @param array{hours: int, price: float}|null $package Starting package, or null.
	 * @return array{price: float, package: bool, units: array<string, int|float>} Price and the units it is made of.
	 */
	private function cheapest_mix( int $minutes, array $units, array $rates, ?array $package ): array {
		$unit   = $units[0];
		$length = RentalSettings::UNIT_MINUTES[ $unit ];

		if ( 1 === count( $units ) ) {
			return $this->base_mix( self::count( $minutes, $unit ), $unit, $rates[ $unit ], $package );
		}

		$shorter = array_slice( $units, 1 );
		$count   = intdiv( $minutes, $length );
		$rest    = $minutes - $count * $length;

		// Not using this unit at all.
		$best = $this->cheapest_mix( $minutes, $shorter, $rates, $package );

		if ( 0 === $rest ) {
			return $this->cheaper( $best, $this->only( $unit, $count, $rates[ $unit ] ) );
		}

		// Rounding up to one more of this unit.
		$best = $this->cheaper( $best, $this->only( $unit, $count + 1, $rates[ $unit ] ) );

		// Whole units of this length, the rest in shorter units.
		if ( $count > 0 ) {
			$rest_mix = $this->cheapest_mix( $rest, $shorter, $rates, null );
			$best     = $this->cheaper(
				$best,
				array(
					'price'   => $count * $rates[ $unit ] + $rest_mix['price'],
					'package' => false,
					'units'   => array( $unit => $count ) + $rest_mix['units'],
				)
			);
		}

		return $best;
	}

	/**
	 * A price made of one unit only.
	 *
	 * @param string $unit  Unit.
	 * @param int    $count Count.
	 * @param float  $rate  Rate.
	 * @return array{price: float, package: bool, units: array<string, int|float>}
	 */
	private function only( string $unit, int $count, float $rate ): array {
		return array(
			'price'   => $count * $rate,
			'package' => false,
			'units'   => array( $unit => $count ),
		);
	}

	/**
	 * The cheaper of two prices; the first one on a tie.
	 *
	 * @param array{price: float, package: bool, units: array<string, int|float>} $current   Current best.
	 * @param array{price: float, package: bool, units: array<string, int|float>} $candidate Candidate.
	 * @return array{price: float, package: bool, units: array<string, int|float>}
	 */
	private function cheaper( array $current, array $candidate ): array {
		return $candidate['price'] < $current['price'] ? $candidate : $current;
	}
}
