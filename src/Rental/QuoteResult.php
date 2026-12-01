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
	 * Create a result.
	 *
	 * @param RentalPeriod|null     $period Requested period.
	 * @param Quote|null            $quote  Price.
	 * @param array<string, string> $errors Problems, keyed by code.
	 */
	public function __construct( ?RentalPeriod $period, ?Quote $quote, array $errors ) {
		$this->period = $period;
		$this->quote  = $quote;
		$this->errors = $errors;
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
