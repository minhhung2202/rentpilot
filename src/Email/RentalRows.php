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

defined( 'ABSPATH' ) || exit;

/**
 * Turns rental order items into rows of text (name, quantity, pickup, return), so templates
 * only print values and email previews can pass sample rows.
 */
final class RentalRows {

	/**
	 * One row for a rental item.
	 *
	 * @param RentalItem $rental Rental item.
	 * @return array{name: string, qty: int, pickup: string, return: string}
	 */
	public static function row( RentalItem $rental ): array {
		$item  = $rental->item();
		$times = PeriodText::rows(
			(string) $item->get_meta( OrderBookings::META_START ),
			(string) $item->get_meta( OrderBookings::META_END ),
			'yes' === $item->get_meta( OrderBookings::META_USES_TIME )
		);

		return array(
			'name'   => $item->get_name(),
			'qty'    => max( 1, $rental->qty_left() ),
			'pickup' => $times[0]['value'],
			'return' => $times[1]['value'],
		);
	}

	/**
	 * Rows for several rental items.
	 *
	 * @param RentalItem[] $rentals Rental items.
	 * @return list<array{name: string, qty: int, pickup: string, return: string}>
	 */
	public static function rows( array $rentals ): array {
		return array_values( array_map( array( self::class, 'row' ), $rentals ) );
	}

	/**
	 * Sample rows for the email preview in WooCommerce › Settings › Emails.
	 *
	 * @return list<array{name: string, qty: int, pickup: string, return: string}>
	 */
	public static function sample(): array {
		$start = new \DateTimeImmutable( 'tomorrow 10:00', wp_timezone() );
		return array(
			array(
				'name'   => __( 'Camera kit', 'rentpilot' ),
				'qty'    => 1,
				'pickup' => PeriodText::date_time( $start ),
				'return' => PeriodText::date_time( $start->modify( '+2 days' ) ),
			),
		);
	}

	/**
	 * The store's pickup and return hours as text, empty when the store is open all day.
	 *
	 * @param array{opens: string, closes: string} $settings Store opening hours (`H:i`).
	 * @return string
	 */
	public static function opening_hours( array $settings ): string {
		$opens  = $settings['opens'];
		$closes = $settings['closes'];
		if ( '00:00' === $opens && '24:00' === $closes ) {
			return '';
		}

		$format = (string) get_option( 'time_format' );
		$day    = new \DateTimeImmutable( 'today', wp_timezone() );
		$from   = (string) wp_date( $format, $day->modify( $opens )->getTimestamp() );
		$to     = '24:00' === $closes ? __( 'midnight', 'rentpilot' ) : (string) wp_date( $format, $day->modify( $closes )->getTimestamp() );

		/* translators: 1: opening time, 2: closing time. */
		return sprintf( __( 'Pickups and returns are possible between %1$s and %2$s.', 'rentpilot' ), $from, $to );
	}
}
