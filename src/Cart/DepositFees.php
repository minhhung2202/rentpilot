<?php
/**
 * Security deposits in the cart.
 *
 * @package RentPilot
 */

namespace RentPilot\Cart;

use RentPilot\Rental\PriceCalculator;

defined( 'ABSPATH' ) || exit;

/**
 * Adds one "Security deposit" fee per rental line that has a deposit. Deposits are not taxed:
 * they are paid back when the item is returned.
 */
final class DepositFees {

	/**
	 * Prefix of the fee IDs; the rest is the cart item key.
	 */
	const FEE_PREFIX = 'rentpilot-deposit-';

	/**
	 * Prices.
	 *
	 * @var PriceCalculator
	 */
	private $prices;

	/**
	 * Create the fee handler.
	 *
	 * @param PriceCalculator $prices Prices.
	 */
	public function __construct( PriceCalculator $prices ) {
		$this->prices = $prices;
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'add_fees' ) );
	}

	/**
	 * Add a deposit fee for each rental line.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function add_fees( $cart ): void {
		foreach ( $cart->get_cart() as $key => $item ) {
			$line   = RentalLine::from_cart_item( (array) $item );
			$period = null === $line ? null : $line->period();
			if ( null === $line || null === $period ) {
				continue;
			}

			$quote = $this->prices->quote( $line->settings(), $period->minutes(), $line->qty() );
			if ( null === $quote || $quote->deposit() <= 0 ) {
				continue;
			}

			$cart->fees_api()->add_fee(
				array(
					'id'      => self::FEE_PREFIX . $key,
					'name'    => self::fee_name( $line->product()->get_name(), $line->qty() ),
					'amount'  => $quote->deposit(),
					'taxable' => false,
				)
			);
		}
	}

	/**
	 * Fee name, such as "Security deposit: Camera" or "Security deposit: Camera × 2".
	 *
	 * @param string $product_name Product name.
	 * @param int    $qty          Quantity.
	 * @return string
	 */
	public static function fee_name( string $product_name, int $qty ): string {
		if ( $qty > 1 ) {
			/* translators: 1: product name, 2: quantity. */
			return sprintf( __( 'Security deposit: %1$s × %2$d', 'rentpilot' ), $product_name, $qty );
		}
		/* translators: %s: product name. */
		return sprintf( __( 'Security deposit: %s', 'rentpilot' ), $product_name );
	}
}
