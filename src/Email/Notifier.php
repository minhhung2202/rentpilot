<?php
/**
 * Sends the scheduled rental emails.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

use RentPilot\Order\OrderBookings;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;
use RentPilot\Rental\StoreSchedule;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the rentals that are due for a pickup reminder, a return reminder or an overdue
 * notice, and sends one email per order and kind. Runs from the hourly overdue check.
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
			'pickup'  => Emails::email( PickupReminder::class ),
			'return'  => Emails::email( ReturnReminder::class ),
			'overdue' => Emails::email( OverdueNotice::class ),
		);
		foreach ( $kinds as $kind => $email ) {
			if ( null !== $email && $email->is_enabled() ) {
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
		 * @since 0.1.0
		 *
		 * @param int    $hours Hours, 24 by default.
		 * @param string $kind  "pickup" or "return".
		 */
		return max( 1, (int) apply_filters( 'rentpilot_reminder_lead_hours', 24, $kind ) );
	}

	/**
	 * Send one kind of email for every order with rentals that are due.
	 *
	 * @param string             $kind  pickup, return or overdue.
	 * @param RentalEmail        $email Email.
	 * @param \DateTimeImmutable $now   Current time.
	 */
	private function send_due( string $kind, RentalEmail $email, \DateTimeImmutable $now ): void {
		$lead  = 'overdue' === $kind ? 0 : self::lead_hours( $kind );
		$ahead = $now->modify( '+' . ( $lead + 48 ) . ' hours' );
		$query = array(
			'pickup'  => array(
				'statuses'   => array( Booking::STATUS_RESERVED ),
				// A day rental starts at midnight but is picked up at opening time.
				'start_from' => $now->modify( '-1 day' ),
				'start_to'   => $ahead,
				'orderby'    => 'start',
			),
			'return'  => array(
				'statuses' => array( Booking::STATUS_PICKED_UP ),
				'end_from' => $now,
				'end_to'   => $ahead,
				'orderby'  => 'end',
			),
			'overdue' => array(
				'statuses' => array( Booking::STATUS_OVERDUE ),
				'end_from' => $now->modify( '-' . self::OVERDUE_DAYS . ' days' ),
				'end_to'   => $now,
				'orderby'  => 'end',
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
			foreach ( $found['items'] as $booking ) {
				$target = $this->due( $kind, $booking, $now, $lead );
				if ( null !== $target ) {
					$due[ $booking->order_id ][] = array( $booking, $target );
				}
			}
			if ( count( $found['items'] ) < self::PAGE_SIZE ) {
				break;
			}
		}

		foreach ( $due as $order_id => $entries ) {
			$order = $this->order( (int) $order_id );
			if ( null === $order ) {
				continue;
			}
			$rentals = array();
			foreach ( $entries as $entry ) {
				$rental = RentalItem::find( $order, $entry[0]->order_item_id );
				if ( null !== $rental && $this->claim( $kind, $entry[0], $entry[1] ) ) {
					$rentals[] = $rental;
				}
			}
			if ( array() === $rentals ) {
				continue;
			}
			$sent = $email->trigger( $order, RentalRows::rows( $rentals ), $this->details( $kind, $order, $rentals ) );
			if ( ! $sent && '' !== $order->get_billing_email() ) {
				// Not sent (e.g. the mail server failed): release the claims so the next run tries again.
				foreach ( $rentals as $rental ) {
					wc_delete_order_item_meta( $rental->id(), self::meta_key( $kind ) );
				}
			}
		}
	}

	/**
	 * The pickup or return time a booking is due to be emailed about, or null when it is not
	 * due (not yet, already sent, or its order is not active).
	 *
	 * @param string             $kind    pickup, return or overdue.
	 * @param Booking            $booking Booking.
	 * @param \DateTimeImmutable $now     Current time.
	 * @param int                $lead    Hours before the pickup or return.
	 * @return string|null UTC time the email is about.
	 */
	private function due( string $kind, Booking $booking, \DateTimeImmutable $now, int $lead ): ?string {
		$order = $this->order( $booking->order_id );
		if ( null === $order || in_array( $order->get_status(), self::SKIPPED_STATUSES, true ) ) {
			return null;
		}
		if ( 'pickup' === $kind && ! in_array( $order->get_status(), self::PICKUP_STATUSES, true ) ) {
			return null;
		}
		$item = $order->get_item( $booking->order_item_id );
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return null;
		}

		$target = self::target( $kind, $booking );
		if ( (string) wc_get_order_item_meta( $item->get_id(), self::meta_key( $kind ), true ) === $target ) {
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
	 * Record, under the booking lock, that a booking is being emailed about a time; false
	 * when it changed meanwhile, was already recorded, or is being changed by another request
	 * (it is then tried again on the next run). The email itself is sent after the lock is
	 * released, so an admin action on the booking is never blocked by the mail server.
	 *
	 * @param string  $kind    pickup, return or overdue.
	 * @param Booking $booking Booking.
	 * @param string  $target  UTC time the email is about.
	 * @return bool
	 */
	private function claim( string $kind, Booking $booking, string $target ): bool {
		try {
			return (bool) $this->bookings->with_booking_lock(
				$booking->id,
				function () use ( $kind, $booking, $target ): bool {
					$current = $this->bookings->get( $booking->id );
					if ( null === $current || $current->status !== $booking->status || self::target( $kind, $current ) !== $target ) {
						return false;
					}
					$key = self::meta_key( $kind );
					if ( (string) wc_get_order_item_meta( $current->order_item_id, $key, true ) === $target ) {
						return false;
					}
					return false !== wc_update_order_item_meta( $current->order_item_id, $key, $target );
				}
			);
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Template values for an email.
	 *
	 * @param string       $kind    pickup, return or overdue.
	 * @param \WC_Order    $order   Order.
	 * @param RentalItem[] $rentals Rentals in the email.
	 * @return array<string, mixed>
	 */
	private function details( string $kind, \WC_Order $order, array $rentals ): array {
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
		$product  = $item->get_product();
		$schedule = $product instanceof \WC_Product ? StoreSchedule::for_product( $product ) : new StoreSchedule( StoreSchedule::store_settings() );
		return $at->setTime( intdiv( $schedule->opens(), 60 ), $schedule->opens() % 60 );
	}

	/**
	 * The UTC time an email kind is about: the pickup for pickup reminders, the return
	 * otherwise.
	 *
	 * @param string  $kind    pickup, return or overdue.
	 * @param Booking $booking Booking.
	 * @return string
	 */
	private static function target( string $kind, Booking $booking ): string {
		$time = 'pickup' === $kind ? $booking->start : $booking->end;
		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( BookingRepository::DATETIME );
	}

	/**
	 * Item meta key that records an email kind.
	 *
	 * @param string $kind pickup, return or overdue.
	 * @return string
	 */
	private static function meta_key( string $kind ): string {
		$keys = array(
			'pickup'  => self::META_PICKUP,
			'return'  => self::META_RETURN,
			'overdue' => self::META_OVERDUE,
		);
		return $keys[ $kind ];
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
