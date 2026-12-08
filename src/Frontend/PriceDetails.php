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
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\PriceCalculator;

defined( 'ABSPATH' ) || exit;

/**
 * Prints, right under the price on the product page, a short list of the rental terms: length
 * limits, each duration discount ("10% off for 2 hours or more"), the prices of longer units
 * ("Longer rentals: £30 / day and £200 / week.") and the refundable deposit.
 *
 * Only units that fit in the maximum rental are listed. A longer unit that still caps the price
 * (for example a day rate on a product rented for at most 7 hours) is shown as
 * "You never pay more than £30 a day."
 */
final class PriceDetails {

	/**
	 * Price calculator, to find out whether a longer unit caps the price.
	 *
	 * @var PriceCalculator
	 */
	private $calculator;

	/**
	 * Create the details.
	 *
	 * @param PriceCalculator $calculator Price calculator.
	 */
	public function __construct( PriceCalculator $calculator ) {
		$this->calculator = $calculator;
	}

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

		echo '<ul class="rentpilot-price-details">';
		foreach ( $lines as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Text lines: rental length limits, duration discounts, longer-unit prices, then the deposit.
	 *
	 * @param RentalProduct $product Product.
	 * @return string[]
	 */
	public function lines( RentalProduct $product ): array {
		$settings = RentalSettings::get( $product );
		$pricing  = (array) $settings['pricing'];
		$unit     = (string) $pricing['base_unit'];
		$lines    = array();

		$limits = RentalLimits::for_product( $product, $settings )->sentence();
		if ( '' !== $limits ) {
			$lines[] = $limits;
		}

		foreach ( self::discount_tiers( $settings ) as $tier ) {
			/* translators: 1: discount percentage, 2: rental length, such as "2 hours". */
			$lines[] = sprintf( __( '%1$s%% off for %2$s or more', 'rentpilot' ), wc_format_localized_decimal( (string) $tier['discount'] ), UnitLabels::count( $unit, $tier['min'] ) );
		}

		$max_minutes = BookingRules::for_product( $product )->max_minutes( $settings );
		$longer      = array();
		$cap         = '';
		foreach ( array_slice( RentalSettings::priced_units( $unit ), 1 ) as $longer_unit ) {
			$rate = $pricing['rates'][ $longer_unit ] ?? '';
			if ( ! is_numeric( $rate ) || (float) $rate <= 0 ) {
				continue;
			}
			if ( RentalSettings::UNIT_MINUTES[ $longer_unit ] <= $max_minutes ) {
				$longer[] = $this->money( $product, (float) $rate ) . ' ' . UnitLabels::per( $longer_unit );
			} elseif ( '' === $cap && $this->caps_price( $settings, $longer_unit, $max_minutes ) ) {
				$cap = $this->cap_line( $longer_unit, $this->money( $product, (float) $rate ) );
			}
		}
		if ( array() !== $longer ) {
			/* translators: %s: list of prices of longer rentals, such as "£30 / day and £200 / week". */
			$lines[] = sprintf( __( 'Longer rentals: %s.', 'rentpilot' ), wp_sprintf( '%l', $longer ) );
		}
		if ( '' !== $cap ) {
			$lines[] = $cap;
		}

		$deposit = BookingForm::deposit_text( $settings );
		if ( '' !== $deposit ) {
			$lines[] = $deposit;
		}

		/**
		 * Filters the lines shown under the price of a rental product.
		 *
		 * @since 1.0.0
		 *
		 * @param string[]      $lines   Plain-text lines.
		 * @param RentalProduct $product Product.
		 */
		return array_map( 'strval', (array) apply_filters( 'rentpilot_price_details', $lines, $product ) );
	}

	/**
	 * Duration discounts that apply, shortest first.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return array<int, array{min: int, discount: float}> Tiers: `min` in base units, `discount` in percent.
	 */
	public static function discount_tiers( array $settings ): array {
		$tiers = array();
		foreach ( (array) ( $settings['pricing']['tiers'] ?? array() ) as $tier ) {
			if ( is_array( $tier ) && (int) ( $tier['min'] ?? 0 ) > 0 && (float) ( $tier['discount'] ?? 0 ) > 0 ) {
				$tiers[] = array(
					'min'      => (int) $tier['min'],
					'discount' => (float) $tier['discount'],
				);
			}
		}
		usort(
			$tiers,
			static function ( array $a, array $b ): int {
				return $a['min'] <=> $b['min'];
			}
		);
		return $tiers;
	}

	/**
	 * Whether the rate of a unit longer than the maximum rental can still lower a price: the longest
	 * allowed rental costs less with that rate than without it.
	 *
	 * @param array<string, mixed> $settings    Rental settings.
	 * @param string               $unit        Unit longer than the maximum rental.
	 * @param int                  $max_minutes Longest allowed rental in minutes.
	 * @return bool
	 */
	private function caps_price( array $settings, string $unit, int $max_minutes ): bool {
		$without = $settings;
		foreach ( array_keys( RentalSettings::UNIT_MINUTES ) as $other ) {
			if ( RentalSettings::UNIT_MINUTES[ $other ] > $max_minutes && $other !== $unit ) {
				$without['pricing']['rates'][ $other ] = '';
			}
		}
		$with                                 = $without;
		$without['pricing']['rates'][ $unit ] = '';

		$capped = $this->calculator->quote( $with, $max_minutes );
		$plain  = $this->calculator->quote( $without, $max_minutes );
		return null !== $capped && null !== $plain && $capped->rental() < $plain->rental();
	}

	/**
	 * "You never pay more than £30 a day."
	 *
	 * @param string $unit  Unit (day, week, month).
	 * @param string $price Price as plain text.
	 * @return string
	 */
	private function cap_line( string $unit, string $price ): string {
		switch ( $unit ) {
			case 'week':
				/* translators: %s: price of a week, such as "£200". */
				$line = __( 'You never pay more than %s a week.', 'rentpilot' );
				break;
			case 'month':
				/* translators: %s: price of a month, such as "£500". */
				$line = __( 'You never pay more than %s a month.', 'rentpilot' );
				break;
			default:
				/* translators: %s: price of a day, such as "£30". */
				$line = __( 'You never pay more than %s a day.', 'rentpilot' );
		}
		return sprintf( $line, $price );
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
