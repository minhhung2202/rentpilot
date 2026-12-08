<?php
/**
 * Rental settings stored on a product.
 *
 * @package RentPilot
 */

namespace RentPilot\Product;

defined( 'ABSPATH' ) || exit;

/**
 * Shape, defaults and storage of a product's rental settings.
 *
 * Settings are one array in the `_rentpilot_settings` product meta:
 *
 *     pricing  => base_unit (hour|day|week|month),
 *                 rates (unit => decimal string, '' = not offered; only the base unit and longer units),
 *                 first_hours (hours int, price decimal string; hourly rentals only),
 *                 tiers (list of min int in base units, discount float)
 *     rules    => min_duration, max_duration, buffer, lead_time (each value int, unit),
 *                 pickup_step (int minutes between pickup and return times of hourly rentals)
 *     units    => int, how many identical items can be rented at the same time
 *     deposit  => type (none|fixed|percent), amount decimal string
 *     late_fee => type (none|hour|day), amount decimal string, grace_minutes int
 */
final class RentalSettings {

	/**
	 * Product meta key.
	 */
	const META_KEY = '_rentpilot_settings';

	/**
	 * Rental units, shortest first, with their length in minutes (a month counts as 30 days).
	 */
	const UNIT_MINUTES = array(
		'hour'  => 60,
		'day'   => 1440,
		'week'  => 10080,
		'month' => 43200,
	);

	/**
	 * Units a buffer or lead time can be expressed in.
	 */
	const SHORT_UNITS = array( 'hour', 'day' );

	/**
	 * Minutes between the pickup and return times customers can choose for hourly rentals.
	 */
	const PICKUP_STEPS = array( 15, 30, 60 );

	/**
	 * How many days ahead customers can book. Not a product setting, to keep the form short;
	 * filterable for stores that need another window.
	 */
	const MAX_DAYS_AHEAD = 365;

	/**
	 * Default settings for a new rental product.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		$defaults = array(
			'pricing' => array(
				'base_unit'   => 'day',
				'rates'       => array(
					'hour'  => '',
					'day'   => '',
					'week'  => '',
					'month' => '',
				),
				'first_hours' => array(
					'hours' => 0,
					'price' => '',
				),
			),
			'rules'   => array(
				'min_duration' => array(
					'value' => 1,
					'unit'  => 'day',
				),
				'max_duration' => array(
					'value' => 0,
					'unit'  => 'day',
				),
				'buffer'       => array(
					'value' => 0,
					'unit'  => 'hour',
				),
				'lead_time'    => array(
					'value' => 0,
					'unit'  => 'hour',
				),
				'pickup_step'  => 30,
			),
			'units'   => 1,
		);

		/**
		 * Filters the default rental settings of a new rental product.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $defaults Default settings.
		 */
		return (array) apply_filters( 'rentpilot_rental_settings_defaults', $defaults );
	}

	/**
	 * Settings of a product, merged over the defaults.
	 *
	 * @param \WC_Product $product Product.
	 * @return array<string, mixed>
	 */
	public static function get( \WC_Product $product ): array {
		$stored = $product->get_meta( self::META_KEY );
		return self::with_defaults( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Fill missing keys of a (possibly partial) settings array from the defaults.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return array<string, mixed>
	 */
	public static function with_defaults( array $settings ): array {
		return self::merge( self::defaults(), $settings );
	}

	/**
	 * Store settings on a product. The caller saves the product.
	 *
	 * Also sets the product's regular price to the base-unit rate so catalog sorting,
	 * price filters and structured data show a sensible "from" price.
	 *
	 * @param \WC_Product          $product  Product.
	 * @param array<string, mixed> $settings Validated settings.
	 */
	public static function set( \WC_Product $product, array $settings ): void {
		$product->update_meta_data( self::META_KEY, $settings );

		$base_rate = (string) $settings['pricing']['rates'][ $settings['pricing']['base_unit'] ];
		$product->set_regular_price( $base_rate );
		$product->set_sale_price( '' );
		$product->set_price( $base_rate );
	}

	/**
	 * How many days ahead a product can be booked.
	 *
	 * @param \WC_Product $product Product.
	 * @return int
	 */
	public static function max_days_ahead( \WC_Product $product ): int {
		/**
		 * Filters how many days ahead a rental product can be booked.
		 *
		 * @since 1.0.0
		 *
		 * @param int         $days    Days ahead. Default 365.
		 * @param \WC_Product $product Product.
		 */
		return max( 1, (int) apply_filters( 'rentpilot_max_days_ahead', self::MAX_DAYS_AHEAD, $product ) );
	}

	/**
	 * Units that can have a price when renting by a base unit: the base unit and every longer one.
	 *
	 * @param string $base_unit Base rental unit.
	 * @return string[]
	 */
	public static function priced_units( string $base_unit ): array {
		$units = array_keys( self::UNIT_MINUTES );
		$start = array_search( $base_unit, $units, true );
		return false === $start ? $units : array_slice( $units, (int) $start );
	}

	/**
	 * Length of a duration in minutes.
	 *
	 * @param array{value: int, unit: string} $duration Duration.
	 * @return int
	 */
	public static function to_minutes( array $duration ): int {
		return (int) $duration['value'] * ( self::UNIT_MINUTES[ $duration['unit'] ] ?? 0 );
	}

	/**
	 * Settings to save: the validated ones, plus stored keys that the active code does not know,
	 * such as those of an add-on that is deactivated for now.
	 *
	 * @param array<string, mixed> $validated Validated settings.
	 * @param array<string, mixed> $stored    Settings stored so far.
	 * @return array<string, mixed>
	 */
	public static function keep_unknown( array $validated, array $stored ): array {
		$defaults = self::defaults();
		foreach ( $stored as $key => $value ) {
			if ( ! array_key_exists( $key, $validated ) ) {
				if ( ! array_key_exists( $key, $defaults ) ) {
					$validated[ $key ] = $value;
				}
				continue;
			}
			if ( is_array( $value ) && is_array( $validated[ $key ] ) && ! self::is_list( $validated[ $key ] ) && ! self::is_list( $value ) ) {
				$known             = is_array( $defaults[ $key ] ?? null ) ? $defaults[ $key ] : array();
				$validated[ $key ] = self::keep_unknown_nested( $validated[ $key ], $value, $known );
			}
		}
		return $validated;
	}

	/**
	 * One level of keep_unknown().
	 *
	 * @param array<string, mixed> $validated Validated settings.
	 * @param array<string, mixed> $stored    Stored settings.
	 * @param array<string, mixed> $known     Defaults of this level.
	 * @return array<string, mixed>
	 */
	private static function keep_unknown_nested( array $validated, array $stored, array $known ): array {
		foreach ( $stored as $key => $value ) {
			if ( ! array_key_exists( $key, $validated ) && ! array_key_exists( $key, $known ) ) {
				$validated[ $key ] = $value;
			}
		}
		return $validated;
	}

	/**
	 * Recursively merge stored values over defaults, keeping only known keys.
	 * Lists (such as tiers) are taken as stored.
	 *
	 * @param array<string, mixed> $defaults Defaults.
	 * @param array<string, mixed> $stored   Stored values.
	 * @return array<string, mixed>
	 */
	private static function merge( array $defaults, array $stored ): array {
		foreach ( $defaults as $key => $default ) {
			if ( ! array_key_exists( $key, $stored ) ) {
				continue;
			}
			if ( is_array( $default ) && is_array( $stored[ $key ] ) && ! self::is_list( $default ) ) {
				$defaults[ $key ] = self::merge( $default, $stored[ $key ] );
			} else {
				$defaults[ $key ] = $stored[ $key ];
			}
		}
		return $defaults;
	}

	/**
	 * Whether an array is a list (keys 0..n-1 in order). array_is_list() needs PHP 8.1.
	 *
	 * @param array<mixed> $value Array.
	 * @return bool
	 */
	private static function is_list( array $value ): bool {
		return array_keys( $value ) === range( 0, count( $value ) - 1 ) || array() === $value;
	}
}
