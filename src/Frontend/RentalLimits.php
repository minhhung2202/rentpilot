<?php
/**
 * Shortest and longest rental, as text for customers.
 *
 * @package RentPilot
 */

namespace RentPilot\Frontend;

use RentPilot\Product\RentalProduct;
use RentPilot\Product\UnitLabels;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\PeriodFactory;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the minimum and maximum rental length of a product into labels ("7 days", "3 hours")
 * and one sentence for the price notice, so customers know the limits before a day turns grey.
 * Date rentals count whole days and always last at least one day, so a minimum of one day or
 * less is not mentioned.
 */
final class RentalLimits {

	/**
	 * Shortest rental worth mentioning, as text; empty when none.
	 *
	 * @var string
	 */
	private $min_label = '';

	/**
	 * Longest rental set by the merchant, as text; empty when none.
	 *
	 * @var string
	 */
	private $max_label = '';

	/**
	 * Shortest date rental in days (at least 1); 0 for time rentals.
	 *
	 * @var int
	 */
	private $min_days = 0;

	/**
	 * Longest date rental in days; 0 for time rentals or when no maximum is set.
	 *
	 * @var int
	 */
	private $max_days = 0;

	/**
	 * Limits of a product.
	 *
	 * @param RentalProduct        $product  Product.
	 * @param array<string, mixed> $settings Rental settings.
	 * @return self
	 */
	public static function for_product( RentalProduct $product, array $settings ): self {
		$rules  = BookingRules::for_product( $product );
		$limits = new self();
		$min    = $rules->min_minutes( $settings );
		$max    = $rules->set_max_minutes( $settings );

		if ( PeriodFactory::uses_time( $settings ) ) {
			$limits->min_label = $min > 0 ? QuoteSummary::length( 'hour', $min ) : '';
			$limits->max_label = $max > 0 ? QuoteSummary::length( 'hour', $max ) : '';
			return $limits;
		}

		$min_days         = (int) ceil( $min / 1440 );
		$limits->min_days = max( 1, $min_days );
		if ( $min_days > 1 ) {
			$limits->min_label = UnitLabels::count( 'day', $min_days );
		}
		if ( $max >= 1440 ) {
			$limits->max_days  = intdiv( $max, 1440 );
			$limits->max_label = UnitLabels::count( 'day', $limits->max_days );
		}
		return $limits;
	}

	/**
	 * Shortest rental, such as "2 days"; empty when not worth mentioning.
	 *
	 * @return string
	 */
	public function min_label(): string {
		return $this->min_label;
	}

	/**
	 * Longest rental, such as "7 days"; empty when none is set.
	 *
	 * @return string
	 */
	public function max_label(): string {
		return $this->max_label;
	}

	/**
	 * Shortest date rental in days (at least 1); 0 for time rentals.
	 *
	 * @return int
	 */
	public function min_days(): int {
		return $this->min_days;
	}

	/**
	 * Longest date rental in days; 0 when none.
	 *
	 * @return int
	 */
	public function max_days(): int {
		return $this->max_days;
	}

	/**
	 * Sentence for the price notice, such as "Rentals up to 7 days."; empty without limits.
	 *
	 * @return string
	 */
	public function sentence(): string {
		if ( '' !== $this->min_label && '' !== $this->max_label ) {
			/* translators: 1: shortest rental, such as "2 days", 2: longest rental, such as "7 days". */
			return sprintf( __( 'Rentals from %1$s to %2$s.', 'rentpilot' ), $this->min_label, $this->max_label );
		}
		if ( '' !== $this->max_label ) {
			/* translators: %s: longest rental, such as "7 days". */
			return sprintf( __( 'Rentals up to %s.', 'rentpilot' ), $this->max_label );
		}
		if ( '' !== $this->min_label ) {
			/* translators: %s: shortest rental, such as "2 days". */
			return sprintf( __( 'Rentals of at least %s.', 'rentpilot' ), $this->min_label );
		}
		return '';
	}
}
