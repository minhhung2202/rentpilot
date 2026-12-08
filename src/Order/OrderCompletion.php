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
 * store, which ships those items and completes the order itself. When every rental was
 * cancelled, the store decides (complete the order, or refund it): an order note says so.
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
	 * Rentals state: some line is not a rental, or a rental is not settled or cancelled yet.
	 */
	const OPEN = 'open';

	/**
	 * Rentals state: every rental is settled or cancelled, with at least one settled.
	 */
	const SETTLED = 'settled';

	/**
	 * Rentals state: every rental was cancelled.
	 */
	const CANCELLED = 'cancelled';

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
		add_action( 'rentpilot_booking_status_changed', array( $this, 'note_reopened' ), 10, 4 );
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
					if ( ! $order instanceof \WC_Order || ! $order->has_status( 'processing' ) ) {
						return;
					}
					$state = $this->state( $order );
					if ( self::CANCELLED === $state && Booking::STATUS_CANCELLED === $booking->status ) {
						$order->add_order_note( __( 'All rentals of this order are cancelled. Complete the order to keep the payment, or refund it.', 'rentpilot' ) );
						return;
					}
					if ( self::SETTLED !== $state ) {
						return;
					}
					$owed = self::unpaid_fees( $order );
					if ( $owed > 0 ) {
						$order->add_order_note(
							sprintf(
								/* translators: %s: amount still owed. */
								__( 'All rentals of this order are settled, but %s of fees is still owed. Complete the order once it is paid.', 'rentpilot' ),
								html_entity_decode( wp_strip_all_tags( wc_price( $owed, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, get_bloginfo( 'charset' ) )
							)
						);
						return;
					}

					/**
					 * Filters whether RentPilot completes an order whose rentals are all settled or cancelled.
					 *
					 * @since 1.0.0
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
	 * A settled rental was reopened (its deposit refund was deleted) while the order is already
	 * completed. The order keeps its status, so no email is sent again; a note tells the store.
	 *
	 * @param mixed  $booking Booking after the change.
	 * @param string $from    Old status.
	 * @param string $to      New status.
	 * @param mixed  $order   Order.
	 */
	public function note_reopened( $booking, $from, $to, $order = null ): void {
		if ( Booking::STATUS_COMPLETED !== $from || Booking::STATUS_RETURNED !== $to || ! $order instanceof \WC_Order || ! $order->has_status( 'completed' ) ) {
			return;
		}
		$order->add_order_note( __( 'A rental settlement was reopened, but the order stays completed. Settle the return again, or change the order status yourself.', 'rentpilot' ) );
	}

	/**
	 * Fees the customer still owes for the order's settled rentals: owed amounts with no paid
	 * payment request.
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	private static function unpaid_fees( \WC_Order $order ): float {
		$owed = 0.0;
		foreach ( RentalItem::all( $order ) as $rental ) {
			$amount = $rental->amount( RentalItem::META_OWED );
			if ( $amount <= 0 ) {
				continue;
			}
			$request = wc_get_order( absint( $rental->value( RentalItem::META_PAYMENT_ORDER_ID ) ) );
			if ( ! $request instanceof \WC_Order || ! $request->is_paid() ) {
				$owed += $amount;
			}
		}
		return $owed;
	}

	/**
	 * State of an order's rentals: OPEN, SETTLED or CANCELLED.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private function state( \WC_Order $order ): string {
		$rentals = RentalItem::all( $order );
		if ( array() === $rentals || count( $rentals ) !== count( $order->get_items() ) ) {
			return self::OPEN;
		}
		$statuses = array();
		foreach ( $rentals as $rental ) {
			$id         = $rental->booking_id();
			$current    = $id > 0 ? $this->bookings->get( $id ) : null;
			$statuses[] = null === $current ? '' : $current->status;
		}
		return self::rentals_state( $statuses );
	}

	/**
	 * State of a set of rentals from their booking statuses ('' for a missing booking).
	 *
	 * @param string[] $statuses Booking statuses.
	 * @return string OPEN, SETTLED or CANCELLED.
	 */
	public static function rentals_state( array $statuses ): string {
		if ( array() === $statuses ) {
			return self::OPEN;
		}
		$settled = false;
		foreach ( $statuses as $status ) {
			if ( Booking::STATUS_COMPLETED === $status ) {
				$settled = true;
			} elseif ( Booking::STATUS_CANCELLED !== $status ) {
				return self::OPEN;
			}
		}
		return $settled ? self::SETTLED : self::CANCELLED;
	}
}
