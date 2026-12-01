<?php
/**
 * Customer-facing labels of rental units.
 *
 * @package RentPilot
 */

namespace RentPilot\Product;

defined( 'ABSPATH' ) || exit;

/**
 * "3 days", "/ hour" and similar labels for the storefront.
 */
final class UnitLabels {

	/**
	 * A count of units, such as "3 days".
	 *
	 * @param string $unit  Unit (hour, day, week, month).
	 * @param int    $count Count.
	 * @return string
	 */
	public static function count( string $unit, int $count ): string {
		switch ( $unit ) {
			case 'hour':
				/* translators: %d: number of hours. */
				$label = _n( '%d hour', '%d hours', $count, 'rentpilot' );
				break;
			case 'week':
				/* translators: %d: number of weeks. */
				$label = _n( '%d week', '%d weeks', $count, 'rentpilot' );
				break;
			case 'month':
				/* translators: %d: number of months. */
				$label = _n( '%d month', '%d months', $count, 'rentpilot' );
				break;
			default:
				/* translators: %d: number of days. */
				$label = _n( '%d day', '%d days', $count, 'rentpilot' );
		}
		return sprintf( $label, $count );
	}

	/**
	 * Price suffix of a unit, such as "/ day".
	 *
	 * @param string $unit Unit (hour, day, week, month).
	 * @return string
	 */
	public static function per( string $unit ): string {
		$labels = array(
			'hour'  => __( '/ hour', 'rentpilot' ),
			'day'   => __( '/ day', 'rentpilot' ),
			'week'  => __( '/ week', 'rentpilot' ),
			'month' => __( '/ month', 'rentpilot' ),
		);
		return $labels[ $unit ] ?? $labels['day'];
	}
}
