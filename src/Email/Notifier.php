<?php
/**
 * Sends the scheduled rental emails.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

use RentPilot\Order\MissedPickups;
use RentPilot\Order\OrderBatch;
use RentPilot\Order\OrderBookings;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;
use RentPilot\Rental\StoreSchedule;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the rentals that are due for a pickup reminder, a return reminder or an overdue
 * notice, and the rentals whose pickup time has passed with no pickup recorded (an email to
 * the store), and sends one email per order and kind (one email per run for the store). Runs from the hourly overdue check.
 *
 * Each rental item remembers which pickup or return time it was reminded about (item meta),
 * so it is reminded once, and again only when its booking is moved to another time.
 * Rentals booked by the day are reminded relative to the store's opening time on the pickup
 * or return day, not midnight.
 */
final class Notifier {

	/**
	 * Item meta: pickup time (UTC) the customer was reminded of.
	 */
	const META_PICKUP = '_rentpilot_pickup_reminded';

	/**
	 * Item meta: return time (UTC) the customer was reminded of.
	 */
	const META_RETURN = '_rentpilot_return_reminded';

	/**
	 * Item meta: return time (UTC) the customer was told was missed.
	 */
	const META_OVERDUE = '_rentpilot_overdue_notified';

	/**
	 * Item meta: pickup time (UTC) reported as passed with no pickup recorded (the
	 * rentpilot_pickups_not_recorded action fired; the store email may be turned off).
	 */
	const META_PICKUP_LATE = '_rentpilot_pickup_not_recorded_noted';

	/**
	 * Item meta: pickup time (UTC) the store was emailed about (pickup not recorded). Missed
	 * pickup emails skip these rentals.
	 */
	const META_PICKUP_LATE_EMAILED = '_rentpilot_pickup_not_recorded_emailed';

	/**
	 * Item meta: pickup time (UTC) whose pickup-not-recorded email failed and is tried again.
	 */
	const META_PICKUP_LATE_RETRY = '_rentpilot_pickup_not_recorded_retry';

	/**
	 * Claim of a rental not emailed about this time before.
	 */
	const CLAIM_NEW = 'new';

	/**
	 * Claim of a rental whose pickup-not-recorded email is tried again.
	 */
	const CLAIM_RETRY = 'retry';

	/**
	 * Bookings read per query.
	 */
	const PAGE_SIZE = 100;

	/**
	 * Most queries per kind and run; what is left is sent on the next run.
	 */
	const MAX_PAGES = 10;

	/**
	 * Overdue rentals older than this many days get no notice (for example when the email
	 * was just turned on).
	 */
	const OVERDUE_DAYS = 7;

	/**
	 * Order statuses whose reserved rentals get a pickup reminder.
	 */
	const PICKUP_STATUSES = array( 'processing', 'completed', 'on-hold' );

	/**
	 * Order statuses whose rentals get no email.
	 */
	const SKIPPED_STATUSES = array( 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'checkout-draft' );

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Orders read during this run, by ID.
	 *
	 * @var array<int, \WC_Order|null>
	 */
	private $orders = array();


	/**
	 * Create the notifier.
	 *
	 * @param BookingRepository $bookings Bookings storage.
	 */
	public function __construct( BookingRepository $bookings ) {
		$this->bookings = $bookings;
	}

	/**
	 * Send every email that is due.
	 *
	 * @param \DateTimeImmutable $now Current time.
	 */
	public function run( \DateTimeImmutable $now ): void {
		$this->orders = array();
		$kinds        = array(
			'pickup'      => Emails::email( PickupReminder::class ),
			'return'      => Emails::email( ReturnReminder::class ),
			'overdue'     => Emails::email( OverdueNotice::class ),
			'pickup_late' => Emails::email( PickupNotRecordedNotice::class ),
		);
		foreach ( $kinds as $kind => $email ) {
			// Pickups not recorded are also reported to the rentpilot_pickups_not_recorded action
			// when the email is turned off.
			if ( null !== $email && ( $email->is_enabled() || 'pickup_late' === $kind ) ) {
				$this->send_due( $kind, $email, $now );
			}
		}
		$this->orders = array();
	}

	/**
	 * Hours before a pickup or return that its reminder is sent.
	 *
	 * @param string $kind pickup or return.
	 * @return int
	 */
	public static function lead_hours( string $kind ): int {
		/**
		 * Filters how many hours before a pickup or return the reminder email is sent. For
		 * rentals booked by the day, it counts from the store's opening time on that day.
		 * Reminders are checked hourly, so they may arrive up to an hour later.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $hours Hours, 24 by default.
		 * @param string $kind  "pickup" or "return".
		 */
		return max( 1, (int) apply_filters( 'rentpilot_reminder_lead_hours', 24, $kind ) );
	}

	/**
	 * Minutes after the pickup time of a rental booked with times that the store is told no
	 * pickup was recorded.
	 *
	 * @return int
	 */
	public static function pickup_late_minutes(): int {
		/**
		 * Filters how many minutes after the pickup time of a rental booked with times the
		 * store is told that no pickup was recorded. Rentals booked by the day are checked at
		 * the store's closing time on the pickup day. Checked hourly, so the email may arrive
		 * up to an hour later.
		 *
		 * @since 1.0.0
		 *
		 * @param int $minutes Minutes, 60 by default.
		 */
		return max( 0, (int) apply_filters( 'rentpilot_pickup_late_minutes', 60 ) );
	}

	/**
	 * Most closed days in a row skipped when a late pickup moves to the next opening time.
	 */
	const MAX_CLOSED_DAYS = 31;

	/**
	 * Time rentals booked by the day are checked for late pickups when the store has set no
	 * closing time (18:00), so the store is not emailed at midnight and one-day rentals are
	 * checked too.
	 */
	const DEFAULT_CLOSES = 1080;

	/**
	 * When a pickup counts as late: the pickup time plus pickup_late_minutes(), or for a
	 * rental booked by the day, the store's closing time on the pickup day (when no closing
	 * time is set: 18:00, or pickup_late_minutes() after opening time when the store opens
	 * later). When the late time of a rental booked with times falls after closing time, it
	 * moves to opening time on the next day the store is open (when an opening time is set).
	 *
	 * @param Booking                $booking Booking.
	 * @param \WC_Order_Item_Product $item    Order item.
	 * @return \DateTimeImmutable
	 */
	public static function pickup_late_at( Booking $booking, \WC_Order_Item_Product $item ): \DateTimeImmutable {
		$schedule = self::schedule( $item );
		$closes   = $schedule->closes();
		$opens    = $schedule->opens();
		$day      = $booking->start->setTimezone( wp_timezone() )->setTime( 0, 0 );

		if ( 'yes' !== $item->get_meta( OrderBookings::META_USES_TIME ) ) {
			// No closing time set: check at 18:00, or after opening time when the store opens
			// later, still before the day ends.
			if ( 1440 === $closes ) {
				$closes = min( 1439, max( self::DEFAULT_CLOSES, $opens + self::pickup_late_minutes() ) );
			}
			return $day->setTime( intdiv( $closes, 60 ), $closes % 60 );
		}

		$late = $booking->start->modify( '+' . self::pickup_late_minutes() . ' minutes' );
		if ( 1440 === $closes || 0 === $opens ) {
			// No closing time, or no opening time to move a late check to (it would be midnight).
			return $late;
		}
		$closing = $day->setTime( intdiv( $closes, 60 ), $closes % 60 );
		if ( $booking->start < $closing && $late > $closing ) {
			// Picked up shortly before closing: check when the store opens again.
			$next = $day->modify( '+1 day' );
			$days = 0;
			while ( $days < self::MAX_CLOSED_DAYS && $schedule->is_closed( $next ) ) {
				$next = $next->modify( '+1 day' );
				++$days;
			}
			return $next->setTime( intdiv( $opens, 60 ), $opens % 60 );
		}
		return $late;
	}

	/**
	 * Whether a rental's pickup time has passed with no pickup recorded while it is still
	 * running (after its end it is a missed pickup).
	 *
	 * @param Booking                $booking Booking.
	 * @param \WC_Order_Item_Product $item    Order item.
	 * @param \DateTimeImmutable     $now     Current time.
	 * @return bool
	 */
	public static function is_pickup_late( Booking $booking, \WC_Order_Item_Product $item, \DateTimeImmutable $now ): bool {
		return Booking::STATUS_RESERVED === $booking->status && $now < $booking->end && $now >= self::pickup_late_at( $booking, $item );
	}

	/**
	 * Send one kind of email for every order with rentals that are due.
	 *
	 * @param string             $kind  pickup, return, overdue or pickup_late.
	 * @param RentalEmail        $email Email.
	 * @param \DateTimeImmutable $now   Current time.
	 */
	private function send_due( string $kind, RentalEmail $email, \DateTimeImmutable $now ): void {
		$enabled = $email->is_enabled();
		$lead    = in_array( $kind, array( 'pickup', 'return' ), true ) ? self::lead_hours( $kind ) : 0;
		$ahead   = $now->modify( '+' . ( $lead + 48 ) . ' hours' );
		$query   = array(
			'pickup'      => array(
				'statuses'   => array( Booking::STATUS_RESERVED ),
				// A day rental starts at midnight but is picked up at opening time.
				'start_from' => $now->modify( '-1 day' ),
				'start_to'   => $ahead,
				'orderby'    => 'start',
			),
			'return'      => array(
				'statuses' => array( Booking::STATUS_PICKED_UP ),
				'end_from' => $now,
				'end_to'   => $ahead,
				'orderby'  => 'end',
			),
			'overdue'     => array(
				'statuses' => array( Booking::STATUS_OVERDUE ),
				'end_from' => $now->modify( '-' . self::OVERDUE_DAYS . ' days' ),
				'end_to'   => $now,
				'orderby'  => 'end',
			),
			// Started and not ended. A late time lies at most the filtered delay plus a day and
			// MAX_CLOSED_DAYS closed days after the start (pickup shortly before closing).
			'pickup_late' => array(
				'statuses'   => array( Booking::STATUS_RESERVED ),
				'start_from' => $now->modify( '-' . ( ( self::MAX_CLOSED_DAYS + 2 ) * 1440 + self::pickup_late_minutes() ) . ' minutes' ),
				'start_to'   => $now,
				'end_from'   => $now,
				'orderby'    => 'start',
			),
		)[ $kind ];

		$due = array();
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$found = $this->bookings->search(
				$query + array(
					'limit'  => self::PAGE_SIZE,
					'offset' => $page * self::PAGE_SIZE,
				)
			);
			$this->load_orders( $found['items'] );
			foreach ( $found['items'] as $booking ) {
				$target = $this->due( $kind, $booking, $now, $lead, $enabled );
				if ( null !== $target ) {
					$due[ $booking->order_id ][] = array( $booking, $target );
				}
			}
			if ( count( $found['items'] ) < self::PAGE_SIZE ) {
				break;
			}
		}

		$batches = array();
		foreach ( $due as $order_id => $entries ) {
			$order = $this->order( (int) $order_id );
			if ( null === $order ) {
				continue;
			}
			$rentals  = array();
			$bookings = array();
			$targets  = array();
			foreach ( $entries as $entry ) {
				$rental = RentalItem::find( $order, $entry[0]->order_item_id );
				$claim  = null === $rental ? '' : $this->claim( $kind, $entry[0], $entry[1] );
				if ( '' === $claim ) {
					continue;
				}
				$rentals[] = $rental;
				$targets[] = $entry[1];
				if ( self::CLAIM_NEW === $claim ) {
					$bookings[] = $entry[0];
				}
			}
			if ( array() === $rentals ) {
				continue;
			}
			$batches[] = array(
				'order'    => $order,
				'rentals'  => $rentals,
				'bookings' => $bookings,
				'targets'  => $targets,
			);
		}

		if ( 'pickup_late' === $kind ) {
			$this->send_pickups_not_recorded( $email, $batches );
			return;
		}

		foreach ( $batches as $batch ) {
			$sent = $email->trigger( $batch['order'], RentalRows::rows( $batch['rentals'] ), $this->details( $kind, $batch['order'], $batch['rentals'] ) );
			if ( ! $sent && '' !== (string) $email->get_recipient() ) {
				// Not sent (e.g. the mail server failed): release the claims so the next run tries again.
				$this->release( $kind, $batch['rentals'] );
			}
		}
	}

	/**
	 * Report the rentals whose pickup was not recorded: an action per order, then one email to
	 * the store that lists every order of this run.
	 *
	 * Rentals whose email is tried again are emailed but not reported to the action again.
	 *
	 * @param RentalEmail                                                                                  $email   Email.
	 * @param list<array{order: \WC_Order, rentals: RentalItem[], bookings: Booking[], targets: string[]}> $batches Rentals by order.
	 * @throws \Throwable When sending the email fails with an error (the rentals are emailed again next run).
	 */
	private function send_pickups_not_recorded( RentalEmail $email, array $batches ): void {
		foreach ( $batches as $batch ) {
			if ( array() === $batch['bookings'] ) {
				continue;
			}
			/**
			 * Fires when the pickup time of rentals of an order has passed with no pickup recorded,
			 * while the rentals are still running. Fires once per rental, also when the store email
			 * is turned off.
			 *
			 * @since 1.0.0
			 *
			 * @param \WC_Order $order    Order.
			 * @param Booking[] $bookings Reserved bookings whose pickup was not recorded.
			 */
			do_action( 'rentpilot_pickups_not_recorded', $batch['order'], $batch['bookings'] );
		}
		if ( array() === $batches || ! $email instanceof PickupNotRecordedNotice || ! $email->is_enabled() ) {
			return;
		}

		$orders = array();
		foreach ( $batches as $batch ) {
			$orders[] = array(
				'order'   => $batch['order'],
				'rentals' => RentalRows::rows( $batch['rentals'] ),
			);
		}
		try {
			$sent = $email->trigger_digest( $orders );
		} catch ( \Throwable $e ) {
			// Email them again on the next run, then let the error be reported as usual.
			$this->mark( self::META_PICKUP_LATE_RETRY, $batches );
			throw $e;
		}
		if ( $sent ) {
			// The store has been told: no missed pickup email for these rentals later.
			$this->mark( self::META_PICKUP_LATE_EMAILED, $batches );
			$this->unmark( self::META_PICKUP_LATE_RETRY, $batches );
		} elseif ( '' !== (string) $email->get_recipient() ) {
			// Not sent (e.g. the mail server failed): email them again on the next run.
			$this->mark( self::META_PICKUP_LATE_RETRY, $batches );
		}
	}

	/**
	 * Remove a record from each rental of the batches.
	 *
	 * @param string                             $key     Item meta key.
	 * @param list<array{rentals: RentalItem[]}> $batches Rentals by order.
	 */
	private function unmark( string $key, array $batches ): void {
		foreach ( $batches as $batch ) {
			foreach ( $batch['rentals'] as $rental ) {
				wc_delete_order_item_meta( $rental->id(), $key );
			}
		}
	}

	/**
	 * Record the pickup time on each rental of the batches.
	 *
	 * @param string                                                $key     Item meta key.
	 * @param list<array{rentals: RentalItem[], targets: string[]}> $batches Rentals by order.
	 */
	private function mark( string $key, array $batches ): void {
		foreach ( $batches as $batch ) {
			foreach ( $batch['rentals'] as $i => $rental ) {
				wc_update_order_item_meta( $rental->id(), $key, $batch['targets'][ $i ] );
			}
		}
	}

	/**
	 * Release the claims of rentals whose email was not sent, so the next run tries again.
	 *
	 * @param string       $kind    pickup, return, overdue or pickup_late.
	 * @param RentalItem[] $rentals Rentals.
	 */
	private function release( string $kind, array $rentals ): void {
		foreach ( $rentals as $rental ) {
			wc_delete_order_item_meta( $rental->id(), self::meta_key( $kind ) );
		}
	}

	/**
	 * The pickup or return time a booking is due to be emailed about, or null when it is not
	 * due (not yet, already sent, or its order is not active).
	 *
	 * @param string             $kind    pickup, return, overdue or pickup_late.
	 * @param Booking            $booking Booking.
	 * @param \DateTimeImmutable $now     Current time.
	 * @param int                $lead    Hours before the pickup or return.
	 * @param bool               $enabled Whether the email is turned on (a failed pickup-not-recorded
	 *                                    email is tried again only then).
	 * @return string|null UTC time the email is about.
	 */
	private function due( string $kind, Booking $booking, \DateTimeImmutable $now, int $lead, bool $enabled ): ?string {
		$order = $this->order( $booking->order_id );
		if ( null === $order || in_array( $order->get_status(), self::SKIPPED_STATUSES, true ) ) {
			return null;
		}
		if ( 'pickup' === $kind && ! in_array( $order->get_status(), self::PICKUP_STATUSES, true ) ) {
			return null;
		}
		// The store is told about the same orders as for missed pickups (not completed ones).
		if ( 'pickup_late' === $kind && ! MissedPickups::reports_order( $order ) ) {
			return null;
		}
		$item = OrderBatch::line( $order, $booking->order_item_id );
		if ( null === $item ) {
			return null;
		}

		$target = self::target( $kind, $booking );
		if ( 'pickup_late' === $kind ) {
			if ( ! self::is_pickup_late( $booking, $item, $now ) ) {
				return null;
			}
			if ( (string) $item->get_meta( self::META_PICKUP_LATE ) !== $target ) {
				return $target;
			}
			// Already reported: due again only when its email failed and the email is on.
			$retry = $enabled && (string) $item->get_meta( self::META_PICKUP_LATE_RETRY ) === $target;
			return $retry ? $target : null;
		}
		// Read from the loaded item; claim() checks again under the lock.
		if ( (string) $item->get_meta( self::meta_key( $kind ) ) === $target ) {
			return null;
		}
		if ( 'overdue' === $kind ) {
			return $target;
		}

		$event   = self::event( $kind, $booking, $item );
		$send_at = $event->modify( '-' . $lead . ' hours' );
		if ( $now < $send_at || $now >= $event ) {
			return null;
		}
		// Ordered or paid after the reminder time: the order email has just told the customer.
		$ordered = $order->get_date_paid() ?? $order->get_date_created();
		if ( 'pickup' === $kind && null !== $ordered && $ordered->getTimestamp() > $send_at->getTimestamp() ) {
			return null;
		}
		// Picked up after the reminder time: the customer has just been told the return time.
		if ( 'return' === $kind && null !== $booking->picked_up && $booking->picked_up > $send_at ) {
			return null;
		}
		return $target;
	}

	/**
	 * Record, under the booking lock, that a booking is being emailed about a time; not claimed
	 * when it changed meanwhile, was already recorded, or is being changed by another request
	 * (it is then tried again on the next run). The email itself is sent after the lock is
	 * released, so an admin action on the booking is never blocked by the mail server.
	 *
	 * A pickup not recorded that was already reported but whose email failed is claimed as a
	 * retry: it is emailed again, not reported again.
	 *
	 * @param string  $kind    pickup, return, overdue or pickup_late.
	 * @param Booking $booking Booking.
	 * @param string  $target  UTC time the email is about.
	 * @return string CLAIM_NEW, CLAIM_RETRY, or '' when not claimed.
	 */
	private function claim( string $kind, Booking $booking, string $target ): string {
		try {
			return (string) $this->bookings->with_booking_lock(
				$booking->id,
				function () use ( $kind, $booking, $target ): string {
					$current = $this->bookings->get( $booking->id );
					if ( null === $current || $current->status !== $booking->status || self::target( $kind, $current ) !== $target ) {
						return '';
					}
					$item = $current->order_item_id;
					$key  = self::meta_key( $kind );
					if ( (string) wc_get_order_item_meta( $item, $key, true ) !== $target ) {
						if ( 'pickup_late' === $kind ) {
							// A retry left from an earlier pickup time no longer applies.
							wc_delete_order_item_meta( $item, self::META_PICKUP_LATE_RETRY );
						}
						return false !== wc_update_order_item_meta( $item, $key, $target ) ? self::CLAIM_NEW : '';
					}
					if ( 'pickup_late' === $kind && (string) wc_get_order_item_meta( $item, self::META_PICKUP_LATE_RETRY, true ) === $target ) {
						return wc_delete_order_item_meta( $item, self::META_PICKUP_LATE_RETRY ) ? self::CLAIM_RETRY : '';
					}
					return '';
				}
			);
		} catch ( \RuntimeException $e ) {
			return '';
		}
	}

	/**
	 * Template values for an email.
	 *
	 * @param string       $kind    pickup, return, overdue or pickup_late.
	 * @param \WC_Order    $order   Order.
	 * @param RentalItem[] $rentals Rentals in the email.
	 * @return array<string, mixed>
	 */
	private function details( string $kind, \WC_Order $order, array $rentals ): array {
		if ( 'pickup_late' === $kind ) {
			return array();
		}
		$hours = RentalRows::opening_hours( RentalRows::schedule( $rentals ) );
		if ( 'pickup' === $kind ) {
			return array(
				'payment_pending' => $order->has_status( 'on-hold' ),
				'opening_hours'   => $hours,
			);
		}
		$late_fee = false;
		foreach ( $rentals as $rental ) {
			$late_fee = $late_fee || Emails::has_late_fee( $rental );
		}
		return array(
			'late_fee'      => $late_fee,
			'opening_hours' => $hours,
		);
	}

	/**
	 * When the pickup or return happens: the booked time, or for rentals booked by the day,
	 * the store's opening time on the pickup or return day.
	 *
	 * @param string                 $kind    pickup or return.
	 * @param Booking                $booking Booking.
	 * @param \WC_Order_Item_Product $item    Order item.
	 * @return \DateTimeImmutable
	 */
	private static function event( string $kind, Booking $booking, \WC_Order_Item_Product $item ): \DateTimeImmutable {
		$time = 'pickup' === $kind ? $booking->start : $booking->end;
		if ( 'yes' === $item->get_meta( OrderBookings::META_USES_TIME ) ) {
			return $time;
		}

		$day = (string) $item->get_meta( 'pickup' === $kind ? OrderBookings::META_START : OrderBookings::META_END );
		$at  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
		if ( false === $at ) {
			return $time;
		}
		$schedule = self::schedule( $item );
		return $at->setTime( intdiv( $schedule->opens(), 60 ), $schedule->opens() % 60 );
	}

	/**
	 * Opening days and hours that apply to an order item's product.
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @return StoreSchedule
	 */
	private static function schedule( \WC_Order_Item_Product $item ): StoreSchedule {
		$product = $item->get_product();
		return $product instanceof \WC_Product ? StoreSchedule::for_product( $product ) : new StoreSchedule( StoreSchedule::store_settings() );
	}

	/**
	 * The UTC time an email kind is about: the pickup for pickup reminders and pickups not
	 * recorded, the return otherwise.
	 *
	 * @param string  $kind    pickup, return, overdue or pickup_late.
	 * @param Booking $booking Booking.
	 * @return string
	 */
	private static function target( string $kind, Booking $booking ): string {
		$time = in_array( $kind, array( 'pickup', 'pickup_late' ), true ) ? $booking->start : $booking->end;
		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( BookingRepository::DATETIME );
	}

	/**
	 * Item meta key that records an email kind.
	 *
	 * @param string $kind pickup, return, overdue or pickup_late.
	 * @return string
	 */
	private static function meta_key( string $kind ): string {
		$keys = array(
			'pickup'      => self::META_PICKUP,
			'return'      => self::META_RETURN,
			'overdue'     => self::META_OVERDUE,
			'pickup_late' => self::META_PICKUP_LATE,
		);
		return $keys[ $kind ];
	}

	/**
	 * Read the orders of some bookings that are not read yet, with one query.
	 *
	 * @param Booking[] $bookings Bookings.
	 */
	private function load_orders( array $bookings ): void {
		$ids = array();
		foreach ( $bookings as $booking ) {
			if ( ! array_key_exists( $booking->order_id, $this->orders ) ) {
				$ids[] = $booking->order_id;
			}
		}
		$loaded = OrderBatch::load( $ids );
		foreach ( $ids as $id ) {
			$this->orders[ $id ] = $loaded[ $id ] ?? null;
		}
	}

	/**
	 * An order, read once per run.
	 *
	 * @param int $order_id Order ID.
	 * @return \WC_Order|null
	 */
	private function order( int $order_id ): ?\WC_Order {
		if ( ! array_key_exists( $order_id, $this->orders ) ) {
			$order                     = wc_get_order( $order_id );
			$this->orders[ $order_id ] = $order instanceof \WC_Order ? $order : null;
		}
		return $this->orders[ $order_id ];
	}
}
