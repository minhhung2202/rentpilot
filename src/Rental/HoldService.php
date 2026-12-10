<?php
/**
 * Cart holds and order reservations.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps items for a rental while it is in a cart (a hold), turns the hold into a reservation
 * when the order is placed, and frees it again when the order fails or is cancelled.
 *
 * Every check-then-write runs under a per-product database lock, so two customers can never
 * be given the same free item.
 */
class HoldService {

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Checks and prices requests.
	 *
	 * @var QuoteService
	 */
	private $quotes;

	/**
	 * Whether an order is placed but not paid yet (so its cart may still try again).
	 *
	 * @var callable(int): bool
	 */
	private $is_unpaid;

	/**
	 * Create the service.
	 *
	 * @param BookingRepository        $bookings  Bookings storage.
	 * @param QuoteService             $quotes    Checks and prices requests.
	 * @param callable(int): bool|null $is_unpaid Whether an order is placed but not paid yet. Defaults to a
	 *                                            WooCommerce order that is pending payment or a checkout draft.
	 */
	public function __construct( BookingRepository $bookings, QuoteService $quotes, ?callable $is_unpaid = null ) {
		$this->bookings  = $bookings;
		$this->quotes    = $quotes;
		$this->is_unpaid = $is_unpaid ?? static function ( int $order_id ): bool {
			$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
			return $order instanceof \WC_Order && $order->has_status( array( 'pending', 'checkout-draft' ) );
		};
	}

	/**
	 * How long a cart keeps its rental items: WooCommerce's "Hold stock (minutes)" setting,
	 * or 60 minutes when that is empty.
	 *
	 * @return int Minutes, at least 1.
	 */
	public static function hold_minutes(): int {
		$minutes = absint( get_option( 'woocommerce_hold_stock_minutes', '' ) );

		/**
		 * Filters how many minutes a rental stays held in a cart after the customer's last visit.
		 *
		 * @since 1.0.0
		 *
		 * @param int $minutes Minutes. Default: WooCommerce's "Hold stock (minutes)", or 60 when empty.
		 */
		return max( 1, (int) apply_filters( 'rentpilot_hold_minutes', $minutes > 0 ? $minutes : 60 ) );
	}

	/**
	 * Check a requested rental and hold its items, or renew the booking a cart line already has.
	 *
	 * A line whose booking is a reservation of an order that is not paid yet (the customer may
	 * still pay, or try again) keeps that reservation as it is while the line is unchanged.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $settings   Rental settings.
	 * @param BookingRules         $rules      Booking rules of the product.
	 * @param string               $start      Start input (`Y-m-d H:i` or `Y-m-d`).
	 * @param string               $end        End input, same format.
	 * @param int                  $qty        Quantity.
	 * @param int                  $booking_id The cart line's current booking, 0 for none.
	 * @param \DateTimeImmutable   $now        Current time.
	 * @param string[]             $extras     Extra keys of the line; required extras are always added (since 1.1.0).
	 * @return HoldResult
	 */
	public function hold( int $product_id, array $settings, BookingRules $rules, string $start, string $end, int $qty, int $booking_id, \DateTimeImmutable $now, array $extras = array() ): HoldResult {
		try {
			return $this->bookings->with_product_lock(
				$product_id,
				function () use ( $product_id, $settings, $rules, $start, $end, $qty, $booking_id, $now, $extras ): HoldResult {
					$current = $this->line_booking( $booking_id, $product_id );
					$result  = $this->quotes->quote( $product_id, $settings, $rules, $start, $end, $qty, $now, null === $current ? 0 : $current->id, $extras );
					$period  = $result->period();
					if ( ! $result->is_bookable() || null === $period ) {
						return new HoldResult( $result, null );
					}

					$buffer = AvailabilityService::buffer_minutes( $settings );
					if ( null !== $current && Booking::STATUS_RESERVED === $current->status && self::same( $current, $period, $buffer, $qty, $result->extras() ) ) {
						// Placed in an order that is not paid yet: the reservation keeps the items.
						return new HoldResult( $result, $current );
					}

					// A new hold, or the line's hold renewed. An unpaid reservation the cart has
					// changed since goes back to being a hold; the next checkout reserves it again.
					$booking                = $current ?? Booking::create( $product_id, $period, $buffer, $qty, Booking::STATUS_HOLD );
					$booking->status        = Booking::STATUS_HOLD;
					$booking->order_id      = 0;
					$booking->order_item_id = 0;
					$booking->start         = $period->start();
					$booking->end           = $period->end();
					$booking->blocked_until = $period->blocked_until( $buffer );
					$booking->qty           = $qty;
					$booking->extras        = $result->extras();
					$booking->hold_expires  = $now->modify( '+' . self::hold_minutes() . ' minutes' );

					if ( ! $this->save( $booking ) ) {
						return new HoldResult( $result, null, array( 'hold_failed' => self::busy_message() ) );
					}
					return new HoldResult( $result, $booking );
				}
			);
		} catch ( \RuntimeException $e ) {
			return new HoldResult( new QuoteResult( null, null, array() ), null, array( 'busy' => self::busy_message() ) );
		}
	}

	/**
	 * Whether a cart line's booking is still current: an unexpired hold, or a reservation of an
	 * order that is not paid yet.
	 *
	 * @param int                $booking_id Booking ID.
	 * @param int                $product_id Product ID.
	 * @param \DateTimeImmutable $until      The hold must not expire before this time.
	 * @return bool
	 */
	public function is_current( int $booking_id, int $product_id, \DateTimeImmutable $until ): bool {
		$booking = $this->line_booking( $booking_id, $product_id );
		if ( null === $booking ) {
			return false;
		}
		return Booking::STATUS_RESERVED === $booking->status || ( null !== $booking->hold_expires && $booking->hold_expires > $until );
	}

	/**
	 * Free a cart hold. Bookings that already belong to an order are left alone.
	 *
	 * @param int $hold_id Hold ID.
	 */
	public function release_hold( int $hold_id ): void {
		if ( $hold_id > 0 ) {
			$this->bookings->delete_hold( $hold_id );
		}
	}

	/**
	 * Set a cart hold's quantity back, after a change that was refused later in the request.
	 *
	 * @param int $hold_id Hold ID.
	 * @param int $qty     Quantity.
	 */
	public function set_hold_quantity( int $hold_id, int $qty ): void {
		$booking = $hold_id > 0 ? $this->bookings->get( $hold_id ) : null;
		if ( null !== $booking && Booking::STATUS_HOLD === $booking->status && $booking->qty !== $qty ) {
			$booking->qty = max( 1, $qty );
			$this->bookings->update( $booking );
		}
	}

	/**
	 * Turn a cart line's hold into a reservation for an order item. When the hold has expired
	 * or is gone, the items are reserved again if they are still free and the rules allow it.
	 *
	 * Calling it again for the same order is safe: a booking already reserved for the order is
	 * only moved to the new order item (checkout recreates items when an order is resumed). A
	 * reservation of an earlier, unpaid order from the same cart is taken over by the new order.
	 *
	 * @param int                  $product_id    Product ID.
	 * @param array<string, mixed> $settings      Rental settings.
	 * @param BookingRules         $rules         Booking rules of the product.
	 * @param RentalPeriod         $period        Period.
	 * @param int                  $qty           Quantity.
	 * @param int                  $booking_id    Hold (or earlier reservation) of the line, 0 for none. Any hold
	 *                                            or unpaid reservation passed here may be taken over, so
	 *                                            callers pass only a booking tied to this line.
	 * @param int                  $order_id      Order ID.
	 * @param int                  $order_item_id Order item ID.
	 * @param \DateTimeImmutable   $now           Current time.
	 * @param string|null          $origin        Set to what the reservation was before: `created`, `hold`,
	 *                                            `order` (already this order's) or `taken` (an unpaid order's).
	 * @param bool                 $check_rules   Whether to apply the booking rules (notice, how far ahead,
	 *                                            opening days). False for an order that is already paid:
	 *                                            only free items matter then.
	 * @param string[]             $extras        Extra keys of the order item, as ordered (since 1.1.0).
	 * @return Booking|null The reservation, null when the items or extras are no longer free.
	 * @throws \RuntimeException When the product's bookings cannot be locked.
	 */
	public function reserve( int $product_id, array $settings, BookingRules $rules, RentalPeriod $period, int $qty, int $booking_id, int $order_id, int $order_item_id, \DateTimeImmutable $now, ?string &$origin = null, bool $check_rules = true, array $extras = array() ): ?Booking {
		$origin = null;
		$state  = '';
		$extras = Extras::keys( $extras );

		$booking = $this->bookings->with_product_lock(
			$product_id,
			function () use ( $product_id, $settings, $rules, $period, $qty, $booking_id, $order_id, $order_item_id, $now, $check_rules, $extras, &$state ): ?Booking {
				$found = $booking_id > 0 ? $this->bookings->get( $booking_id ) : null;
				if ( null !== $found && Booking::STATUS_RESERVED === $found->status && $found->order_id === $order_id && $found->product_id === $product_id ) {
					$state = 'order';
				} else {
					$found = $this->line_booking( $booking_id, $product_id );
					$state = null === $found ? 'created' : ( Booking::STATUS_HOLD === $found->status ? 'hold' : 'taken' );
					if ( $check_rules && array() !== $rules->check( $settings, $period, $now ) ) {
						return null;
					}
				}

				$exclude = null === $found ? 0 : $found->id;
				if ( $this->quotes->free_units( $product_id, $settings, $period, $now, $exclude ) < $qty
					|| ! $this->quotes->extras_free( $product_id, $settings, $period, $extras, $qty, $now, $exclude ) ) {
					return null;
				}

				$buffer                 = AvailabilityService::buffer_minutes( $settings );
				$booking                = $found ?? Booking::create( $product_id, $period, $buffer, $qty );
				$booking->status        = Booking::STATUS_RESERVED;
				$booking->order_id      = $order_id;
				$booking->order_item_id = $order_item_id;
				$booking->qty           = $qty;
				$booking->extras        = $extras;
				$booking->start         = $period->start();
				$booking->end           = $period->end();
				$booking->blocked_until = $period->blocked_until( $buffer );
				$booking->hold_expires  = null;

				return $this->save( $booking ) ? $booking : null;
			}
		);

		if ( null !== $booking ) {
			$origin = $state;
		}
		return $booking;
	}

	/**
	 * Undo a reservation made while placing an order that then failed: a booking created for it
	 * is deleted, one that was a cart hold (or an unpaid order's) becomes a cart hold again, and
	 * one that already belonged to the order is left as it was.
	 *
	 * @param Booking            $booking Reservation.
	 * @param string             $origin  What it was before, as set by reserve().
	 * @param \DateTimeImmutable $now     Current time.
	 */
	public function undo_reserve( Booking $booking, string $origin, \DateTimeImmutable $now ): void {
		if ( 'created' === $origin ) {
			$this->bookings->delete( $booking->id );
			return;
		}
		if ( 'hold' === $origin || 'taken' === $origin ) {
			$booking->status        = Booking::STATUS_HOLD;
			$booking->order_id      = 0;
			$booking->order_item_id = 0;
			$booking->hold_expires  = $now->modify( '+' . self::hold_minutes() . ' minutes' );
			$this->bookings->update( $booking );
		}
	}

	/**
	 * Cancel the reservations of an order that failed, was cancelled, refunded or deleted,
	 * freeing the items.
	 *
	 * @param int $order_id Order ID.
	 * @return Booking[] Bookings that were cancelled.
	 */
	public function cancel_order( int $order_id ): array {
		$cancelled = array();
		foreach ( $this->bookings->find_by_order( $order_id ) as $booking ) {
			if ( Booking::STATUS_RESERVED !== $booking->status ) {
				continue;
			}
			try {
				// Re-read under the lock so a pickup recorded meanwhile is not overwritten.
				$done = $this->bookings->with_product_lock(
					$booking->product_id,
					function () use ( $booking ): ?Booking {
						$current = $this->bookings->get( $booking->id );
						if ( null === $current || Booking::STATUS_RESERVED !== $current->status ) {
							return null;
						}
						$current->status = Booking::STATUS_CANCELLED;
						return $this->bookings->update( $current ) ? $current : null;
					}
				);
			} catch ( \RuntimeException $e ) {
				$done = null;
			}
			if ( null !== $done ) {
				$cancelled[] = $done;
			}
		}
		return $cancelled;
	}

	/**
	 * Reserve a cancelled booking again (an order that failed was paid after all), if its items
	 * are still free.
	 *
	 * @param Booking              $booking  Cancelled booking.
	 * @param array<string, mixed> $settings Rental settings of its product.
	 * @param \DateTimeImmutable   $now      Current time.
	 * @return bool Whether it is reserved.
	 * @throws \RuntimeException When the product's bookings cannot be locked.
	 */
	public function restore( Booking $booking, array $settings, \DateTimeImmutable $now ): bool {
		return $this->bookings->with_product_lock(
			$booking->product_id,
			function () use ( $booking, $settings, $now ): bool {
				// Read again under the lock: the booking may have changed since it was loaded.
				$current = $this->bookings->get( $booking->id );
				if ( null === $current || Booking::STATUS_CANCELLED !== $current->status ) {
					return null !== $current && Booking::STATUS_RESERVED === $current->status;
				}

				$period = new RentalPeriod( $current->start, $current->end, max( 1, intdiv( $current->end->getTimestamp() - $current->start->getTimestamp(), 60 ) ) );
				if ( $this->quotes->free_units( $current->product_id, $settings, $period, $now, $current->id ) < $current->qty
					|| ! $this->quotes->extras_free( $current->product_id, $settings, $period, $current->extras, $current->qty, $now, $current->id ) ) {
					return false;
				}
				$current->status = Booking::STATUS_RESERVED;
				if ( ! $this->bookings->update( $current ) ) {
					return false;
				}
				$booking->status = Booking::STATUS_RESERVED;
				return true;
			}
		);
	}

	/**
	 * The extras that keep a rental from being reserved when its items are free: keys of the
	 * chosen extras whose stock is not free enough for the period and quantity. Empty when the
	 * items themselves are not free (the product is the reason) or every extra is free. Used to
	 * name the right thing in a note after reserve() or restore() failed.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $settings   Rental settings.
	 * @param RentalPeriod         $period     Period.
	 * @param string[]             $extras     Extra keys of the rental.
	 * @param int                  $qty        Quantity (one extra per item).
	 * @param \DateTimeImmutable   $now        Current time.
	 * @param int                  $exclude_id Booking to leave out (the rental's own), 0 for none.
	 * @return list<string>
	 */
	public function short_extras( int $product_id, array $settings, RentalPeriod $period, array $extras, int $qty, \DateTimeImmutable $now, int $exclude_id = 0 ): array {
		$extras = Extras::keys( $extras );
		if ( array() === $extras || $this->quotes->free_units( $product_id, $settings, $period, $now, $exclude_id ) < $qty ) {
			return array();
		}
		$free  = $this->quotes->free_extras( $product_id, $settings, $period, $now, $exclude_id, $extras );
		$short = array();
		foreach ( $extras as $key ) {
			if ( isset( $free[ $key ] ) && $free[ $key ] < $qty ) {
				$short[] = $key;
			}
		}
		return $short;
	}

	/**
	 * Delete expired cart holds. Runs from WP-Cron.
	 *
	 * @param \DateTimeImmutable|null $now Current time; defaults to now.
	 * @return int Holds deleted.
	 */
	public function delete_expired( ?\DateTimeImmutable $now = null ): int {
		return $this->bookings->delete_expired_holds( $now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * The booking a cart line holds: its hold, or its reservation in an order that is not paid
	 * yet (the customer is still paying, or will try again). Null for anything else.
	 *
	 * @param int $booking_id Booking ID.
	 * @param int $product_id Product ID.
	 * @return Booking|null
	 */
	private function line_booking( int $booking_id, int $product_id ): ?Booking {
		$booking = $booking_id > 0 ? $this->bookings->get( $booking_id ) : null;
		if ( null === $booking || $booking->product_id !== $product_id ) {
			return null;
		}
		if ( Booking::STATUS_HOLD === $booking->status ) {
			return $booking;
		}
		return Booking::STATUS_RESERVED === $booking->status && ( $this->is_unpaid )( $booking->order_id ) ? $booking : null;
	}

	/**
	 * Whether a booking covers exactly a period, quantity and extras.
	 *
	 * @param Booking      $booking Booking.
	 * @param RentalPeriod $period  Period.
	 * @param int          $buffer  Buffer minutes.
	 * @param int          $qty     Quantity.
	 * @param string[]     $extras  Extra keys.
	 * @return bool
	 */
	private static function same( Booking $booking, RentalPeriod $period, int $buffer, int $qty, array $extras ): bool {
		return $booking->qty === $qty
			&& $booking->extras === $extras
			&& $booking->start->getTimestamp() === $period->start()->getTimestamp()
			&& $booking->end->getTimestamp() === $period->end()->getTimestamp()
			&& $booking->blocked_until->getTimestamp() === $period->blocked_until( $buffer )->getTimestamp();
	}

	/**
	 * Insert or update a booking.
	 *
	 * @param Booking $booking Booking.
	 * @return bool
	 */
	private function save( Booking $booking ): bool {
		return $booking->id > 0 ? $this->bookings->update( $booking ) : $this->bookings->insert( $booking ) > 0;
	}

	/**
	 * Message when the bookings could not be written.
	 *
	 * @return string
	 */
	private static function busy_message(): string {
		return __( 'We could not reserve this rental right now. Please try again in a moment.', 'rentpilot' );
	}
}
