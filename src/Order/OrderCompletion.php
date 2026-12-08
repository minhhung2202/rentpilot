<?php
/**
 * Completes rental orders when their rentals are done.
 *
 * @package RentPilot
 */

namespace RentPilot\Order;

use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Marks a processing order as completed once every line of it is a rental that is settled or
 * cancelled, with at least one settled. Orders that also sell other products are left to the
 * store, which ships those items and completes the order itself.
 *
 * The order remembers which booking completed it, so the rental emails can send the final
 * return summary in place of WooCommerce's "Completed order" email. The mark is removed when
 * the order leaves the completed status, so a later manual completion is a normal one.
 */
final class OrderCompletion {

	/**
	 * Order meta: ID of the booking whose settlement or cancellation completed the order.
	 */
	const META_COMPLETED_BY = '_rentpilot_completed_by';

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Create the module.
	 *
	 * @param BookingRepository $bookings Bookings storage.
	 */
	public function __construct( BookingRepository $bookings ) {
		$this->bookings = $bookings;
	}

	/**
	 * Hook in. Runs before the rental emails (priority 30), which check whether this step
	 * completed the order.
	 */
	public function register(): void {
		add_action( 'rentpilot_booking_completed', array( $this, 'maybe_complete' ), 20, 2 );
		add_action( 'rentpilot_booking_cancelled', array( $this, 'maybe_complete' ), 20, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'forget' ), 10, 4 );
	}

	/**
	 * ID of the booking whose step completed the order, 0 when the order was not completed by
	 * RentPilot.
	 *
	 * @param \WC_Order $order Order.
	 * @return int
	 */
	public static function completed_by( \WC_Order $order ): int {
		return $order->has_status( 'completed' ) ? absint( $order->get_meta( self::META_COMPLETED_BY ) ) : 0;
	}

	/**
	 * Complete the order of a booking when all its rentals are done. Runs under a lock on the
	 * order, so two settlements finishing at once complete it only once.
	 *
	 * @param mixed $booking Booking that was settled or cancelled.
	 * @param mixed $order   Order.
	 */
	public function maybe_complete( $booking, $order = null ): void {
		if ( ! $booking instanceof Booking ) {
			return;
		}
		try {
			$this->bookings->with_order_lock(
				$booking->order_id,
				function () use ( $booking ): void {
					$order = wc_get_order( $booking->order_id );
					if ( ! $order instanceof \WC_Order || ! $order->has_status( 'processing' ) || ! $this->is_done( $order ) ) {
						return;
					}

					/**
					 * Filters whether RentPilot completes an order whose rentals are all settled or cancelled.
					 *
					 * @since 0.1.0
					 *
					 * @param bool      $complete Whether to complete it.
					 * @param \WC_Order $order    Order.
					 */
					if ( ! apply_filters( 'rentpilot_complete_order', true, $order ) ) {
						return;
					}
					$order->update_meta_data( self::META_COMPLETED_BY, (string) $booking->id );
					$order->update_status( 'completed', __( 'All rentals of this order are settled or cancelled.', 'rentpilot' ) );
				}
			);
		} catch ( \RuntimeException $e ) {
			// Another request holds the order; it completes the order if it is done.
			unset( $e );
		}
	}

	/**
	 * Drop the mark when the order leaves the completed status.
	 *
	 * @param int|string $order_id Order ID.
	 * @param string     $from     Old status.
	 * @param string     $to       New status.
	 * @param mixed      $order    Order.
	 */
	public function forget( $order_id, $from, $to, $order = null ): void {
		if ( 'completed' !== $from || 'completed' === $to || ! $order instanceof \WC_Order || '' === (string) $order->get_meta( self::META_COMPLETED_BY ) ) {
			return;
		}
		$order->delete_meta_data( self::META_COMPLETED_BY );
		$order->save_meta_data();
	}

	/**
	 * Whether every product line is a rental that is settled or cancelled, with one settled.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function is_done( \WC_Order $order ): bool {
		$rentals = RentalItem::all( $order );
		if ( array() === $rentals || count( $rentals ) !== count( $order->get_items() ) ) {
			return false;
		}
		$settled = false;
		foreach ( $rentals as $rental ) {
			$id      = $rental->booking_id();
			$current = $id > 0 ? $this->bookings->get( $id ) : null;
			if ( null === $current ) {
				return false;
			}
			if ( Booking::STATUS_COMPLETED === $current->status ) {
				$settled = true;
			} elseif ( Booking::STATUS_CANCELLED !== $current->status ) {
				return false;
			}
		}
		return $settled;
	}
}
