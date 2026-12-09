<?php
/**
 * Rental lifecycle actions on orders.
 *
 * @package RentPilot
 */

namespace RentPilot\Order;

use RentPilot\Frontend\PeriodText;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;
use RentPilot\Rental\Lifecycle;
use RentPilot\Rental\LifecycleException;

defined( 'ABSPATH' ) || exit;

// Exception messages here are sent as JSON and shown with textContent, or added as order notes
// (escaped when printed), never echoed as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * What the merchant does with a rental line of an order: pickup, return, completion and
 * cancellation. Also closes the rentals of deleted orders and lines. Add-ons run their own
 * actions through run(), so they get the same lock and status events.
 *
 * Each action runs under a lock on its booking with the order read again inside the lock,
 * records an order note and fires `rentpilot_booking_status_changed`. Errors are thrown as
 * LifecycleException with a message for the merchant.
 */
final class RentalActions {

	/**
	 * Cancel reason of a rental cancelled with the "Cancel rental" button.
	 */
	const CANCELLED_BY_STORE = 'admin';

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Lifecycle.
	 *
	 * @var Lifecycle
	 */
	private $lifecycle;

	/**
	 * Create the actions.
	 *
	 * @param BookingRepository $bookings  Bookings storage.
	 * @param Lifecycle         $lifecycle Lifecycle.
	 */
	public function __construct( BookingRepository $bookings, Lifecycle $lifecycle ) {
		$this->bookings  = $bookings;
		$this->lifecycle = $lifecycle;
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		add_action( 'woocommerce_before_delete_order', array( $this, 'order_deleted' ), 5, 2 );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'item_deleted' ) );
		add_action( 'woocommerce_before_save_order_item', array( $this, 'item_saving' ) );
	}

	/**
	 * Booking of a rental item; null when it has none, or when the stored booking ID points to
	 * a booking that is not this item's own (see RentalItem::owns()).
	 *
	 * @param RentalItem $rental Rental item.
	 * @return Booking|null
	 */
	public function booking( RentalItem $rental ): ?Booking {
		$id      = $rental->booking_id();
		$booking = $id > 0 ? $this->bookings->get( $id ) : null;
		return null !== $booking && $rental->owns( $booking ) ? $booking : null;
	}

	/**
	 * The customer picked the items up.
	 *
	 * @param RentalItem              $rental Rental item.
	 * @param \DateTimeImmutable|null $time   Pickup time; null for now. Required for a missed
	 *                                        pickup, where "now" is after the rental ended.
	 * @throws LifecycleException When not allowed.
	 */
	public function pick_up( RentalItem $rental, ?\DateTimeImmutable $time = null ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ) use ( $time ): Booking {
				$now = self::now();
				if ( null === $time && $booking->is_missed_pickup( $now ) ) {
					throw new LifecycleException( __( 'Enter the time the items were picked up.', 'rentpilot' ) );
				}
				$time = $time ?? $now;
				$done = $this->lifecycle->pick_up( $booking->id, $time, $now );
				$rental->order()->add_order_note( self::pickup_note( $rental, $time ), 0, true );
				return $done;
			}
		);
	}

	/**
	 * Record the pickup and the return of a missed pickup at once: the customer took the items
	 * and brought them back, but nobody recorded it in time.
	 *
	 * @param RentalItem         $rental   Rental item.
	 * @param \DateTimeImmutable $pickup   Pickup time.
	 * @param \DateTimeImmutable $returned Return time.
	 * @throws LifecycleException When not allowed.
	 */
	public function pick_up_and_return( RentalItem $rental, \DateTimeImmutable $pickup, \DateTimeImmutable $returned ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ) use ( $pickup, $returned ): Booking {
				$done = $this->lifecycle->pick_up_and_return( $booking->id, AvailabilityService::buffer_minutes( $rental->settings() ), $pickup, $returned, self::now() );
				$rental->order()->add_order_note( self::pickup_note( $rental, $pickup ), 0, true );
				$this->after_return( $done, $rental, $returned );
				return $done;
			}
		);
	}

	/**
	 * Undo a pickup.
	 *
	 * @param RentalItem $rental Rental item.
	 * @throws LifecycleException When not allowed.
	 */
	public function undo_pick_up( RentalItem $rental ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ): Booking {
				// An order that released its items (cancelled, failed, refunded) frees this one too.
				$release = $rental->order()->has_status( OrderBookings::RELEASED_STATUSES );
				// Items refunded while they were out are not booked again (see RefundSync).
				$left = 'refund' === $rental->value( RentalItem::META_CANCELLED ) ? 0 : $rental->qty_left();
				$done = $this->lifecycle->undo_pick_up( $booking->id, $release, $left );
				/* translators: %s: product name. */
				$note = sprintf( __( 'Pickup of %s was undone.', 'rentpilot' ), $rental->item()->get_name() );
				if ( $release ) {
					$note .= ' ' . __( 'The order is no longer active, so its items were released and can be booked by others.', 'rentpilot' );
				} elseif ( 0 === $left ) {
					$note .= ' ' . __( 'Its items were refunded, so the rental was cancelled and the items can be booked by others.', 'rentpilot' );
				}
				$rental->order()->add_order_note( $note, 0, true );
				return $done;
			},
			true
		);
	}

	/**
	 * The items are back: record the return.
	 *
	 * @param RentalItem         $rental Rental item.
	 * @param \DateTimeImmutable $time   Return time.
	 * @throws LifecycleException When not allowed.
	 */
	public function return_items( RentalItem $rental, \DateTimeImmutable $time ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ) use ( $time ): Booking {
				return $this->record_return( $booking, $rental, $time );
			}
		);
	}

	/**
	 * Undo a return that was not completed yet.
	 *
	 * @param RentalItem $rental Rental item.
	 * @throws LifecycleException When not allowed.
	 */
	public function undo_return( RentalItem $rental ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ): Booking {
				/**
				 * Filters why a return cannot be undone; empty when it can. Add-ons block it
				 * once they started work on the return, such as a deposit settlement.
				 *
				 * @since 1.0.0
				 *
				 * @param string     $error  Error message, empty to allow.
				 * @param RentalItem $rental Rental item.
				 */
				$error = (string) apply_filters( 'rentpilot_undo_return_error', '', $rental );
				if ( '' !== $error ) {
					throw new LifecycleException( $error );
				}
				$done = $this->lifecycle->undo_return( $booking->id, $rental->settings(), self::now() );
				/* translators: %s: product name. */
				$rental->order()->add_order_note( sprintf( __( 'Return of %s was undone.', 'rentpilot' ), $rental->item()->get_name() ), 0, true );
				return $done;
			},
			true
		);
	}

	/**
	 * Complete a returned rental: nothing is left to do for it.
	 *
	 * @param RentalItem $rental Rental item.
	 * @throws LifecycleException When not allowed.
	 */
	public function complete( RentalItem $rental ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ): Booking {
				/**
				 * Filters why a returned rental cannot be completed yet; empty when it can. Add-ons
				 * block it while they still have work to do on the return, such as a deposit
				 * settlement.
				 *
				 * @since 1.0.1
				 *
				 * @param string     $error  Error message, empty to allow.
				 * @param RentalItem $rental Rental item.
				 */
				$error = (string) apply_filters( 'rentpilot_complete_error', '', $rental );
				if ( '' !== $error ) {
					throw new LifecycleException( $error );
				}
				$done = $this->lifecycle->complete( $booking->id );
				/* translators: %s: product name. */
				$rental->order()->add_order_note( sprintf( __( 'The rental of %s is completed.', 'rentpilot' ), $rental->item()->get_name() ), 0, true );
				return $done;
			}
		);
	}

	/**
	 * Cancel a rental that was not picked up; its items are free again. Money is not refunded
	 * here: the merchant refunds what they want with WooCommerce's Refund button.
	 *
	 * @param RentalItem $rental Rental item.
	 * @param string     $reason Why: "admin", "refund" or "deleted".
	 * @throws LifecycleException When not allowed.
	 */
	public function cancel( RentalItem $rental, string $reason = self::CANCELLED_BY_STORE ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ) use ( $reason ): Booking {
				$done = $this->lifecycle->cancel( $booking->id );
				$rental->save( array( RentalItem::META_CANCELLED => $reason ) );
				$rental->order()->add_order_note(
					/* translators: %s: product name. */
					sprintf( __( 'The rental of %s was cancelled. Its items can be booked by others.', 'rentpilot' ), $rental->item()->get_name() ),
					0,
					true
				);
				return $done;
			}
		);
	}

	/**
	 * Part of a reserved line was refunded: book fewer items.
	 *
	 * @param RentalItem $rental Rental item.
	 * @param int        $qty    Items left.
	 * @throws LifecycleException When not allowed.
	 */
	public function reduce_quantity( RentalItem $rental, int $qty ): void {
		$this->run(
			$rental,
			function ( Booking $booking ) use ( $qty ): Booking {
				return $this->lifecycle->reduce_quantity( $booking->id, $qty );
			}
		);
	}

	/**
	 * Book another number of items for a rental that was not picked up. See
	 * Lifecycle::set_quantity().
	 *
	 * @param RentalItem $rental Rental item.
	 * @param int        $qty    Items to book.
	 * @throws LifecycleException When not allowed, or not enough items are free.
	 */
	public function set_quantity( RentalItem $rental, int $qty ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ) use ( $qty ): Booking {
				return $this->lifecycle->set_quantity( $booking->id, $qty, $rental->settings(), self::now() );
			}
		);
	}

	/**
	 * The merchant is saving a rental line in the order editor: keep its booking in step with
	 * a changed quantity (less the refunded items). When the booking cannot follow (the items
	 * are out, or not enough are free), the line keeps its quantity and totals and an order
	 * note says why, so the line never books fewer items than it charges for.
	 *
	 * @param mixed $item Order item about to be saved.
	 * @throws LifecycleException Caught here; the line keeps its quantity.
	 */
	public function item_saving( $item ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || $item->get_id() <= 0 || ! array_key_exists( 'quantity', $item->get_changes() ) || '' === (string) $item->get_meta( OrderBookings::META_START ) ) {
			return;
		}
		$order = wc_get_order( $item->get_order_id() );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$rental  = new RentalItem( $order, $item );
		$booking = $this->booking( $rental );
		if ( null === $booking ) {
			return;
		}

		$qty = $rental->qty_left();
		if ( $qty === $booking->qty || ( $qty < 1 && Booking::STATUS_CANCELLED === $booking->status ) ) {
			return;
		}

		try {
			if ( $qty < 1 || ! in_array( $booking->status, array( Booking::STATUS_RESERVED, Booking::STATUS_CANCELLED ), true ) ) {
				throw new LifecycleException( __( 'The quantity of a rental can only be changed before its items are picked up, and not below the refunded quantity.', 'rentpilot' ) );
			}
			$this->set_quantity( $rental, $qty );
		} catch ( LifecycleException $e ) {
			$data = $item->get_data();
			$item->set_props(
				array(
					'quantity' => $data['quantity'],
					'total'    => $data['total'],
					'subtotal' => $data['subtotal'],
					'taxes'    => $data['taxes'],
				)
			);
			$order->add_order_note(
				sprintf(
					/* translators: 1: product name, 2: quantity kept, 3: reason. */
					__( 'The quantity of %1$s was kept at %2$s: %3$s', 'rentpilot' ),
					$item->get_name(),
					wc_stock_amount( $data['quantity'] ),
					$e->getMessage()
				),
				0,
				true
			);
			return;
		}

		if ( Booking::STATUS_RESERVED === $booking->status ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: product name, 2: number of items. */
					_n( 'The rental of %1$s now books %2$d item.', 'The rental of %1$s now books %2$d items.', $qty, 'rentpilot' ),
					$item->get_name(),
					$qty
				),
				0,
				true
			);
		}
	}

	/**
	 * An order is being deleted for good: close its rentals that are still out (recorded as
	 * returned now), so they do not block the items forever with no screen left to return them.
	 * Reserved rentals are cancelled by OrderBookings.
	 *
	 * @param int|string $order_id Order ID.
	 * @param mixed      $order    Order, when the hook passes it.
	 */
	public function order_deleted( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		foreach ( RentalItem::all( $order ) as $rental ) {
			$this->close( $rental );
		}
	}

	/**
	 * A line is being deleted from an order: cancel its rental, or close it when it is out.
	 *
	 * @param int|string $item_id Order item ID.
	 */
	public function item_deleted( $item_id ): void {
		$item  = \WC_Order_Factory::get_order_item( absint( $item_id ) );
		$order = $item instanceof \WC_Order_Item_Product ? $item->get_order() : null;
		if ( ! $item instanceof \WC_Order_Item_Product || ! $order instanceof \WC_Order || '' === (string) $item->get_meta( OrderBookings::META_START ) ) {
			return;
		}
		$this->close( new RentalItem( $order, $item ), true );
	}

	/**
	 * A time in the store's timezone, formatted with the site's date and time formats.
	 *
	 * @param \DateTimeImmutable $time Time.
	 * @return string
	 */
	public static function local( \DateTimeImmutable $time ): string {
		return PeriodText::date_time( $time );
	}

	/**
	 * Current time, UTC.
	 *
	 * @return \DateTimeImmutable
	 */
	public static function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Record a return.
	 *
	 * @param Booking            $booking Booking.
	 * @param RentalItem         $rental  Rental item.
	 * @param \DateTimeImmutable $time    Return time.
	 * @return Booking
	 * @throws LifecycleException When not allowed.
	 */
	private function record_return( Booking $booking, RentalItem $rental, \DateTimeImmutable $time ): Booking {
		$done = $this->lifecycle->return_items( $booking->id, AvailabilityService::buffer_minutes( $rental->settings() ), $time, self::now() );
		$this->after_return( $done, $rental, $time );
		return $done;
	}

	/**
	 * Order note of a pickup.
	 *
	 * @param RentalItem         $rental Rental item.
	 * @param \DateTimeImmutable $time   Pickup time.
	 * @return string
	 */
	private static function pickup_note( RentalItem $rental, \DateTimeImmutable $time ): string {
		$note = sprintf(
			/* translators: 1: product name, 2: date and time. */
			__( '%1$s was picked up on %2$s.', 'rentpilot' ),
			$rental->item()->get_name(),
			self::local( $time )
		);
		if ( ! $rental->is_paid() ) {
			$note .= ' ' . __( 'The order is not paid yet.', 'rentpilot' );
		}
		return $note;
	}

	/**
	 * After a recorded return: let add-ons act on it, then add its order note.
	 *
	 * @param Booking            $done   Returned booking.
	 * @param RentalItem         $rental Rental item.
	 * @param \DateTimeImmutable $time   Return time.
	 */
	private function after_return( Booking $done, RentalItem $rental, \DateTimeImmutable $time ): void {
		/**
		 * Fires when a return is recorded, under the booking lock and before its order note is
		 * added. Add-ons store what they work out from the return time, such as a late fee.
		 *
		 * @since 1.0.0
		 *
		 * @param Booking            $done   Returned booking.
		 * @param RentalItem         $rental Rental item.
		 * @param \DateTimeImmutable $time   Return time.
		 */
		do_action( 'rentpilot_rental_returned', $done, $rental, $time );

		$note = sprintf(
			/* translators: 1: product name, 2: date and time. */
			__( '%1$s was returned on %2$s.', 'rentpilot' ),
			$rental->item()->get_name(),
			self::local( $time )
		);

		/**
		 * Filters the order note of a recorded return.
		 *
		 * @since 1.0.0
		 *
		 * @param string     $note   Note.
		 * @param RentalItem $rental Rental item.
		 */
		$rental->order()->add_order_note( (string) apply_filters( 'rentpilot_return_note', $note, $rental ), 0, true );
	}

	/**
	 * Close the rental of a deleted order or line: cancel it when reserved (for a deleted line),
	 * record it as returned now when it is still out.
	 *
	 * @param RentalItem $rental        Rental item.
	 * @param bool       $cancel_reserved Also cancel a reserved rental.
	 */
	private function close( RentalItem $rental, bool $cancel_reserved = false ): void {
		$booking = $this->booking( $rental );
		if ( null === $booking ) {
			return;
		}
		try {
			if ( $booking->is_out() ) {
				$this->run(
					$rental,
					function ( Booking $booking, RentalItem $rental ): Booking {
						return $this->record_return( $booking, $rental, self::now() );
					}
				);
			} elseif ( $cancel_reserved && Booking::STATUS_RESERVED === $booking->status ) {
				$this->cancel( $rental, 'deleted' );
			}
		} catch ( LifecycleException $e ) {
			// The order or line is going away; nothing to show the error on.
			unset( $e );
		}
	}

	/**
	 * Run an action on the booking of an item, under a lock on that booking, with the order
	 * read again inside the lock, and announce the status change.
	 *
	 * @param RentalItem                             $rental Rental item.
	 * @param callable(Booking, RentalItem): Booking $action Action; returns the changed booking.
	 * @param bool                                   $undo   The action undoes an earlier step.
	 * @throws LifecycleException When the booking is missing, locked or the action fails.
	 */
	public function run( RentalItem $rental, callable $action, bool $undo = false ): void {
		$booking = $this->booking( $rental );
		if ( null === $booking ) {
			throw new LifecycleException( __( 'This rental booking no longer exists.', 'rentpilot' ) );
		}

		try {
			$done = $this->bookings->with_booking_lock(
				$booking->id,
				function () use ( $booking, $rental, $action ): Booking {
					$current = $this->bookings->get( $booking->id );
					$fresh   = self::fresh( $rental );
					if ( null === $current || ! $fresh->owns( $current ) ) {
						throw new LifecycleException( __( 'This rental booking no longer exists.', 'rentpilot' ) );
					}
					return $action( $current, $fresh );
				}
			);
		} catch ( LifecycleException $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			throw new LifecycleException( __( 'This rental is being changed by another request. Try again in a moment.', 'rentpilot' ) );
		}

		if ( $done->status !== $booking->status ) {
			self::changed( $done, $booking->status, $rental->order(), $undo );
		}
	}

	/**
	 * The rental item read again from the database, so refunds and meta saved by another
	 * request are seen.
	 *
	 * @param RentalItem $rental Rental item.
	 * @return RentalItem
	 */
	public static function fresh( RentalItem $rental ): RentalItem {
		$order = wc_get_order( $rental->order()->get_id() );
		$found = $order instanceof \WC_Order ? RentalItem::find( $order, $rental->id() ) : null;
		return $found ?? $rental;
	}

	/**
	 * Announce a status change.
	 *
	 * @param Booking        $booking Booking after the change.
	 * @param string         $from    Status before.
	 * @param \WC_Order|null $order   Order.
	 * @param bool           $undo    The change undoes an earlier step.
	 */
	public static function changed( Booking $booking, string $from, ?\WC_Order $order, bool $undo = false ): void {
		/**
		 * Fires when a rental booking changes status (picked up, overdue, returned, completed,
		 * cancelled, or back after an undo).
		 *
		 * @since 1.0.0
		 *
		 * @param Booking        $booking Booking.
		 * @param string         $from    Old status.
		 * @param string         $to      New status.
		 * @param \WC_Order|null $order   Order.
		 * @param bool           $undo    Whether the change undoes an earlier step.
		 */
		do_action( 'rentpilot_booking_status_changed', $booking, $from, $booking->status, $order, $undo );

		if ( $undo ) {
			return;
		}

		/**
		 * Fires when a rental booking moves forward into a status; the hook name ends with the
		 * status, for example `rentpilot_booking_overdue`. Not fired for undo steps.
		 *
		 * @since 1.0.0
		 *
		 * @param Booking        $booking Booking.
		 * @param \WC_Order|null $order   Order.
		 */
		do_action( 'rentpilot_booking_' . $booking->status, $booking, $order );
	}
}
