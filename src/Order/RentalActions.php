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
use RentPilot\Rental\LateFee;
use RentPilot\Rental\Lifecycle;
use RentPilot\Rental\LifecycleException;
use RentPilot\Rental\Settlement;

defined( 'ABSPATH' ) || exit;

// Exception messages here are sent as JSON and shown with textContent, or added as order notes
// (escaped when printed), never echoed as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * What the merchant does with a rental line of an order: pickup, return, settlement of the
 * deposit (late fee and damage fee kept, the rest refunded through a WooCommerce refund),
 * a payment request for fees the deposit does not cover, and cancellation. Also the hourly
 * overdue and missed-pickup checks, and closing the rentals of deleted orders and lines.
 *
 * Each action runs under a lock on its booking with the order read again inside the lock,
 * records an order note and fires `rentpilot_booking_status_changed`. Errors are thrown as
 * LifecycleException with a message for the merchant.
 */
final class RentalActions {

	/**
	 * Hourly WP-Cron hook that marks rentals not brought back in time as overdue, reports
	 * missed pickups, then sends the rental reminder and overdue emails that are due.
	 */
	const OVERDUE_HOOK = 'rentpilot_check_overdue';

	/**
	 * Cancel reason of a rental cancelled with the "Cancel rental" button.
	 */
	const CANCELLED_BY_STORE = 'admin';

	/**
	 * Item meta: rental end (UTC) whose missed pickup was recorded, so it is recorded once.
	 */
	const META_MISSED_PICKUP = '_rentpilot_missed_pickup_noted';

	/**
	 * Missed pickups that ended longer ago than this many days are not reported (for example
	 * rentals that ended before this check existed).
	 */
	const MISSED_PICKUP_DAYS = 7;

	/**
	 * Whether a deposit refund for a settlement is being created right now.
	 *
	 * @var bool
	 */
	private static $settling = false;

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
	 * Late fees.
	 *
	 * @var LateFee
	 */
	private $late_fees;

	/**
	 * Create the actions.
	 *
	 * @param BookingRepository $bookings  Bookings storage.
	 * @param Lifecycle         $lifecycle Lifecycle.
	 * @param LateFee           $late_fees Late fees.
	 */
	public function __construct( BookingRepository $bookings, Lifecycle $lifecycle, LateFee $late_fees ) {
		$this->bookings  = $bookings;
		$this->lifecycle = $lifecycle;
		$this->late_fees = $late_fees;
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		add_action( 'woocommerce_before_delete_order', array( $this, 'order_deleted' ), 5, 2 );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'item_deleted' ) );
	}

	/**
	 * Booking of a rental item.
	 *
	 * @param RentalItem $rental Rental item.
	 * @return Booking|null
	 */
	public function booking( RentalItem $rental ): ?Booking {
		$id = $rental->booking_id();
		return $id > 0 ? $this->bookings->get( $id ) : null;
	}

	/**
	 * Late fee the item would be charged if it came back at a given time.
	 *
	 * @param RentalItem         $rental  Rental item.
	 * @param Booking            $booking Booking.
	 * @param \DateTimeImmutable $time    Return time.
	 * @return float
	 */
	public function late_fee( RentalItem $rental, Booking $booking, \DateTimeImmutable $time ): float {
		return $this->late_fees->fee( $rental->late_fee_rule(), $booking->end, $time, $booking->qty );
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
				$done = $this->lifecycle->undo_pick_up( $booking->id );
				/* translators: %s: product name. */
				$rental->order()->add_order_note( sprintf( __( 'Pickup of %s was undone.', 'rentpilot' ), $rental->item()->get_name() ), 0, true );
				return $done;
			},
			true
		);
	}

	/**
	 * The items are back: work out and store the late fee.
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
	 * Undo a return that was not settled yet.
	 *
	 * @param RentalItem $rental Rental item.
	 * @throws LifecycleException When not allowed.
	 */
	public function undo_return( RentalItem $rental ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ): Booking {
				if ( '' !== $rental->value( RentalItem::META_REFUND_ID ) ) {
					throw new LifecycleException( __( 'This return is already being settled. Reload the page.', 'rentpilot' ) );
				}
				$done = $this->lifecycle->undo_return( $booking->id, $rental->settings(), self::now() );
				$rental->save( array( RentalItem::META_LATE_FEE_CALCULATED => '' ) );
				/* translators: %s: product name. */
				$rental->order()->add_order_note( sprintf( __( 'Return of %s was undone.', 'rentpilot' ), $rental->item()->get_name() ), 0, true );
				return $done;
			},
			true
		);
	}

	/**
	 * Settle a returned rental: keep the late and damage fees from the deposit, refund the rest
	 * through a WooCommerce refund of the deposit fee line, and record what is still owed.
	 * The deposit of an order that is not paid counts as 0, so every fee is owed.
	 *
	 * @param RentalItem $rental      Rental item.
	 * @param float      $late_fee    Late fee to charge.
	 * @param float      $damage_fee  Damage fee to charge.
	 * @param string     $damage_note Damage note.
	 * @param bool       $via_gateway Refund through the payment gateway.
	 * @throws LifecycleException When not allowed or the refund fails.
	 */
	public function settle( RentalItem $rental, float $late_fee, float $damage_fee, string $damage_note, bool $via_gateway ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ) use ( $late_fee, $damage_fee, $damage_note, $via_gateway ): Booking {
				if ( Booking::STATUS_RETURNED !== $booking->status ) {
					throw new LifecycleException( __( 'This rental has changed in the meantime. Reload the page and try again.', 'rentpilot' ) );
				}
				// A settlement whose refund is saved but whose last step failed: only finish it.
				if ( '' !== $rental->value( RentalItem::META_REFUND_ID ) ) {
					return $this->lifecycle->complete( $booking->id );
				}

				$order      = $rental->order();
				$settlement = new Settlement( $rental->deposit_refundable(), $late_fee, $damage_fee, wc_get_price_decimals() );
				$refund     = null;

				if ( $settlement->refund() > 0 ) {
					$fee            = $rental->deposit_fee();
					self::$settling = true;
					try {
						$refund = wc_create_refund(
							array(
								'amount'         => $settlement->refund(),
								'reason'         => self::refund_reason( $rental, $settlement ),
								'order_id'       => $order->get_id(),
								'line_items'     => null === $fee ? array() : array(
									$fee->get_id() => array(
										'qty'          => 0,
										'refund_total' => $settlement->refund(),
										'refund_tax'   => array(),
									),
								),
								'refund_payment' => $via_gateway && self::gateway_refunds( $order ),
								'restock_items'  => false,
							)
						);
					} finally {
						self::$settling = false;
					}
					if ( is_wp_error( $refund ) ) {
						throw new LifecycleException(
							/* translators: %s: error message. */
							sprintf( __( 'The deposit could not be refunded: %s', 'rentpilot' ), $refund->get_error_message() )
						);
					}
				}

				$rental->save(
					array(
						RentalItem::META_LATE_FEE         => wc_format_decimal( $settlement->late_fee() ),
						RentalItem::META_DAMAGE_FEE       => wc_format_decimal( $settlement->damage_fee() ),
						RentalItem::META_DAMAGE_NOTE      => $damage_note,
						RentalItem::META_DEPOSIT_KEPT     => wc_format_decimal( $settlement->kept() ),
						RentalItem::META_DEPOSIT_REFUNDED => wc_format_decimal( $settlement->refund() ),
						RentalItem::META_REFUND_ID        => $refund instanceof \WC_Order_Refund ? (string) $refund->get_id() : 'none',
						RentalItem::META_REFUND_VIA_GATEWAY => $refund instanceof \WC_Order_Refund && $refund->get_refunded_payment() ? 'yes' : 'no',
						RentalItem::META_OWED             => wc_format_decimal( $settlement->owed() ),
					)
				);
				$done = $this->lifecycle->complete( $booking->id );

				$order = wc_get_order( $order->get_id() );
				if ( $order instanceof \WC_Order ) {
					$order->add_order_note( self::settlement_note( $rental, $settlement, $damage_note ), 0, true );
				}

				/**
				 * Fires when a returned rental is settled.
				 *
				 * @since 1.0.0
				 *
				 * @param Booking                $booking    Completed booking.
				 * @param \WC_Order_Item_Product $item       Order item.
				 * @param array<string, float>   $settlement deposit, late_fee, damage_fee, kept, refund, owed.
				 */
				do_action(
					'rentpilot_rental_settled',
					$done,
					$rental->item(),
					array(
						'deposit'    => $settlement->deposit(),
						'late_fee'   => $settlement->late_fee(),
						'damage_fee' => $settlement->damage_fee(),
						'kept'       => $settlement->kept(),
						'refund'     => $settlement->refund(),
						'owed'       => $settlement->owed(),
					)
				);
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
	 * The settlement refund was deleted: the rental is returned but not settled again. All
	 * settlement data is cleared; a payment request that is still unpaid is cancelled.
	 *
	 * Not done when the refund went through the payment gateway: deleting the record does not
	 * take the money back, so settling again would refund the deposit twice.
	 *
	 * @param RentalItem $rental Rental item.
	 * @throws LifecycleException When not allowed.
	 */
	public function reopen( RentalItem $rental ): void {
		$this->run(
			$rental,
			function ( Booking $booking, RentalItem $rental ): Booking {
				if ( 'yes' === $rental->value( RentalItem::META_REFUND_VIA_GATEWAY ) ) {
					throw new LifecycleException(
						/* translators: %s: payment method name. */
						sprintf( __( 'the deposit was already paid back through %s, so the settlement stays as it is', 'rentpilot' ), $rental->order()->get_payment_method_title() )
					);
				}

				$request = wc_get_order( absint( $rental->value( RentalItem::META_PAYMENT_ORDER_ID ) ) );
				if ( $request instanceof \WC_Order ) {
					if ( ! $request->has_status( array( 'pending', 'failed', 'cancelled' ) ) ) {
						throw new LifecycleException(
							/* translators: %s: order number. */
							sprintf( __( 'the customer already paid the fees in order #%s, so the settlement stays as it is', 'rentpilot' ), $request->get_order_number() )
						);
					}
					/* translators: %s: order number. */
					$request->update_status( 'cancelled', sprintf( __( 'The settlement of order #%s was reopened.', 'rentpilot' ), $rental->order()->get_order_number() ) );
				}

				$done = $this->lifecycle->reopen( $booking->id );
				$rental->save(
					array(
						RentalItem::META_LATE_FEE         => '',
						RentalItem::META_DAMAGE_FEE       => '',
						RentalItem::META_DAMAGE_NOTE      => '',
						RentalItem::META_DEPOSIT_KEPT     => '',
						RentalItem::META_DEPOSIT_REFUNDED => '',
						RentalItem::META_REFUND_ID        => '',
						RentalItem::META_REFUND_VIA_GATEWAY => '',
						RentalItem::META_OWED             => '',
						RentalItem::META_PAYMENT_ORDER_ID => '',
					)
				);
				$rental->order()->add_order_note(
					/* translators: %s: product name. */
					sprintf( __( 'The deposit refund of %s was deleted, so its return is no longer settled.', 'rentpilot' ), $rental->item()->get_name() ),
					0,
					true
				);
				return $done;
			},
			true
		);
	}

	/**
	 * Create a pending order for the fees the deposit did not cover and, optionally, email the
	 * customer the payment link.
	 *
	 * @param RentalItem $rental Rental item.
	 * @param bool       $email  Send the customer invoice email.
	 * @return \WC_Order
	 * @throws LifecycleException When nothing is owed or a request exists already.
	 */
	public function request_payment( RentalItem $rental, bool $email ): \WC_Order {
		$booking = $this->booking( $rental );
		if ( null === $booking ) {
			throw new LifecycleException( __( 'This rental booking no longer exists.', 'rentpilot' ) );
		}

		try {
			return $this->bookings->with_booking_lock(
				$booking->id,
				static function () use ( $rental, $email ): \WC_Order {
					$rental = self::fresh( $rental );
					$owed   = $rental->amount( RentalItem::META_OWED );
					if ( $owed <= 0 || '' !== $rental->value( RentalItem::META_PAYMENT_ORDER_ID ) ) {
						throw new LifecycleException( __( 'There is nothing left to request for this rental.', 'rentpilot' ) );
					}

					$source  = $rental->order();
					$request = wc_create_order(
						array(
							'customer_id' => $source->get_customer_id(),
							'created_via' => 'rentpilot',
						)
					);
					if ( is_wp_error( $request ) ) {
						throw new LifecycleException( $request->get_error_message() );
					}

					$request->set_address( $source->get_address( 'billing' ), 'billing' );
					$request->set_address( $source->get_address( 'shipping' ), 'shipping' );
					$request->set_currency( $source->get_currency() );

					$fee = new \WC_Order_Item_Fee();
					$fee->set_name(
						/* translators: 1: product name, 2: order number. */
						sprintf( __( 'Rental fees not covered by the deposit: %1$s (order #%2$s)', 'rentpilot' ), $rental->item()->get_name(), $source->get_order_number() )
					);
					$fee->set_tax_status( 'none' );
					$fee->set_total( wc_format_decimal( $owed ) );
					$request->add_item( $fee );
					$request->update_meta_data( RentalItem::META_SOURCE_ORDER, (string) $source->get_id() );
					$request->calculate_totals( false );
					$request->set_status( 'pending' );
					$request->save();

					$rental->save( array( RentalItem::META_PAYMENT_ORDER_ID => (string) $request->get_id() ) );
					$source->add_order_note(
						/* translators: 1: amount, 2: order number. */
						sprintf( __( 'Payment of %1$s requested from the customer in order #%2$s.', 'rentpilot' ), self::money( $source, $owed ), $request->get_order_number() ),
						0,
						true
					);
					/* translators: %s: order number. */
					$request->add_order_note( sprintf( __( 'Rental fees of order #%s that the deposit did not cover.', 'rentpilot' ), $source->get_order_number() ), 0, true );

					if ( $email && '' !== $request->get_billing_email() ) {
						WC()->mailer()->customer_invoice( $request );
						$request->add_order_note( __( 'Payment link emailed to the customer.', 'rentpilot' ), 0, true );
					}
					return $request;
				}
			);
		} catch ( LifecycleException $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			throw new LifecycleException( __( 'This rental is being changed by another request. Try again in a moment.', 'rentpilot' ) );
		}
	}

	/**
	 * Whether a settlement is creating its deposit refund right now (so the rental return
	 * summary email can replace WooCommerce's refund email).
	 *
	 * @return bool
	 */
	public static function is_settling(): bool {
		return self::$settling;
	}

	/**
	 * Mark rentals that are not back after their end and grace period as overdue. Runs hourly.
	 * Bookings whose order or line is gone are left alone.
	 *
	 * @param \DateTimeImmutable|null $now Current time.
	 * @return int Rentals marked overdue.
	 */
	public function check_overdue( ?\DateTimeImmutable $now = null ): int {
		$now      = $now ?? self::now();
		$marked   = 0;
		$bookings = $this->bookings->find_past_end( $now );
		// Rentals of trashed orders still become overdue (their items are still out).
		$orders = OrderBatch::load(
			array_map(
				static function ( Booking $booking ): int {
					return $booking->order_id;
				},
				$bookings
			),
			true
		);
		foreach ( $bookings as $booking ) {
			$order = $orders[ $booking->order_id ] ?? null;
			$item  = null === $order ? null : OrderBatch::line( $order, $booking->order_item_id );
			if ( null === $order || null === $item ) {
				continue;
			}
			$rental = new RentalItem( $order, $item );
			if ( ! LateFee::is_past_grace( $rental->late_fee_rule(), $booking->end, $now ) ) {
				continue;
			}

			try {
				$done = $this->lifecycle->mark_overdue( $booking->id );
			} catch ( LifecycleException $e ) {
				continue;
			}
			++$marked;

			$order->add_order_note(
				/* translators: %s: product name. */
				sprintf( __( '%s is overdue: it was not returned by the end of the rental.', 'rentpilot' ), $item->get_name() )
			);
			self::changed( $done, Booking::STATUS_PICKED_UP, $order );
		}
		return $marked;
	}

	/**
	 * Report rentals that ended with no pickup recorded: an order note for each, then
	 * `rentpilot_pickups_missed` once per order (the store email listens to it). The booking
	 * stays reserved: the customer may have taken the items without the pickup being recorded,
	 * so the store decides whether to record it or cancel the rental. Runs hourly.
	 *
	 * @param \DateTimeImmutable|null $now Current time.
	 * @return int Rentals reported.
	 */
	public function check_missed_pickups( ?\DateTimeImmutable $now = null ): int {
		$now      = $now ?? self::now();
		$by_order = array();
		for ( $page = 0; $page < 10; $page++ ) {
			$found = $this->bookings->search(
				array(
					'statuses' => array( Booking::STATUS_RESERVED ),
					'end_from' => $now->modify( '-' . self::MISSED_PICKUP_DAYS . ' days' ),
					'end_to'   => $now,
					'orderby'  => 'end',
					'limit'    => 100,
					'offset'   => $page * 100,
				)
			);
			foreach ( $found['items'] as $booking ) {
				$by_order[ $booking->order_id ][] = $booking;
			}
			if ( count( $found['items'] ) < 100 ) {
				break;
			}
		}

		$reported = 0;
		$orders   = OrderBatch::load( array_keys( $by_order ) );
		foreach ( $by_order as $order_id => $bookings ) {
			$order = $orders[ $order_id ] ?? null;
			if ( null === $order || ! MissedPickups::reports_order( $order ) ) {
				continue;
			}
			$missed = array();
			foreach ( $bookings as $booking ) {
				$item = OrderBatch::line( $order, $booking->order_item_id );
				if ( null !== $item && $this->claim_missed_pickup( $booking, $now ) ) {
					$order->add_order_note(
						/* translators: %s: product name. */
						sprintf( __( 'Missed pickup: the rental of %s has ended and no pickup was recorded. Record the pickup if the customer took the items, otherwise cancel the rental.', 'rentpilot' ), $item->get_name() )
					);
					$missed[] = $booking;
				}
			}
			if ( array() === $missed ) {
				continue;
			}
			$reported += count( $missed );

			/**
			 * Fires once per order when rentals of it have ended with no pickup recorded.
			 *
			 * @since 1.0.0
			 *
			 * @param \WC_Order $order    Order.
			 * @param Booking[] $bookings Reserved bookings whose rental has ended.
			 */
			do_action( 'rentpilot_pickups_missed', $order, $missed );
		}
		return $reported;
	}

	/**
	 * Record, under the booking lock, that a missed pickup is being reported; false when the
	 * booking changed meanwhile, was already reported for this end, or is locked by another
	 * request (it is then tried again on the next run).
	 *
	 * @param Booking            $booking Booking.
	 * @param \DateTimeImmutable $now     Current time.
	 * @return bool
	 */
	private function claim_missed_pickup( Booking $booking, \DateTimeImmutable $now ): bool {
		try {
			return (bool) $this->bookings->with_booking_lock(
				$booking->id,
				function () use ( $booking, $now ): bool {
					$current = $this->bookings->get( $booking->id );
					if ( null === $current || ! $current->is_missed_pickup( $now ) ) {
						return false;
					}
					$end = $current->end->setTimezone( new \DateTimeZone( 'UTC' ) )->format( BookingRepository::DATETIME );
					if ( (string) wc_get_order_item_meta( $current->order_item_id, self::META_MISSED_PICKUP, true ) === $end ) {
						return false;
					}
					return false !== wc_update_order_item_meta( $current->order_item_id, self::META_MISSED_PICKUP, $end );
				}
			);
		} catch ( \RuntimeException $e ) {
			return false;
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
	 * Whether the order's gateway can refund online.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function gateway_refunds( \WC_Order $order ): bool {
		$gateway = wc_get_payment_gateway_by_order( $order );
		return $gateway instanceof \WC_Payment_Gateway && $gateway->supports( 'refunds' );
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
	 * Record a return and its late fee.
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
	 * Store the late fee of a recorded return and add its order note.
	 *
	 * @param Booking            $done   Returned booking.
	 * @param RentalItem         $rental Rental item.
	 * @param \DateTimeImmutable $time   Return time.
	 */
	private function after_return( Booking $done, RentalItem $rental, \DateTimeImmutable $time ): void {
		$fee = $this->late_fee( $rental, $done, $time );
		$rental->save( array( RentalItem::META_LATE_FEE_CALCULATED => wc_format_decimal( $fee ) ) );

		$note = sprintf(
			/* translators: 1: product name, 2: date and time. */
			__( '%1$s was returned on %2$s.', 'rentpilot' ),
			$rental->item()->get_name(),
			self::local( $time )
		);
		if ( $fee > 0 ) {
			/* translators: %s: late fee. */
			$note .= ' ' . sprintf( __( 'Late fee: %s.', 'rentpilot' ), self::money( $rental->order(), $fee ) );
		}
		$rental->order()->add_order_note( $note, 0, true );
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
	private function run( RentalItem $rental, callable $action, bool $undo = false ): void {
		$booking = $this->booking( $rental );
		if ( null === $booking ) {
			throw new LifecycleException( __( 'This rental booking no longer exists.', 'rentpilot' ) );
		}

		try {
			$done = $this->bookings->with_booking_lock(
				$booking->id,
				function () use ( $booking, $rental, $action ): Booking {
					$current = $this->bookings->get( $booking->id );
					if ( null === $current ) {
						throw new LifecycleException( __( 'This rental booking no longer exists.', 'rentpilot' ) );
					}
					return $action( $current, self::fresh( $rental ) );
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
	private static function fresh( RentalItem $rental ): RentalItem {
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
	private static function changed( Booking $booking, string $from, ?\WC_Order $order, bool $undo = false ): void {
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

	/**
	 * An amount in the order's currency, as text.
	 *
	 * @param \WC_Order $order  Order.
	 * @param float     $amount Amount.
	 * @return string
	 */
	private static function money( \WC_Order $order, float $amount ): string {
		// Notes and refund reasons are plain text: decode entities such as &pound;.
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}

	/**
	 * Reason of the deposit refund, listing what was kept. Customers see it with the refund.
	 *
	 * @param RentalItem $rental     Rental item.
	 * @param Settlement $settlement Settlement.
	 * @return string
	 */
	private static function refund_reason( RentalItem $rental, Settlement $settlement ): string {
		/* translators: %s: product name. */
		$reason = sprintf( __( 'Security deposit refund: %s', 'rentpilot' ), $rental->item()->get_name() );
		if ( $settlement->kept() > 0 ) {
			$reason .= ' (' . sprintf(
				/* translators: 1: late fee, 2: damage fee. */
				__( 'kept: late fee %1$s, damage fee %2$s', 'rentpilot' ),
				self::money( $rental->order(), $settlement->late_fee() ),
				self::money( $rental->order(), $settlement->damage_fee() )
			) . ')';
		}
		return $reason;
	}

	/**
	 * Order note of a settlement.
	 *
	 * @param RentalItem $rental      Rental item.
	 * @param Settlement $settlement  Settlement.
	 * @param string     $damage_note Damage note.
	 * @return string
	 */
	private static function settlement_note( RentalItem $rental, Settlement $settlement, string $damage_note ): string {
		$order = $rental->order();
		$note  = sprintf(
			/* translators: 1: product name, 2: deposit, 3: late fee, 4: damage fee, 5: refunded amount. */
			__( 'Return of %1$s settled. Deposit: %2$s. Late fee: %3$s. Damage fee: %4$s. Refunded: %5$s.', 'rentpilot' ),
			$rental->item()->get_name(),
			self::money( $order, $settlement->deposit() ),
			self::money( $order, $settlement->late_fee() ),
			self::money( $order, $settlement->damage_fee() ),
			self::money( $order, $settlement->refund() )
		);
		if ( $settlement->owed() > 0 ) {
			/* translators: %s: amount. */
			$note .= ' ' . sprintf( __( 'Not covered by the deposit: %s.', 'rentpilot' ), self::money( $order, $settlement->owed() ) );
		}
		if ( '' !== $damage_note ) {
			/* translators: %s: damage note written by the store. */
			$note .= ' ' . sprintf( __( 'Damage: %s', 'rentpilot' ), $damage_note );
		}
		return $note;
	}
}
