<?php
/**
 * Rental lines as plain values for email and account templates.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

use RentPilot\Frontend\PeriodText;
use RentPilot\Order\OrderBookings;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\StoreSchedule;

defined( 'ABSPATH' ) || exit;

/**
 * Turns rental order items into rows of text (name, quantity, pickup, return, extras), so templates
 * only print values and email previews can pass sample rows.
 */
final class RentalRows {

	/**
	 * One row for a rental item.
	 *
	 * @param RentalItem $rental Rental item.
	 * @return array{name: string, qty: int, pickup: string, return: string, extras: list<string>}
	 */
	public static function row( RentalItem $rental ): array {
		$item      = $rental->item();
		$uses_time = 'yes' === $item->get_meta( OrderBookings::META_USES_TIME );

		return array(
			'name'   => $item->get_name(),
			'qty'    => max( 1, $rental->qty_left() ),
			'pickup' => PeriodText::format( (string) $item->get_meta( OrderBookings::META_START ), $uses_time ),
			'return' => PeriodText::format( (string) $item->get_meta( OrderBookings::META_END ), $uses_time ),
			// Names of the extras rented with it (since 1.1.0), one of each per item.
			'extras' => array_values( array_filter( array_column( OrderBookings::extras( $item ), 'label' ) ) ),
		);
	}

	/**
	 * Rows for several rental items.
	 *
	 * @param RentalItem[] $rentals Rental items.
	 * @return list<array{name: string, qty: int, pickup: string, return: string, extras: list<string>}>
	 */
	public static function rows( array $rentals ): array {
		return array_values( array_map( array( self::class, 'row' ), $rentals ) );
	}

	/**
	 * Pickup and return hours as text, empty when open all day.
	 *
	 * @param StoreSchedule $schedule Schedule that applies to the rentals.
	 * @return string
	 */
	public static function opening_hours( StoreSchedule $schedule ): string {
		$opens  = $schedule->opens();
		$closes = $schedule->closes();
		if ( 0 === $opens && 1440 === $closes ) {
			return '';
		}

		$format = (string) get_option( 'time_format' );
		$day    = new \DateTimeImmutable( 'today', wp_timezone() );
		$from   = (string) wp_date( $format, $day->setTime( intdiv( $opens, 60 ), $opens % 60 )->getTimestamp() );
		$to     = 1440 === $closes ? __( 'midnight', 'rentpilot' ) : (string) wp_date( $format, $day->setTime( intdiv( $closes, 60 ), $closes % 60 )->getTimestamp() );

		/* translators: 1: opening time, 2: closing time. */
		return sprintf( __( 'Pickups and returns are possible between %1$s and %2$s.', 'rentpilot' ), $from, $to );
	}

	/**
	 * The schedule for a set of rentals: that of the first rental's product, or the store's.
	 *
	 * @param RentalItem[] $rentals Rentals.
	 * @return StoreSchedule
	 */
	public static function schedule( array $rentals ): StoreSchedule {
		foreach ( $rentals as $rental ) {
			$product = $rental->item()->get_product();
			if ( $product instanceof \WC_Product ) {
				return StoreSchedule::for_product( $product );
			}
		}
		return new StoreSchedule( StoreSchedule::store_settings() );
	}
}
