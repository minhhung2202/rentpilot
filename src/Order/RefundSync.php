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
			if ( null === $booking || Booking::STATUS_RESERVED !== $booking->status ) {
				continue;
			}

			$left = $rental->qty_left();
			try {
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
	 * A refund was deleted: if it was a settlement's deposit refund, the return is no longer
	 * settled. A rental cancelled by a line refund stays cancelled; the merchant is told.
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
			if ( 'refund' === $rental->value( RentalItem::META_CANCELLED ) && $rental->qty_left() > 0 ) {
				$order->add_order_note(
					/* translators: %s: product name. */
					sprintf( __( 'A refund was deleted, but the rental of %s stays cancelled. Book it again if the customer still needs it.', 'rentpilot' ), $rental->item()->get_name() )
				);
				continue;
			}
			if ( (string) absint( $refund_id ) !== $rental->value( RentalItem::META_REFUND_ID ) ) {
				continue;
			}
			try {
				$this->actions->reopen( $rental );
			} catch ( LifecycleException $e ) {
				$order->add_order_note(
					/* translators: 1: product name, 2: error message. */
					sprintf( __( 'The settlement of %1$s could not be reopened: %2$s', 'rentpilot' ), $rental->item()->get_name(), $e->getMessage() )
				);
			}
		}
	}
}
