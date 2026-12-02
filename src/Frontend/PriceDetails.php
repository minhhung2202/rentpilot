<?php
/**
 * Discounts and longer-unit prices under the price of a rental product.
 *
 * @package RentPilot
 */

namespace RentPilot\Frontend;

use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Product\UnitLabels;

defined( 'ABSPATH' ) || exit;

/**
 * Prints, right under the price on the product page and in a WooCommerce info notice, the duration
 * discounts and the prices of longer units, such as "Discounts: 10% off for 2 hours or more." and
 * "Longer rentals: £30 / day and £200 / week."
 */
final class PriceDetails {

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		add_action( 'woocommerce_single_product_summary', array( $this, 'output' ), 11 );
	}

	/**
	 * Print the details of the current product.
	 */
	public function output(): void {
		global $product;
		if ( ! $product instanceof RentalProduct ) {
			return;
		}

		$lines = $this->lines( $product );
		if ( array() === $lines ) {
			return;
		}

		// WooCommerce's own info notice, styled by the theme (rule W15).
		echo '<div class="woocommerce-info rentpilot-price-details">' . implode( '<br />', array_map( 'esc_html', $lines ) ) . '</div>';
	}

	/**
	 * Text lines: duration discounts, then longer-unit prices.
	 *
	 * @param RentalProduct $product Product.
	 * @return string[]
	 */
	public function lines( RentalProduct $product ): array {
		$pricing = (array) RentalSettings::get( $product )['pricing'];
		$unit    = (string) $pricing['base_unit'];
		$lines   = array();

		$tiers = array_filter(
			(array) ( $pricing['tiers'] ?? array() ),
			static function ( $tier ): bool {
				return is_array( $tier ) && (int) ( $tier['min'] ?? 0 ) > 0 && (float) ( $tier['discount'] ?? 0 ) > 0;
			}
		);
		usort(
			$tiers,
			static function ( array $a, array $b ): int {
				return (int) $a['min'] <=> (int) $b['min'];
			}
		);
		$discounts = array();
		foreach ( $tiers as $tier ) {
			/* translators: 1: discount percentage, 2: rental length, such as "2 hours". */
			$discounts[] = sprintf( __( '%1$s%% off for %2$s or more', 'rentpilot' ), wc_format_localized_decimal( (string) (float) $tier['discount'] ), UnitLabels::count( $unit, (int) $tier['min'] ) );
		}
		if ( array() !== $discounts ) {
			/* translators: %s: list of discounts, such as "10% off for 2 hours or more and 20% off for 5 hours or more". */
			$lines[] = sprintf( __( 'Discounts: %s.', 'rentpilot' ), wp_sprintf( '%l', $discounts ) );
		}

		$longer = array();
		foreach ( array_slice( RentalSettings::priced_units( $unit ), 1 ) as $longer_unit ) {
			$rate = $pricing['rates'][ $longer_unit ] ?? '';
			if ( is_numeric( $rate ) && (float) $rate > 0 ) {
				$longer[] = $this->money( $product, (float) $rate ) . ' ' . UnitLabels::per( $longer_unit );
			}
		}
		if ( array() !== $longer ) {
			/* translators: %s: list of prices of longer rentals, such as "£30 / day and £200 / week". */
			$lines[] = sprintf( __( 'Longer rentals: %s.', 'rentpilot' ), wp_sprintf( '%l', $longer ) );
		}

		/**
		 * Filters the lines shown under the price of a rental product.
		 *
		 * @since 0.1.0
		 *
		 * @param string[]      $lines   Plain-text lines.
		 * @param RentalProduct $product Product.
		 */
		return array_map( 'strval', (array) apply_filters( 'rentpilot_price_details', $lines, $product ) );
	}

	/**
	 * A price as shown in the shop, as plain text.
	 *
	 * @param RentalProduct $product Product.
	 * @param float         $amount  Price.
	 * @return string
	 */
	private function money( RentalProduct $product, float $amount ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) wc_get_price_to_display( $product, array( 'price' => $amount ) ) ) ), ENT_QUOTES, 'UTF-8' );
	}
}
