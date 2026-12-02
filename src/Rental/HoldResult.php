<?php
/**
 * Result of holding a rental for a cart.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * The checked and priced request, and the hold that keeps its items while it is in the cart.
 */
final class HoldResult {

	/**
	 * Checked and priced request.
	 *
	 * @var QuoteResult
	 */
	private $quote;

	/**
	 * Hold, null when the rental could not be held.
	 *
	 * @var Booking|null
	 */
	private $booking;

	/**
	 * Problems that are not about the request itself, keyed by code.
	 *
	 * @var array<string, string>
	 */
	private $errors;

	/**
	 * Create a result.
	 *
	 * @param QuoteResult           $quote   Checked and priced request.
	 * @param Booking|null          $booking Hold.
	 * @param array<string, string> $errors  Other problems, keyed by code.
	 */
	public function __construct( QuoteResult $quote, ?Booking $booking, array $errors = array() ) {
		$this->quote   = $quote;
		$this->booking = $booking;
		$this->errors  = $errors;
	}

	/**
	 * Checked and priced request.
	 *
	 * @return QuoteResult
	 */
	public function quote(): QuoteResult {
		return $this->quote;
	}

	/**
	 * Hold, null when the rental could not be held.
	 *
	 * @return Booking|null
	 */
	public function booking(): ?Booking {
		return $this->booking;
	}

	/**
	 * All problems, keyed by code.
	 *
	 * @return array<string, string>
	 */
	public function errors(): array {
		return $this->quote->errors() + $this->errors;
	}

	/**
	 * Whether the rental is held.
	 *
	 * @return bool
	 */
	public function is_held(): bool {
		return null !== $this->booking && array() === $this->errors();
	}
}
