<?php
/**
 * Deposit settlement.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Settles a returned rental: the late and damage fees are taken from the deposit that can
 * still be refunded, the rest goes back to the customer, and anything the deposit does not
 * cover is owed by the customer.
 */
final class Settlement {

	/**
	 * Deposit that can still be refunded.
	 *
	 * @var float
	 */
	private $deposit;

	/**
	 * Late fee.
	 *
	 * @var float
	 */
	private $late_fee;

	/**
	 * Damage fee.
	 *
	 * @var float
	 */
	private $damage_fee;

	/**
	 * Store decimals.
	 *
	 * @var int
	 */
	private $decimals;

	/**
	 * Create a settlement. Negative amounts count as 0.
	 *
	 * @param float $deposit    Deposit that can still be refunded.
	 * @param float $late_fee   Late fee.
	 * @param float $damage_fee Damage fee.
	 * @param int   $decimals   Store decimals.
	 */
	public function __construct( float $deposit, float $late_fee, float $damage_fee, int $decimals ) {
		$this->decimals   = max( 0, $decimals );
		$this->deposit    = $this->money( $deposit );
		$this->late_fee   = $this->money( $late_fee );
		$this->damage_fee = $this->money( $damage_fee );
	}

	/**
	 * Deposit that can still be refunded.
	 *
	 * @return float
	 */
	public function deposit(): float {
		return $this->deposit;
	}

	/**
	 * Late fee.
	 *
	 * @return float
	 */
	public function late_fee(): float {
		return $this->late_fee;
	}

	/**
	 * Damage fee.
	 *
	 * @return float
	 */
	public function damage_fee(): float {
		return $this->damage_fee;
	}

	/**
	 * Late plus damage fee.
	 *
	 * @return float
	 */
	public function charges(): float {
		return $this->money( $this->late_fee + $this->damage_fee );
	}

	/**
	 * Part of the deposit kept to pay the fees.
	 *
	 * @return float
	 */
	public function kept(): float {
		return min( $this->deposit, $this->charges() );
	}

	/**
	 * Part of the deposit paid back to the customer.
	 *
	 * @return float
	 */
	public function refund(): float {
		return $this->money( $this->deposit - $this->kept() );
	}

	/**
	 * Fees the deposit does not cover, owed by the customer.
	 *
	 * @return float
	 */
	public function owed(): float {
		return $this->money( $this->charges() - $this->kept() );
	}

	/**
	 * An amount rounded to the store decimals, never below 0.
	 *
	 * @param float $amount Amount.
	 * @return float
	 */
	private function money( float $amount ): float {
		return max( 0.0, round( $amount, $this->decimals ) );
	}
}
