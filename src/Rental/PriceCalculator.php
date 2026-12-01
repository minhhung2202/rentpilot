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
 * - Base unit only: the length rounded up to whole base units, times the base rate. Hourly
 *   rentals with a starting package pay the package price for the first hours (also when the
 *   rental is shorter) plus the hourly rate after it. A duration discount, if one applies,
 *   is taken off this price only.
 * - Longer units: any mix of the offered longer units (week, month…) and base units, such as
 *   1 week + 2 days, or one more longer unit when that is cheaper than the remainder.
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
	 * @return Quote|null
	 */
	public function quote( array $settings, int $minutes, int $quantity = 1 ): ?Quote {
		$pricing   = (array) ( $settings['pricing'] ?? array() );
		$base_unit = (string) ( $pricing['base_unit'] ?? '' );
		$rates     = $this->offered_rates( $pricing, $base_unit );

		if ( $minutes <= 0 || $quantity <= 0 || ! isset( $rates[ $base_unit ] ) ) {
			return null;
		}

		$base_units = (int) ceil( $minutes / RentalSettings::UNIT_MINUTES[ $base_unit ] );
		$package    = $this->package( $pricing, $base_unit );

		$discount     = $this->tier_discount( (array) ( $pricing['tiers'] ?? array() ), $base_units );
		$base_only    = $this->base_price( $base_units, $rates[ $base_unit ], $package );
		$discounted   = $base_only * ( 1 - $discount / 100 );
		$longer_units = $this->cheapest_mix( $minutes, array_reverse( array_keys( $rates ) ), $rates, $package );

		if ( $discount > 0 && $discounted < $longer_units ) {
			$price = $discounted;
		} else {
			$price    = $longer_units;
			$discount = 0.0;
		}

		/**
		 * Filters the rental price of a rental, before rounding and before the deposit is worked out.
		 *
		 * @since 0.1.0
		 *
		 * @param float                $price    Rental price for all items.
		 * @param array<string, mixed> $settings Rental settings.
		 * @param int                  $minutes  Billed length in minutes.
		 * @param int                  $quantity Number of items rented.
		 */
		$price = (float) apply_filters( 'rentpilot_rental_price', $price * $quantity, $settings, $minutes, $quantity );

		$rental  = round( max( 0.0, $price ), $this->decimals );
		$deposit = round( $this->deposit( (array) ( $settings['deposit'] ?? array() ), $rental, $quantity ), $this->decimals );

		return new Quote( $rental, $deposit, $base_units, $discount );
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
	 * @param int                                  $units   Base units.
	 * @param float                                $rate    Base rate.
	 * @param array{hours: int, price: float}|null $package Starting package.
	 * @return float
	 */
	private function base_price( int $units, float $rate, ?array $package ): float {
		if ( null === $package ) {
			return $units * $rate;
		}
		return $package['price'] + max( 0, $units - $package['hours'] ) * $rate;
	}

	/**
	 * Cheapest price of a length using the offered units, longest unit first.
	 *
	 * The starting package only counts when the rental is priced in base units alone; once a
	 * longer unit is used, leftover hours are charged at the hourly rate.
	 *
	 * @param int                                  $minutes Length left to price, in minutes.
	 * @param string[]                             $units   Offered units, longest first; the base unit is last.
	 * @param array<string, float>                 $rates   Offered rates.
	 * @param array{hours: int, price: float}|null $package Starting package, or null.
	 * @return float
	 */
	private function cheapest_mix( int $minutes, array $units, array $rates, ?array $package ): float {
		$unit   = $units[0];
		$length = RentalSettings::UNIT_MINUTES[ $unit ];

		if ( 1 === count( $units ) ) {
			return $this->base_price( (int) ceil( $minutes / $length ), $rates[ $unit ], $package );
		}

		$shorter = array_slice( $units, 1 );
		$count   = intdiv( $minutes, $length );
		$rest    = $minutes - $count * $length;

		// Not using this unit at all.
		$best = $this->cheapest_mix( $minutes, $shorter, $rates, $package );

		if ( 0 === $rest ) {
			return min( $best, $count * $rates[ $unit ] );
		}

		// Rounding up to one more of this unit.
		$best = min( $best, ( $count + 1 ) * $rates[ $unit ] );

		// Whole units of this length, the rest in shorter units.
		if ( $count > 0 ) {
			$best = min( $best, $count * $rates[ $unit ] + $this->cheapest_mix( $rest, $shorter, $rates, null ) );
		}

		return $best;
	}

	/**
	 * Duration discount for a length: the tier with the highest minimum the length reaches.
	 *
	 * @param array<int, mixed> $tiers      Tiers (min in base units, discount in percent).
	 * @param int               $base_units Length in base units.
	 * @return float Discount in percent, 0 when none applies.
	 */
	private function tier_discount( array $tiers, int $base_units ): float {
		$best_min = 0;
		$discount = 0.0;
		foreach ( $tiers as $tier ) {
			$min = (int) ( $tier['min'] ?? 0 );
			if ( $min > 0 && $min <= $base_units && $min > $best_min ) {
				$best_min = $min;
				$discount = min( 100.0, max( 0.0, (float) ( $tier['discount'] ?? 0 ) ) );
			}
		}
		return $discount;
	}

	/**
	 * Security deposit: a fixed amount per item, or a percentage of the rental price.
	 *
	 * @param array<string, mixed> $deposit  Deposit settings.
	 * @param float                $rental   Rental price for all items.
	 * @param int                  $quantity Number of items.
	 * @return float
	 */
	private function deposit( array $deposit, float $rental, int $quantity ): float {
		$amount = $deposit['amount'] ?? '';
		if ( ! is_numeric( $amount ) ) {
			return 0.0;
		}

		switch ( $deposit['type'] ?? 'none' ) {
			case 'fixed':
				return (float) $amount * $quantity;
			case 'percent':
				return $rental * (float) $amount / 100;
			default:
				return 0.0;
		}
	}
}
