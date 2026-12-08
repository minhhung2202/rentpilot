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
	 * Missed pickups by order worked out in this request.
	 *
	 * @var array<int, int>|null
	 */
	private static $by_order = null;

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
		return $order->has_status( self::order_statuses() );
	}

	/**
	 * Order statuses whose missed pickups are reported.
	 *
	 * @return string[] Statuses, without the `wc-` prefix.
	 */
	public static function order_statuses(): array {
		/**
		 * Filters the order statuses whose missed pickups are reported.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $statuses Order statuses, without the `wc-` prefix.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'rentpilot_missed_pickup_order_statuses', self::ORDER_STATUSES ) ) );
	}

	/**
	 * Number of missed pickups by order ID, for the counts and the Rentals list view. Worked
	 * out once per request; the database picks the orders by status, so only orders the store
	 * is still working on are loaded.
	 *
	 * @param BookingRepository  $bookings Bookings storage.
	 * @param \DateTimeImmutable $now      Current time.
	 * @return array<int, int> Order ID => missed pickups.
	 */
	public static function by_order( BookingRepository $bookings, \DateTimeImmutable $now ): array {
		if ( null !== self::$by_order ) {
			return self::$by_order;
		}
		$counts   = $bookings->ended_reserved_by_order( $now );
		$statuses = self::order_statuses();
		$found    = array();
		if ( array() !== $counts && array() !== $statuses ) {
			foreach ( array_chunk( array_keys( $counts ), 500 ) as $ids ) {
				$matches = wc_get_orders(
					array(
						'post__in' => $ids,
						'type'     => 'shop_order',
						'status'   => array_map(
							static function ( string $status ): string {
								return 'wc-' . $status;
							},
							$statuses
						),
						'limit'    => -1,
					)
				);
				foreach ( is_array( $matches ) ? $matches : array() as $match ) {
					$order_id = $match->get_id();
					if ( isset( $counts[ $order_id ] ) ) {
						$found[ $order_id ] = $counts[ $order_id ];
					}
				}
			}
		}
		self::$by_order = $found;
		return $found;
	}

	/**
	 * Forget the counts worked out in this request (after a change, and in tests).
	 */
	public static function flush(): void {
		self::$by_order = null;
	}
}
