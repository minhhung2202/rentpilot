<?php
/**
 * Rental lifecycle.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

// Exception messages here are sent as JSON and shown with textContent, or added as order notes
// (escaped when printed), never echoed as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Moves a booking through its life: reserved → picked up → (overdue) → returned → completed,
 * or reserved → cancelled. Every change re-reads the booking under the product lock, so two
 * admins (or a double click) cannot apply the same step twice.
 *
 * Changes that are not allowed throw a LifecycleException with a message for the merchant.
 */
final class Lifecycle {

	/**
	 * How far in the future a typed pickup or return time may be, in seconds (clock drift).
	 */
	const FUTURE_TOLERANCE = 300;

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Availability, to check an undone return.
	 *
	 * @var AvailabilityService
	 */
	private $availability;

	/**
	 * Create the service.
	 *
	 * @param BookingRepository   $bookings     Bookings storage.
	 * @param AvailabilityService $availability Availability.
	 */
	public function __construct( BookingRepository $bookings, AvailabilityService $availability ) {
		$this->bookings     = $bookings;
		$this->availability = $availability;
	}

	/**
	 * The customer took the items.
	 *
	 * @param int                $booking_id Booking ID.
	 * @param \DateTimeImmutable $time       Pickup time.
	 * @param \DateTimeImmutable $now        Current time.
	 * @return Booking
	 * @throws LifecycleException When the booking cannot be picked up.
	 */
	public function pick_up( int $booking_id, \DateTimeImmutable $time, \DateTimeImmutable $now ): Booking {
		return $this->change(
			$booking_id,
			array( Booking::STATUS_RESERVED ),
			static function ( Booking $booking ) use ( $time, $now ): void {
				self::check_pickup_time( $booking, $time, $now );
				$booking->status    = Booking::STATUS_PICKED_UP;
				$booking->picked_up = $time;
			}
		);
	}

	/**
	 * Record a pickup and its return at once, for a rental that ended before its pickup was
	 * recorded. One step, so the overdue check never runs between the two.
	 *
	 * @param int                $booking_id     Booking ID.
	 * @param int                $buffer_minutes Preparation buffer.
	 * @param \DateTimeImmutable $pickup         Pickup time.
	 * @param \DateTimeImmutable $returned       Return time.
	 * @param \DateTimeImmutable $now            Current time.
	 * @return Booking
	 * @throws LifecycleException When the booking is not reserved, or a time is not valid.
	 */
	public function pick_up_and_return( int $booking_id, int $buffer_minutes, \DateTimeImmutable $pickup, \DateTimeImmutable $returned, \DateTimeImmutable $now ): Booking {
		return $this->change(
			$booking_id,
			array( Booking::STATUS_RESERVED ),
			static function ( Booking $booking ) use ( $buffer_minutes, $pickup, $returned, $now ): void {
				self::check_pickup_time( $booking, $pickup, $now );
				self::check_not_future( $returned, $now );
				if ( $returned < $pickup ) {
					throw new LifecycleException( __( 'The return time cannot be before the pickup time.', 'rentpilot' ) );
				}
				$booking->status        = Booking::STATUS_RETURNED;
				$booking->picked_up     = $pickup;
				$booking->returned      = $returned;
				$booking->blocked_until = $returned->modify( '+' . max( 0, $buffer_minutes ) . ' minutes' );
			}
		);
	}

	/**
	 * Undo a pickup recorded by mistake. The rental is reserved again, or cancelled when its
	 * order no longer keeps its items (cancelled, failed, refunded or trashed): the order
	 * released its other rentals already, and nothing would release this one later.
	 * Items refunded while they were out are not booked again: the rental keeps at most
	 * `$qty` items, and none (cancelled) when `$qty` is 0.
	 *
	 * @param int      $booking_id Booking ID.
	 * @param bool     $release    Whether the order no longer keeps its items.
	 * @param int|null $qty        Items not refunded; null to keep the booked quantity.
	 * @return Booking
	 * @throws LifecycleException When the booking is not picked up.
	 */
	public function undo_pick_up( int $booking_id, bool $release = false, ?int $qty = null ): Booking {
		return $this->change(
			$booking_id,
			array( Booking::STATUS_PICKED_UP ),
			static function ( Booking $booking ) use ( $release, $qty ): void {
				if ( null !== $qty && $qty < 1 ) {
					$release = true;
				} elseif ( null !== $qty && $qty < $booking->qty ) {
					$booking->qty = $qty;
				}
				$booking->status    = $release ? Booking::STATUS_CANCELLED : Booking::STATUS_RESERVED;
				$booking->picked_up = null;
			}
		);
	}

	/**
	 * The items are back. They are free again after the return time plus the buffer, so an
	 * early return frees them early and a late return keeps them blocked until then.
	 *
	 * @param int                $booking_id     Booking ID.
	 * @param int                $buffer_minutes Preparation buffer.
	 * @param \DateTimeImmutable $time           Return time.
	 * @param \DateTimeImmutable $now            Current time.
	 * @return Booking
	 * @throws LifecycleException When the booking is not out, or the time is not valid.
	 */
	public function return_items( int $booking_id, int $buffer_minutes, \DateTimeImmutable $time, \DateTimeImmutable $now ): Booking {
		return $this->change(
			$booking_id,
			Booking::out_statuses(),
			static function ( Booking $booking ) use ( $buffer_minutes, $time, $now ): void {
				self::check_not_future( $time, $now );
				if ( null !== $booking->picked_up && $time < $booking->picked_up ) {
					throw new LifecycleException( __( 'The return time cannot be before the pickup time.', 'rentpilot' ) );
				}
				$booking->status        = Booking::STATUS_RETURNED;
				$booking->returned      = $time;
				$booking->blocked_until = $time->modify( '+' . max( 0, $buffer_minutes ) . ' minutes' );
			}
		);
	}

	/**
	 * Undo a return recorded by mistake. The items are blocked until the planned end again, or
	 * until they are returned when that end has passed. This fails when the return let someone
	 * else book the items for a time they would block again.
	 *
	 * @param int                  $booking_id Booking ID.
	 * @param array<string, mixed> $settings   Rental settings of the product.
	 * @param \DateTimeImmutable   $now        Current time.
	 * @return Booking
	 * @throws LifecycleException When the booking is not returned, or the items are booked again.
	 */
	public function undo_return( int $booking_id, array $settings, \DateTimeImmutable $now ): Booking {
		return $this->change(
			$booking_id,
			array( Booking::STATUS_RETURNED ),
			function ( Booking $booking ) use ( $settings, $now ): void {
				$buffer   = AvailabilityService::buffer_minutes( $settings );
				$restored = $booking->end->modify( '+' . $buffer . ' minutes' );

				// Past its end, an item that is out blocks every later window: check far ahead.
				$until  = $restored <= $now ? $now->modify( '+10 years' ) : $booking->end;
				$period = new RentalPeriod( $booking->start, $until, max( 1, (int) ( ( $until->getTimestamp() - $booking->start->getTimestamp() ) / 60 ) ) );
				if ( $this->availability->available_units( $booking->product_id, $settings, $period, $now, $booking->id ) < $booking->qty ) {
					throw new LifecycleException( __( 'The return cannot be undone: the item has been booked again for a time it would block.', 'rentpilot' ) );
				}
				$booking->status        = Booking::STATUS_PICKED_UP;
				$booking->returned      = null;
				$booking->blocked_until = $restored;
			}
		);
	}

	/**
	 * The items were not brought back in time (from the overdue check).
	 *
	 * @param int $booking_id Booking ID.
	 * @return Booking
	 * @throws LifecycleException When the booking is not picked up.
	 */
	public function mark_overdue( int $booking_id ): Booking {
		return $this->change(
			$booking_id,
			array( Booking::STATUS_PICKED_UP ),
			static function ( Booking $booking ): void {
				$booking->status = Booking::STATUS_OVERDUE;
			}
		);
	}

	/**
	 * The return is settled.
	 *
	 * @param int $booking_id Booking ID.
	 * @return Booking
	 * @throws LifecycleException When the booking is not returned.
	 */
	public function complete( int $booking_id ): Booking {
		return $this->change(
			$booking_id,
			array( Booking::STATUS_RETURNED ),
			static function ( Booking $booking ): void {
				$booking->status = Booking::STATUS_COMPLETED;
			}
		);
	}

	/**
	 * The settlement was undone (its refund was deleted): back to returned.
	 *
	 * @param int $booking_id Booking ID.
	 * @return Booking
	 * @throws LifecycleException When the booking is not completed.
	 */
	public function reopen( int $booking_id ): Booking {
		return $this->change(
			$booking_id,
			array( Booking::STATUS_COMPLETED ),
			static function ( Booking $booking ): void {
				$booking->status = Booking::STATUS_RETURNED;
			}
		);
	}

	/**
	 * Cancel a rental that was not picked up (customer cancelled, no-show, item refunded).
	 * Its items are free again.
	 *
	 * @param int $booking_id Booking ID.
	 * @return Booking
	 * @throws LifecycleException When the items are already out or back.
	 */
	public function cancel( int $booking_id ): Booking {
		return $this->change(
			$booking_id,
			array( Booking::STATUS_RESERVED ),
			static function ( Booking $booking ): void {
				$booking->status = Booking::STATUS_CANCELLED;
			}
		);
	}

	/**
	 * Lower the number of items of a reserved rental (part of the line was refunded).
	 *
	 * @param int $booking_id Booking ID.
	 * @param int $qty        New quantity, at least 1.
	 * @return Booking
	 * @throws LifecycleException When the booking is not reserved.
	 */
	public function reduce_quantity( int $booking_id, int $qty ): Booking {
		return $this->change(
			$booking_id,
			array( Booking::STATUS_RESERVED ),
			static function ( Booking $booking ) use ( $qty ): void {
				$booking->qty = max( 1, min( $booking->qty, $qty ) );
			}
		);
	}

	/**
	 * Set the number of items of a rental that was not picked up, such as after the merchant
	 * changed the quantity of its order line. More items are booked only when they are free for
	 * the whole period, buffer included. A cancelled rental blocks nothing, so it only keeps
	 * the number to book if its order is reopened.
	 *
	 * @param int                  $booking_id Booking ID.
	 * @param int                  $qty        New quantity, at least 1.
	 * @param array<string, mixed> $settings   Rental settings of the product.
	 * @param \DateTimeImmutable   $now        Current time.
	 * @return Booking
	 * @throws LifecycleException When the items are out or back, or not enough items are free.
	 */
	public function set_quantity( int $booking_id, int $qty, array $settings, \DateTimeImmutable $now ): Booking {
		$qty = max( 1, $qty );
		return $this->change(
			$booking_id,
			array( Booking::STATUS_RESERVED, Booking::STATUS_CANCELLED ),
			function ( Booking $booking ) use ( $qty, $settings, $now ): void {
				if ( Booking::STATUS_RESERVED === $booking->status && $qty > $booking->qty ) {
					$minutes = max( 1, intdiv( $booking->end->getTimestamp() - $booking->start->getTimestamp(), 60 ) );
					$free    = $this->availability->available_units( $booking->product_id, $settings, new RentalPeriod( $booking->start, $booking->end, $minutes ), $now, $booking->id );
					if ( $free < $qty ) {
						throw new LifecycleException(
							sprintf(
								/* translators: %d: number of items free for the rental period. */
								_n( 'Only %d item is free for the rental period.', 'Only %d items are free for the rental period.', $free, 'rentpilot' ),
								$free
							)
						);
					}
				}
				$booking->qty = $qty;
			}
		);
	}

	/**
	 * Read the booking under its product lock, check its status, apply a change and save it.
	 *
	 * @param int                     $booking_id Booking ID.
	 * @param string[]                $from       Statuses the change is allowed from.
	 * @param callable(Booking): void $apply      Change.
	 * @return Booking
	 * @throws LifecycleException When the booking is missing, in another status, or not saved.
	 */
	private function change( int $booking_id, array $from, callable $apply ): Booking {
		$booking = $this->bookings->get( $booking_id );
		if ( null === $booking ) {
			throw new LifecycleException( __( 'This rental booking no longer exists.', 'rentpilot' ) );
		}

		try {
			return $this->bookings->with_product_lock(
				$booking->product_id,
				function () use ( $booking_id, $from, $apply ): Booking {
					$current = $this->bookings->get( $booking_id );
					if ( null === $current ) {
						throw new LifecycleException( __( 'This rental booking no longer exists.', 'rentpilot' ) );
					}
					if ( ! in_array( $current->status, $from, true ) ) {
						throw new LifecycleException( __( 'This rental has changed in the meantime. Reload the page and try again.', 'rentpilot' ) );
					}
					$apply( $current );
					if ( ! $this->bookings->update( $current ) ) {
						throw new LifecycleException( __( 'The rental booking could not be saved.', 'rentpilot' ) );
					}
					return $current;
				}
			);
		} catch ( LifecycleException $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			throw new LifecycleException( __( 'The rental is being changed by another request. Try again in a moment.', 'rentpilot' ) );
		}
	}

	/**
	 * Reject pickup times outside the rental: items are handed out from its start, never
	 * earlier (that time is not paid for and may be free for other customers), and never after
	 * its end (the rental was over by then).
	 *
	 * @param Booking            $booking Booking.
	 * @param \DateTimeImmutable $time    Pickup time.
	 * @param \DateTimeImmutable $now     Current time.
	 * @throws LifecycleException When the time is not valid.
	 */
	private static function check_pickup_time( Booking $booking, \DateTimeImmutable $time, \DateTimeImmutable $now ): void {
		self::check_not_future( $time, $now );
		if ( $time < $booking->start ) {
			throw new LifecycleException( __( 'Items cannot be picked up before the rental starts.', 'rentpilot' ) );
		}
		if ( $time > $booking->end ) {
			throw new LifecycleException( __( 'The rental had already ended at that time. Enter the real pickup time, or cancel the rental.', 'rentpilot' ) );
		}
	}

	/**
	 * Reject pickup and return times in the future.
	 *
	 * @param \DateTimeImmutable $time Time.
	 * @param \DateTimeImmutable $now  Current time.
	 * @throws LifecycleException When the time is in the future.
	 */
	private static function check_not_future( \DateTimeImmutable $time, \DateTimeImmutable $now ): void {
		if ( $time->getTimestamp() > $now->getTimestamp() + self::FUTURE_TOLERANCE ) {
			throw new LifecycleException( __( 'The time cannot be in the future.', 'rentpilot' ) );
		}
	}
}
