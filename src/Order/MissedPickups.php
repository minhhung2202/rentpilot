<?php
/**
 * Which ended rentals count as missed pickups.
 *
 * @package RentPilot
 */

namespace RentPilot\Order;

use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * One rule for every place that reports missed pickups (the hourly check and its email, the
 * Rentals list and its count, the dashboard, the order screen, My Account): a reserved rental
 * whose end has passed, in an order the store is still working on (processing or on-hold).
 *
 * A completed order is left out: many stores never record pickups and complete their orders
 * themselves once the items are back, so a completed order means the rental is done. A
 * pending order is not paid, and its booking is released by the unpaid-order cleanup.
 */
final class MissedPickups {

	/**
	 * Order statuses whose ended rentals with no pickup recorded are reported.
	 */
	const ORDER_STATUSES = array( 'processing', 'on-hold' );

	/**
	 * Whether a booking is a missed pickup to report.
	 *
	 * @param Booking            $booking Booking.
	 * @param \WC_Order|null     $order   Its order; null when it was deleted.
	 * @param \DateTimeImmutable $now     Current time.
	 * @return bool
	 */
	public static function is_reported( Booking $booking, ?\WC_Order $order, \DateTimeImmutable $now ): bool {
		return $booking->is_missed_pickup( $now ) && null !== $order && self::reports_order( $order );
	}

	/**
	 * Whether the missed pickups of an order are reported.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function reports_order( \WC_Order $order ): bool {
		/**
		 * Filters the order statuses whose missed pickups are reported.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $statuses Order statuses, without the `wc-` prefix.
		 */
		$statuses = (array) apply_filters( 'rentpilot_missed_pickup_order_statuses', self::ORDER_STATUSES );
		return $order->has_status( $statuses );
	}

	/**
	 * Number of missed pickups by order ID, for the counts and the Rentals list view.
	 *
	 * @param BookingRepository  $bookings Bookings storage.
	 * @param \DateTimeImmutable $now      Current time.
	 * @return array<int, int> Order ID => missed pickups.
	 */
	public static function by_order( BookingRepository $bookings, \DateTimeImmutable $now ): array {
		$counts = $bookings->ended_reserved_by_order( $now );
		if ( array() === $counts ) {
			return array();
		}
		$found = array();
		foreach ( array_chunk( array_keys( $counts ), 500 ) as $ids ) {
			$orders = wc_get_orders(
				array(
					'post__in' => $ids,
					'type'     => 'shop_order',
					'status'   => array_keys( wc_get_order_statuses() ),
					'limit'    => -1,
				)
			);
			foreach ( is_array( $orders ) ? $orders : array() as $order ) {
				if ( self::reports_order( $order ) ) {
					$found[ $order->get_id() ] = $counts[ $order->get_id() ];
				}
			}
		}
		return $found;
	}
}
