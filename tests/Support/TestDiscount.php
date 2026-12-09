<?php
/**
 * A long-rental discount for tests, as an add-on would add it.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Support;

/**
 * Adds a `rentpilot_length_discount` filter that reads `pricing.tiers` from the settings: the
 * highest minimum reached applies. RentPilot Pro has the real one and its own tests.
 */
final class TestDiscount {

	/**
	 * Add the filter.
	 */
	public static function add(): void {
		add_filter(
			'rentpilot_length_discount',
			static function ( $discount, $settings, $base_units ) {
				$best = 0;
				foreach ( (array) ( $settings['pricing']['tiers'] ?? array() ) as $tier ) {
					if ( $tier['min'] <= $base_units && $tier['min'] > $best ) {
						$best     = $tier['min'];
						$discount = (float) $tier['discount'];
					}
				}
				return $discount;
			},
			10,
			3
		);
	}

	/**
	 * Remove the filter.
	 */
	public static function remove(): void {
		remove_all_filters( 'rentpilot_length_discount' );
	}
}
