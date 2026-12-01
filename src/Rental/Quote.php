<?php
/**
 * Price quote for a rental.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Rental price and deposit for a period and quantity, rounded to the store's decimals.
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
	 * Billed length in base units (hours, days, weeks or months).
	 *
	 * @var int
	 */
	private $base_units;

	/**
	 * Duration discount applied, in percent; 0 when none won.
	 *
	 * @var float
	 */
	private $discount;

	/**
	 * Create a quote.
	 *
	 * @param float $rental     Rental price.
	 * @param float $deposit    Security deposit.
	 * @param int   $base_units Billed length in base units.
	 * @param float $discount   Duration discount applied, in percent.
	 */
	public function __construct( float $rental, float $deposit, int $base_units, float $discount ) {
		$this->rental     = $rental;
		$this->deposit    = $deposit;
		$this->base_units = $base_units;
		$this->discount   = $discount;
	}

	/**
	 * Rental price.
	 *
	 * @return float
	 */
	public function rental(): float {
		return $this->rental;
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
	 * Rental price plus deposit.
	 *
	 * @return float
	 */
	public function total(): float {
		return $this->rental + $this->deposit;
	}

	/**
	 * Billed length in base units.
	 *
	 * @return int
	 */
	public function base_units(): int {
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
	 * @return array{rental: float, deposit: float, total: float, base_units: int, discount: float}
	 */
	public function to_array(): array {
		return array(
			'rental'     => $this->rental,
			'deposit'    => $this->deposit,
			'total'      => $this->total(),
			'base_units' => $this->base_units,
			'discount'   => $this->discount,
		);
	}
}
