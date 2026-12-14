<?php
/**
 * Rental extras of a product.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Extras are optional items or services rented with a product, such as a helmet or a damage
 * waiver. RentPilot has none itself: add-ons list them with `rentpilot_rental_extras` and price
 * them with `rentpilot_extra_lines`. RentPilot shows them in the booking form, keeps the chosen
 * ones on the cart line, the booking and the order item, and checks their stock over time.
 *
 * Each extra is booked once per item rented: renting 2 bikes with a helmet books 2 helmets.
 */
final class Extras {

	/**
	 * Most extras a product can offer.
	 */
	const MAX = 50;

	/**
	 * Pattern of an extra key.
	 */
	const KEY_PATTERN = '/^[a-z0-9_-]{1,40}$/';

	/**
	 * The extras a product offers, in the order shown, keyed by extra key. Each has a `key`, a
	 * `label`, whether it is `required` (always added) and its `stock` (null: unlimited), plus
	 * any other fields the add-on keeps on it.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions( array $settings ): array {
		/**
		 * Filters the extras a rental product offers, such as a helmet or a damage waiver, in the
		 * order the booking form lists them. Each extra needs a unique `key` (lowercase letters,
		 * digits, `-` and `_`, at most 40 characters) that stays the same when the extra is renamed,
		 * because cart lines, bookings and orders keep it; and a `label`. Optional: `required`
		 * (bool, the extra is always added) and `stock` (int, how many can be rented at the same
		 * time; null or missing for unlimited). Other fields are kept, so the add-on can price the
		 * extra in `rentpilot_extra_lines`.
		 *
		 * @since 1.1.0
		 *
		 * @param list<array<string, mixed>> $extras   Extras. Default none.
		 * @param array<string, mixed>       $settings Rental settings.
		 */
		return self::clean( apply_filters( 'rentpilot_rental_extras', array(), $settings ) );
	}

	/**
	 * Extras from the filter that can be used: a valid, unique key and a label; at most MAX.
	 *
	 * @param mixed $filtered Filtered extras.
	 * @return array<string, array<string, mixed>>
	 */
	private static function clean( $filtered ): array {
		$extras = array();
		foreach ( (array) $filtered as $extra ) {
			if ( ! is_array( $extra ) || count( $extras ) >= self::MAX ) {
				continue;
			}
			$key   = is_string( $extra['key'] ?? null ) ? $extra['key'] : '';
			$label = is_scalar( $extra['label'] ?? null ) ? trim( (string) $extra['label'] ) : '';
			if ( ! preg_match( self::KEY_PATTERN, $key ) || '' === $label || isset( $extras[ $key ] ) ) {
				continue;
			}
			$stock = $extra['stock'] ?? null;

			$extra['key']      = $key;
			$extra['label']    = $label;
			$extra['required'] = ! empty( $extra['required'] );
			$extra['stock']    = is_numeric( $stock ) ? max( 0, (int) $stock ) : null;
			$extras[ $key ]    = $extra;
		}
		return $extras;
	}

	/**
	 * The extras of a rental line: the requested ones the product still offers, plus every
	 * required one, in the product's order.
	 *
	 * @param array<string, mixed> $settings  Rental settings.
	 * @param mixed                $requested Requested extra keys.
	 * @return list<string>
	 */
	public static function selection( array $settings, $requested ): array {
		$requested = self::keys( $requested );
		$selected  = array();
		foreach ( self::definitions( $settings ) as $key => $extra ) {
			if ( $extra['required'] || in_array( $key, $requested, true ) ) {
				$selected[] = (string) $key;
			}
		}
		return $selected;
	}

	/**
	 * Extra keys from input or storage: valid, unique strings only.
	 *
	 * @param mixed $value Keys.
	 * @return list<string>
	 */
	public static function keys( $value ): array {
		$keys = array();
		foreach ( (array) $value as $key ) {
			if ( is_string( $key ) && preg_match( self::KEY_PATTERN, $key ) && ! in_array( $key, $keys, true ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * Stock of the extras that have one, keyed by extra key.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @param list<string>|null    $keys     Only these extras; null for every extra.
	 * @return array<string, int>
	 */
	public static function stocks( array $settings, ?array $keys = null ): array {
		$stocks = array();
		foreach ( self::definitions( $settings ) as $key => $extra ) {
			if ( null !== $extra['stock'] && ( null === $keys || in_array( $key, $keys, true ) ) ) {
				$stocks[ (string) $key ] = (int) $extra['stock'];
			}
		}
		return $stocks;
	}

	/**
	 * Stock of the required extras that have one, keyed by extra key. Nothing can be rented
	 * without them, so they limit how many items are free (see AvailabilityService::free_in()).
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return array<string, int>
	 */
	public static function required_stocks( array $settings ): array {
		$stocks = array();
		foreach ( self::definitions( $settings ) as $key => $extra ) {
			if ( $extra['required'] && null !== $extra['stock'] ) {
				$stocks[ (string) $key ] = (int) $extra['stock'];
			}
		}
		return $stocks;
	}

	/**
	 * Message for an extra that is not free for the chosen period and quantity.
	 *
	 * @param string $label Extra name.
	 * @param int    $free  How many are still free.
	 * @return string
	 */
	public static function unavailable_message( string $label, int $free ): string {
		return 0 === $free
			/* translators: %s: extra name, such as "Helmet". */
			? sprintf( __( '%s is not available for the chosen period.', 'rentpilot' ), $label )
			/* translators: 1: extra name, such as "Helmet", 2: number still free. */
			: sprintf( _n( '%1$s: only %2$d is left for the chosen period.', '%1$s: only %2$d are left for the chosen period.', $free, 'rentpilot' ), $label, $free );
	}
}
