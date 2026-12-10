<?php
/**
 * Result of checking and pricing a requested rental.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * The requested period, its price (when it could be worked out) and any problems.
 */
final class QuoteResult {

	/**
	 * Requested period, null when the input was not a valid period.
	 *
	 * @var RentalPeriod|null
	 */
	private $period;

	/**
	 * Price, null when it could not be worked out.
	 *
	 * @var Quote|null
	 */
	private $quote;

	/**
	 * Problems, keyed by code.
	 *
	 * @var array<string, string>
	 */
	private $errors;

	/**
	 * Extras of the rental (see Extras::selection()).
	 *
	 * @var list<string>
	 */
	private $extras;

	/**
	 * How many of each extra with a stock are free for the period, keyed by extra key; empty
	 * when the period was not checked.
	 *
	 * @var array<string, int>
	 */
	private $free_extras;

	/**
	 * Most items that can be rented for the period (see QuoteService::free_capacity()); null
	 * when the period was not checked.
	 *
	 * @var int|null
	 */
	private $free_units;

	/**
	 * Create a result.
	 *
	 * @param RentalPeriod|null     $period      Requested period.
	 * @param Quote|null            $quote       Price.
	 * @param array<string, string> $errors      Problems, keyed by code.
	 * @param string[]              $extras      Extras of the rental.
	 * @param array<string, int>    $free_extras Free count of each extra with a stock.
	 * @param int|null              $free_units  Most items that can be rented for the period, null when not checked.
	 */
	public function __construct( ?RentalPeriod $period, ?Quote $quote, array $errors, array $extras = array(), array $free_extras = array(), ?int $free_units = null ) {
		$this->period      = $period;
		$this->quote       = $quote;
		$this->errors      = $errors;
		$this->extras      = $extras;
		$this->free_extras = $free_extras;
		$this->free_units  = $free_units;
	}

	/**
	 * Extras of the rental: the requested ones the product offers, plus the required ones.
	 *
	 * @return list<string>
	 */
	public function extras(): array {
		return $this->extras;
	}

	/**
	 * How many of each extra with a stock are free for the period, keyed by extra key. Extras
	 * without a stock are not listed. Empty when the period was not checked (invalid input or
	 * a booking rule failed).
	 *
	 * @return array<string, int>
	 */
	public function free_extras(): array {
		return $this->free_extras;
	}

	/**
	 * Most items that can be rented for the period: the free items, no more than the free stock
	 * of each required extra with a stock. Null when the period was not checked.
	 *
	 * @since 1.1.0
	 *
	 * @return int|null
	 */
	public function free_units(): ?int {
		return $this->free_units;
	}

	/**
	 * Requested period.
	 *
	 * @return RentalPeriod|null
	 */
	public function period(): ?RentalPeriod {
		return $this->period;
	}

	/**
	 * Price.
	 *
	 * @return Quote|null
	 */
	public function quote(): ?Quote {
		return $this->quote;
	}

	/**
	 * Problems, keyed by code.
	 *
	 * @return array<string, string>
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * Whether the rental can be booked as requested.
	 *
	 * @return bool
	 */
	public function is_bookable(): bool {
		return array() === $this->errors && null !== $this->period && null !== $this->quote;
	}
}
