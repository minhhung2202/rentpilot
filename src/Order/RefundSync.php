<?php
/**
 * Refunds and rentals.
 *
 * @package RentPilot
 */

namespace RentPilot\Order;

use RentPilot\Rental\Booking;
use RentPilot\Rental\LifecycleException;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps rentals in step with WooCommerce refunds:
 * - refunding a rental line that was not picked up frees its items (all of them, or the
 *   refunded quantity); refunds of fee lines, such as a deposit refund, change nothing;
 * - refunding a rental line whose items are out frees nothing, but a fully refunded line is
 *   marked so that undoing the pickup or reopening the order does not book it again;
 * - deleting the refund of a settlement puts the rental back to returned, not settled.
 */
final class RefundSync {

	/**
	 * Rental actions.
	 *
	 * @var RentalActions
	 */
	private $actions;

	/**
	 * Create the handler.
	 *
	 * @param RentalActions $actions Rental actions.
	 */
	public function __construct( RentalActions $actions ) {
		$this->actions = $actions;
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		// Fires after the refund is saved and any gateway refund succeeded.
		add_action( 'woocommerce_order_refunded', array( $this, 'refunded' ), 10, 2 );
		add_action( 'woocommerce_refund_deleted', array( $this, 'refund_deleted' ), 10, 2 );
	}

	/**
	 * A refund was made: free the items of refunded rental lines that are still reserved.
	 *
	 * @param int|string $order_id  Order ID.
	 * @param int|string $refund_id Refund ID.
	 */
	public function refunded( $order_id, $refund_id ): void {
		$order  = wc_get_order( absint( $order_id ) );
		$refund = wc_get_order( absint( $refund_id ) );
		if ( ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund ) {
			return;
		}

		foreach ( $refund->get_items() as $refunded ) {
			$rental = RentalItem::find( $order, absint( $refunded->get_meta( '_refunded_item_id' ) ) );
			if ( null === $rental || 0 === absint( $refunded->get_quantity() ) ) {
				continue;
			}
			$booking = $this->actions->booking( $rental );
			if ( null === $booking ) {
				continue;
			}

			$left = $rental->qty_left();
			try {
				if ( Booking::STATUS_CANCELLED === $booking->status ) {
					$this->refunded_after_release( $rental, $booking, $left );
					continue;
				}
				if ( in_array( $booking->status, Booking::out_statuses(), true ) ) {
					$this->refunded_while_out( $rental, $left );
					continue;
				}
				if ( Booking::STATUS_RESERVED !== $booking->status ) {
					continue;
				}
				if ( 0 === $left ) {
					$this->actions->cancel( $rental, 'refund' );
				} elseif ( $left < $booking->qty ) {
					$this->actions->reduce_quantity( $rental, $left );
				}
			} catch ( LifecycleException $e ) {
				$order->add_order_note(
					/* translators: 1: product name, 2: error message. */
					sprintf( __( 'The refunded rental of %1$s could not be released: %2$s', 'rentpilot' ), $rental->item()->get_name(), $e->getMessage() )
				);
			}
		}
	}

	/**
	 * A refund that makes the whole order refunded sets the order to Refunded first, which
	 * releases all its rentals before this handler runs. Record the refund on the line anyway,
	 * as for a reserved rental, so reopening the order books only what was not refunded: a
	 * fully refunded line gets the "refund" cancel reason, a partly refunded one fewer items.
	 *
	 * @param RentalItem $rental  Rental item.
	 * @param Booking    $booking Its cancelled booking.
	 * @param int        $left    Items not refunded.
	 * @throws LifecycleException When the quantity cannot be lowered.
	 */
	private function refunded_after_release( RentalItem $rental, Booking $booking, int $left ): void {
		if ( '' !== $rental->value( RentalItem::META_CANCELLED ) ) {
			return;
		}
		if ( 0 === $left ) {
			$rental->save( array( RentalItem::META_CANCELLED => 'refund' ) );
		} elseif ( $left < $booking->qty ) {
			$this->actions->set_quantity( $rental, $left );
		}
	}

	/**
	 * The items of a refunded line are still with the customer, so the rental stays out until
	 * they come back. A fully refunded line gets the "refund" cancel reason, so undoing the
	 * pickup cancels it and reopening the order does not book it again. A partly refunded line
	 * needs no mark: the order keeps the refunded quantity, and undoing the pickup books only
	 * the items not refunded (see RentalActions::undo_pick_up()).
	 *
	 * @param RentalItem $rental Rental item.
	 * @param int        $left   Items not refunded.
	 */
	private function refunded_while_out( RentalItem $rental, int $left ): void {
		if ( 0 === $left && '' === $rental->value( RentalItem::META_CANCELLED ) ) {
			$rental->save( array( RentalItem::META_CANCELLED => 'refund' ) );
		}
	}

	/**
	 * A refund was deleted: if it was a settlement's deposit refund, the return is no longer
	 * settled. A rental cancelled by a line refund stays cancelled; the merchant is told. A
	 * rental whose items are still out loses its refund mark, as nothing was cancelled.
	 *
	 * @param int|string $refund_id Refund ID.
	 * @param int|string $order_id  Order ID.
	 */
	public function refund_deleted( $refund_id, $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		foreach ( RentalItem::all( $order ) as $rental ) {
			if ( 'refund' !== $rental->value( RentalItem::META_CANCELLED ) || 0 === $rental->qty_left() ) {
				continue;
			}
			$booking = $this->actions->booking( $rental );
			if ( null !== $booking && in_array( $booking->status, Booking::out_statuses(), true ) ) {
				$rental->item()->delete_meta_data( RentalItem::META_CANCELLED );
				$rental->item()->save();
				continue;
			}
			$order->add_order_note(
				/* translators: %s: product name. */
				sprintf( __( 'A refund was deleted, but the rental of %s stays cancelled. Book it again if the customer still needs it.', 'rentpilot' ), $rental->item()->get_name() )
			);
		}
	}
}
