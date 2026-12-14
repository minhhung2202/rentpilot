<?php
/**
 * A booking row.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * One rental of one product for one period, stored in the bookings table. Times are UTC.
 */
final class Booking {

	/**
	 * Held while the item is in a cart; released when hold_expires passes.
	 */
	const STATUS_HOLD = 'hold';

	/**
	 * Ordered, not picked up yet.
	 */
	const STATUS_RESERVED = 'reserved';

	/**
	 * With the customer.
	 */
	const STATUS_PICKED_UP = 'picked_up';

	/**
	 * Past its end and not returned.
	 */
	const STATUS_OVERDUE = 'overdue';

	/**
	 * Brought back, not settled yet.
	 */
	const STATUS_RETURNED = 'returned';

	/**
	 * Returned and settled.
	 */
	const STATUS_COMPLETED = 'completed';

	/**
	 * Cancelled; frees the item.
	 */
	const STATUS_CANCELLED = 'cancelled';

	/**
	 * Dates blocked without an order, such as a booking made on another channel and imported
	 * from its calendar. Set together with a source.
	 */
	const STATUS_BLOCKED = 'blocked';

	/**
	 * Not a stored status: a reserved booking whose rental has ended with no pickup recorded.
	 * The customer did not come, or the store forgot to record the pickup; only the store knows,
	 * so the booking stays reserved until someone records the pickup or cancels it.
	 */
	const MISSED_PICKUP = 'missed_pickup';

	/**
	 * Row ID, 0 before it is saved.
	 *
	 * @var int
	 */
	public $id = 0;

	/**
	 * Product ID.
	 *
	 * @var int
	 */
	public $product_id = 0;

	/**
	 * Variation ID, 0 for none.
	 *
	 * @var int
	 */
	public $variation_id = 0;

	/**
	 * Order ID, 0 while in a cart.
	 *
	 * @var int
	 */
	public $order_id = 0;

	/**
	 * Order item ID, 0 while in a cart.
	 *
	 * @var int
	 */
	public $order_item_id = 0;

	/**
	 * Specific unit (serial) ID, null when not tracked.
	 *
	 * @var int|null
	 */
	public $unit_id = null;

	/**
	 * Number of items.
	 *
	 * @var int
	 */
	public $qty = 1;

	/**
	 * Keys of the rental extras booked with the items, one of each per item (see Extras).
	 *
	 * @var list<string>
	 */
	public $extras = array();

	/**
	 * Where a row comes from when that is not an order, such as `cart` for a shopper's cart hold
	 * or `ical` for dates blocked by an imported calendar; empty for rentals (since 1.0.1).
	 *
	 * @var string
	 */
	public $source = '';

	/**
	 * ID of the row in its source, such as the owner key of the shopper whose cart holds it, so
	 * a later sync can find it; empty for rentals (since 1.0.1).
	 *
	 * @var string
	 */
	public $source_uid = '';

	/**
	 * Status, one of the STATUS_* constants.
	 *
	 * @var string
	 */
	public $status = self::STATUS_RESERVED;

	/**
	 * Start, UTC.
	 *
	 * @var \DateTimeImmutable
	 */
	public $start;

	/**
	 * End (exclusive), UTC.
	 *
	 * @var \DateTimeImmutable
	 */
	public $end;

	/**
	 * End plus preparation buffer, UTC.
	 *
	 * @var \DateTimeImmutable
	 */
	public $blocked_until;

	/**
	 * When a cart hold expires, UTC; null for other statuses.
	 *
	 * @var \DateTimeImmutable|null
	 */
	public $hold_expires = null;

	/**
	 * When the customer picked the item up, UTC; null before.
	 *
	 * @var \DateTimeImmutable|null
	 */
	public $picked_up = null;

	/**
	 * When the item was brought back, UTC; null before.
	 *
	 * @var \DateTimeImmutable|null
	 */
	public $returned = null;

	/**
	 * Created, UTC; set on insert.
	 *
	 * @var \DateTimeImmutable|null
	 */
	public $created = null;

	/**
	 * Last updated, UTC; set on save.
	 *
	 * @var \DateTimeImmutable|null
	 */
	public $updated = null;

	/**
	 * A new booking for a product and period.
	 *
	 * @param int          $product_id     Product ID.
	 * @param RentalPeriod $period         Period.
	 * @param int          $buffer_minutes Preparation buffer after the rental.
	 * @param int          $qty            Number of items.
	 * @param string       $status         Status.
	 * @return self
	 */
	public static function create( int $product_id, RentalPeriod $period, int $buffer_minutes, int $qty = 1, string $status = self::STATUS_RESERVED ): self {
		$booking                = new self();
		$booking->product_id    = $product_id;
		$booking->qty           = max( 1, $qty );
		$booking->status        = $status;
		$booking->start         = $period->start();
		$booking->end           = $period->end();
		$booking->blocked_until = $period->blocked_until( $buffer_minutes );
		return $booking;
	}

	/**
	 * Statuses in which the item is with the customer: it stays unavailable until it is
	 * brought back, even after the planned end.
	 *
	 * @return string[]
	 */
	public static function out_statuses(): array {
		return array( self::STATUS_PICKED_UP, self::STATUS_OVERDUE );
	}

	/**
	 * Whether the item is with the customer.
	 *
	 * @return bool
	 */
	public function is_out(): bool {
		return in_array( $this->status, self::out_statuses(), true );
	}

	/**
	 * Whether the rental has ended while still reserved: no pickup was recorded.
	 *
	 * @param \DateTimeImmutable $now Current time.
	 * @return bool
	 */
	public function is_missed_pickup( \DateTimeImmutable $now ): bool {
		return self::STATUS_RESERVED === $this->status && $this->end <= $now;
	}

	/**
	 * Whether the items are still with the customer after the rental end, before an overdue
	 * check (if any) has stored the overdue status.
	 *
	 * @param \DateTimeImmutable $now Current time.
	 * @return bool
	 */
	public function is_late( \DateTimeImmutable $now ): bool {
		return self::STATUS_PICKED_UP === $this->status && $this->end <= $now;
	}

	/**
	 * Status to show: the stored status, MISSED_PICKUP for a missed pickup, or STATUS_OVERDUE
	 * for items not brought back in time.
	 *
	 * @param \DateTimeImmutable $now Current time.
	 * @return string
	 */
	public function display_status( \DateTimeImmutable $now ): string {
		if ( $this->is_missed_pickup( $now ) ) {
			return self::MISSED_PICKUP;
		}
		return $this->is_late( $now ) ? self::STATUS_OVERDUE : $this->status;
	}

	/**
	 * Until when the booking keeps its items, as a Unix timestamp: the end plus buffer, or
	 * open-ended while an item that is still out is past that time.
	 *
	 * @param \DateTimeImmutable $now Current time.
	 * @return int
	 */
	public function blocks_until( \DateTimeImmutable $now ): int {
		if ( $this->is_out() && $this->blocked_until <= $now ) {
			return PHP_INT_MAX;
		}
		return $this->blocked_until->getTimestamp();
	}

	/**
	 * Statuses during which the item is not available to others.
	 * A hold only counts until it expires; a returned or completed rental only during the
	 * buffer after its return.
	 *
	 * @return string[]
	 */
	public static function blocking_statuses(): array {
		$statuses = array( self::STATUS_HOLD, self::STATUS_RESERVED, self::STATUS_PICKED_UP, self::STATUS_OVERDUE, self::STATUS_RETURNED, self::STATUS_COMPLETED, self::STATUS_BLOCKED );

		/**
		 * Filters the booking statuses that make an item unavailable for other rentals.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $statuses Statuses.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'rentpilot_blocking_statuses', $statuses ) ) );
	}
}
