<?php
/**
 * Price quote for a rental.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Rental price, extras and deposit for a period and quantity, rounded to the store's decimals.
 */
final class Quote {

	/**
	 * Rental price.
	 *
	 * @var float
	 */
	private $rental;

	/**
	 * Security deposit.
	 *
	 * @var float
	 */
	private $deposit;

	/**
	 * Billed length in base units (hours, days, weeks or months); hours may have a fraction.
	 *
	 * @var float
	 */
	private $base_units;

	/**
	 * Duration discount applied, in percent; 0 when none won.
	 *
	 * @var float
	 */
	private $discount;

	/**
	 * What the price per item is made of: units before the discount, then adjustments by date.
	 *
	 * @var array{package: array{hours: int, price: float}|null, units: list<array{unit: string, count: int|float, rate: float}>, adjustments?: list<array{label: string, amount: float, rate?: float}>, extras?: list<array{key: string, label: string, amount: float, rate?: float, meta?: array<string, scalar>}>}
	 */
	private $breakdown;

	/**
	 * Price of the extras for all items.
	 *
	 * @var float
	 */
	private $extras_total;

	/**
	 * Create a quote.
	 *
	 * @param float                                                                                                                                                                                                                                                                                                     $rental     Rental price.
	 * @param float                                                                                                                                                                                                                                                                                                     $deposit    Security deposit.
	 * @param float                                                                                                                                                                                                                                                                                                     $base_units Billed length in base units.
	 * @param float                                                                                                                                                                                                                                                                                                     $discount   Duration discount applied, in percent.
	 * @param array{package: array{hours: int, price: float}|null, units: list<array{unit: string, count: int|float, rate: float}>, adjustments?: list<array{label: string, amount: float, rate?: float}>, extras?: list<array{key: string, label: string, amount: float, rate?: float, meta?: array<string, scalar>}>} $breakdown What the price per item is made of, before the discount.
	 * @param float                                                                                                                                                                                                                                                                                                     $extras_total Price of the extras for all items (since 1.1.0).
	 */
	public function __construct( float $rental, float $deposit, float $base_units, float $discount, array $breakdown = array(
		'package' => null,
		'units'   => array(),
	), float $extras_total = 0.0 ) {
		$this->rental       = $rental;
		$this->deposit      = $deposit;
		$this->base_units   = $base_units;
		$this->discount     = $discount;
		$this->breakdown    = $breakdown;
		$this->extras_total = $extras_total;
	}

	/**
	 * What the price per item is made of: the starting package (if used) and a count of each
	 * unit, such as 1 week and 2 days, before the discount; then any adjustments for the dates
	 * rented (amounts per item, added after the discount).
	 *
	 * @return array{package: array{hours: int, price: float}|null, units: list<array{unit: string, count: int|float, rate: float}>, adjustments?: list<array{label: string, amount: float, rate?: float}>, extras?: list<array{key: string, label: string, amount: float, rate?: float, meta?: array<string, scalar>}>}
	 */
	public function breakdown(): array {
		return $this->breakdown;
	}

	/**
	 * Adjustments for the dates rented, such as a weekend surcharge: amounts per item, with the
	 * rate per unit for a fixed price.
	 *
	 * @return list<array{label: string, amount: float, rate?: float}>
	 */
	public function adjustments(): array {
		return (array) ( $this->breakdown['adjustments'] ?? array() );
	}

	/**
	 * Extras of the rental, such as a helmet: the price of each for one item, with the rate per
	 * unit when it has one, and any details the add-on keeps on it (`meta`).
	 *
	 * @since 1.1.0
	 *
	 * @return list<array{key: string, label: string, amount: float, rate?: float, meta?: array<string, scalar>}>
	 */
	public function extras(): array {
		return (array) ( $this->breakdown['extras'] ?? array() );
	}

	/**
	 * Price of the extras for all items.
	 *
	 * @since 1.1.0
	 *
	 * @return float
	 */
	public function extras_total(): float {
		return $this->extras_total;
	}

	/**
	 * Rental price, without the extras.
	 *
	 * @return float
	 */
	public function rental(): float {
		return $this->rental;
	}

	/**
	 * Price of the cart line: the rental price plus the extras, without the deposit.
	 *
	 * @since 1.1.0
	 *
	 * @return float
	 */
	public function price(): float {
		return $this->rental + $this->extras_total;
	}

	/**
	 * Security deposit.
	 *
	 * @return float
	 */
	public function deposit(): float {
		return $this->deposit;
	}

	/**
	 * Rental price plus extras and deposit.
	 *
	 * @return float
	 */
	public function total(): float {
		return $this->price() + $this->deposit;
	}

	/**
	 * Billed length in base units; hours may have a fraction (2.5 for 2 hours 30 minutes).
	 *
	 * @return float
	 */
	public function base_units(): float {
		return $this->base_units;
	}

	/**
	 * Duration discount applied, in percent; 0 when the price did not come from a discount.
	 *
	 * @return float
	 */
	public function discount(): float {
		return $this->discount;
	}

	/**
	 * The quote as an array, for APIs and templates.
	 *
	 * @return array{rental: float, extras: float, deposit: float, total: float, base_units: float, discount: float}
	 */
	public function to_array(): array {
		return array(
			'rental'     => $this->rental,
			'extras'     => $this->extras_total,
			'deposit'    => $this->deposit,
			'total'      => $this->total(),
			'base_units' => $this->base_units,
			'discount'   => $this->discount,
		);
	}
}
