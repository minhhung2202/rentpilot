<?php
/**
 * Rental emails: registration and triggers.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

use RentPilot\Order\OrderCompletion;
use RentPilot\Order\RentalActions;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the rental emails with WooCommerce, sends the return summary when a rental is
 * settled, adds a short rental section to the customer's order emails, and fills the email
 * previews with sample rentals.
 */
final class Emails {

	/**
	 * Email group shown in WooCommerce › Settings › Emails.
	 */
	const GROUP = 'rentpilot-rentals';

	/**
	 * Email classes, by the key they are registered under.
	 */
	const CLASSES = array(
		'RentPilot_Pickup_Reminder'     => PickupReminder::class,
		'RentPilot_Return_Reminder'     => ReturnReminder::class,
		'RentPilot_Overdue'             => OverdueNotice::class,
		'RentPilot_Return_Summary'      => ReturnSummary::class,
		'RentPilot_Rental_Cancelled'    => RentalCancelled::class,
		'RentPilot_Missed_Pickup'       => MissedPickupNotice::class,
		'RentPilot_Pickup_Not_Recorded' => PickupNotRecordedNotice::class,
	);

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
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'woocommerce_email_classes', array( $this, 'add_classes' ) );
		add_filter( 'woocommerce_email_groups', array( $this, 'add_group' ) );
		add_filter( 'woocommerce_prepare_email_for_preview', array( $this, 'preview' ) );
		// The refund email switches its ID to "partially refunded" for partial refunds.
		add_filter( 'woocommerce_email_enabled_customer_refunded_order', array( $this, 'skip_deposit_refund_email' ), 10, 3 );
		add_filter( 'woocommerce_email_enabled_customer_partially_refunded_order', array( $this, 'skip_deposit_refund_email' ), 10, 3 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hidden_meta' ) );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'order_email_section' ), 10, 4 );
		// After OrderCompletion (priority 20), so the last step of an order sends the final summary.
		add_action( 'rentpilot_booking_completed', array( $this, 'send_return_summary' ), 30, 2 );
		add_action( 'rentpilot_booking_cancelled', array( $this, 'send_cancelled' ), 30, 2 );
		add_filter( 'woocommerce_email_enabled_customer_completed_order', array( $this, 'skip_completed_email' ), 10, 2 );
		add_action( 'rentpilot_pickups_missed', array( $this, 'send_missed_pickup' ), 10, 2 );
	}

	/**
	 * A registered rental email, null when WooCommerce has not loaded it.
	 *
	 * @param string $class_name Email class.
	 * @return RentalEmail|null
	 */
	public static function email( string $class_name ): ?RentalEmail {
		$key = array_search( $class_name, self::CLASSES, true );
		if ( false === $key || ! function_exists( 'WC' ) ) {
			return null;
		}
		$emails = WC()->mailer()->get_emails();
		$email  = $emails[ $key ] ?? null;
		return $email instanceof RentalEmail ? $email : null;
	}

	/**
	 * Whether a rental charges a late fee when it comes back late.
	 *
	 * @param RentalItem $rental Rental item.
	 * @return bool
	 */
	public static function has_late_fee( RentalItem $rental ): bool {
		$rule = $rental->late_fee_rule();
		return in_array( (string) ( $rule['type'] ?? 'none' ), array( 'hour', 'day' ), true ) && (float) ( $rule['amount'] ?? 0 ) > 0;
	}

	/**
	 * Add the rental emails.
	 *
	 * @param array<string, \WC_Email> $emails Emails.
	 * @return array<string, \WC_Email>
	 */
	public function add_classes( $emails ) {
		$emails = (array) $emails;
		foreach ( self::CLASSES as $key => $class_name ) {
			$emails[ $key ] = new $class_name();
		}
		return $emails;
	}

	/**
	 * Add the Rentals email group.
	 *
	 * @param array<string, string> $groups Groups.
	 * @return array<string, string>
	 */
	public function add_group( $groups ) {
		$groups                = (array) $groups;
		$groups[ self::GROUP ] = __( 'Rentals', 'rentpilot' );
		return $groups;
	}

	/**
	 * Fill a rental email's preview with sample rentals.
	 *
	 * @param mixed $email Email being previewed.
	 * @return mixed
	 */
	public function preview( $email ) {
		if ( $email instanceof RentalEmail ) {
			$when = 'upcoming';
			if ( $email instanceof OverdueNotice || $email instanceof MissedPickupNotice ) {
				$when = 'ended';
			} elseif ( $email instanceof PickupNotRecordedNotice ) {
				$when = 'started';
			}
			$email->rentals = RentalRows::sample( $when );
			$email->details = $email->sample_details();
		}
		return $email;
	}

	/**
	 * Do not send WooCommerce's refund email for the deposit refund of a settlement: the
	 * rental return summary tells the customer about it (unless that email is turned off).
	 *
	 * @param mixed $enabled Whether the email is enabled.
	 * @param mixed $order   Order.
	 * @param mixed $email   Refund email.
	 * @return mixed
	 */
	public function skip_deposit_refund_email( $enabled, $order = null, $email = null ) {
		if ( ! $enabled || ! $order instanceof \WC_Order || ! $email instanceof \WC_Email_Customer_Refunded_Order ) {
			return $enabled;
		}
		$summary = self::email( ReturnSummary::class );
		if ( null === $summary || ! $summary->is_enabled() ) {
			return $enabled;
		}
		if ( RentalActions::is_settling() ) {
			return false;
		}

		// Emails sent later (deferred) are matched by the refund saved on the rental.
		$refund = $email->refund;
		if ( $refund instanceof \WC_Abstract_Order ) {
			foreach ( RentalItem::all( $order ) as $rental ) {
				if ( (string) $refund->get_id() === $rental->value( RentalItem::META_REFUND_ID ) ) {
					return false;
				}
			}
		}
		return $enabled;
	}

	/**
	 * Keep the email records out of the editable item meta.
	 *
	 * @param string[] $keys Hidden meta keys.
	 * @return string[]
	 */
	public function hidden_meta( $keys ) {
		return array_merge( (array) $keys, array( Notifier::META_PICKUP, Notifier::META_RETURN, Notifier::META_OVERDUE, Notifier::META_PICKUP_LATE, Notifier::META_PICKUP_LATE_EMAILED, Notifier::META_PICKUP_LATE_RETRY, RentalActions::META_MISSED_PICKUP ) );
	}

	/**
	 * Add a short rental section (deposit, late returns, opening hours) to the customer's
	 * order emails while the order has rentals waiting for pickup. Pickup and return times
	 * are already listed with each item.
	 *
	 * @param mixed $order         Order.
	 * @param mixed $sent_to_admin Whether the email goes to the store.
	 * @param mixed $plain_text    Whether it is plain text.
	 * @param mixed $email         Email.
	 */
	public function order_email_section( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof \WC_Order || ! $email instanceof \WC_Email ) {
			return;
		}

		/**
		 * Filters the customer emails that get the rental section.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $email_ids Email IDs.
		 */
		$ids = (array) apply_filters( 'rentpilot_order_email_ids', array( 'customer_processing_order', 'customer_on_hold_order', 'customer_completed_order' ) );
		if ( ! in_array( $email->id, $ids, true ) ) {
			return;
		}

		$rentals = RentalItem::all( $order );
		if ( array() === $rentals || ! $this->has_reserved( $order ) ) {
			return;
		}

		$deposit  = 0.0;
		$late_fee = false;
		foreach ( $rentals as $rental ) {
			$deposit += $rental->deposit_paid();
			$late_fee = $late_fee || self::has_late_fee( $rental );
		}

		wc_get_template(
			$plain_text ? 'emails/plain/rentpilot-order-rental-details.php' : 'emails/rentpilot-order-rental-details.php',
			array(
				'order'         => $order,
				'deposit'       => $deposit,
				'late_fee'      => $late_fee,
				'opening_hours' => RentalRows::opening_hours( RentalRows::schedule( $rentals ) ),
				'email'         => $email,
			),
			'',
			RENTPILOT_PATH . 'templates/'
		);
	}

	/**
	 * Send the return summary once a rental is settled.
	 *
	 * @param mixed $booking Completed booking.
	 * @param mixed $order   Order.
	 */
	public function send_return_summary( $booking, $order = null ): void {
		if ( ! $booking instanceof Booking ) {
			return;
		}
		$email = self::email( ReturnSummary::class );
		if ( null === $email || ! $email->is_enabled() ) {
			return;
		}
		$order  = wc_get_order( $booking->order_id );
		$rental = $order instanceof \WC_Order ? RentalItem::find( $order, $booking->order_item_id ) : null;
		if ( null === $rental ) {
			return;
		}
		if ( OrderCompletion::completed_by( $rental->order() ) === $booking->id ) {
			$this->send_final_summary( $email, $rental->order() );
			return;
		}

		$kept    = $rental->amount( RentalItem::META_DEPOSIT_KEPT );
		$refund  = $rental->amount( RentalItem::META_DEPOSIT_REFUNDED );
		$late    = $rental->amount( RentalItem::META_LATE_FEE );
		$damage  = $rental->amount( RentalItem::META_DAMAGE_FEE );
		$owed    = $rental->amount( RentalItem::META_OWED );
		$deposit = $kept + $refund;
		if ( $deposit <= 0 && $late <= 0 && $damage <= 0 && $owed <= 0 ) {
			return;
		}

		$email->trigger(
			$rental->order(),
			array( RentalRows::row( $rental ) ),
			array(
				'deposit'     => $deposit,
				'late_fee'    => $late,
				'damage_fee'  => $damage,
				'damage_note' => $rental->value( RentalItem::META_DAMAGE_NOTE ),
				'refund'      => $refund,
				'owed'        => $owed,
				'currency'    => $rental->order()->get_currency(),
			)
		);
	}

	/**
	 * Do not send WooCommerce's "Completed order" email for an order RentPilot completed when
	 * its last rental was settled or cancelled: the final return summary replaces it (unless
	 * that email is turned off). Orders completed by the store keep WooCommerce's email.
	 *
	 * @param mixed $enabled Whether the email is enabled.
	 * @param mixed $order   Order.
	 * @return mixed
	 */
	public function skip_completed_email( $enabled, $order = null ) {
		if ( ! $enabled || ! $order instanceof \WC_Order || 0 === OrderCompletion::completed_by( $order ) ) {
			return $enabled;
		}
		$summary = self::email( ReturnSummary::class );
		if ( null === $summary || ! $summary->is_enabled() ) {
			return $enabled;
		}

		/**
		 * Filters whether WooCommerce's "Completed order" email is also sent for an order that
		 * RentPilot completed after its last rental (the final return summary is sent either way).
		 *
		 * @since 0.1.0
		 *
		 * @param bool      $send  Whether to send it. Default false.
		 * @param \WC_Order $order Order.
		 */
		return (bool) apply_filters( 'rentpilot_send_wc_completed_email', false, $order ) ? $enabled : false;
	}

	/**
	 * Send the final return summary of an order whose last rental was just settled or
	 * cancelled: every settled rental with the deposit totals, and the cancelled ones.
	 *
	 * @param RentalEmail $email Return summary email.
	 * @param \WC_Order   $order Completed order.
	 */
	private function send_final_summary( RentalEmail $email, \WC_Order $order ): void {
		$settled   = array();
		$cancelled = array();
		$details   = array(
			'deposit'     => 0.0,
			'late_fee'    => 0.0,
			'damage_fee'  => 0.0,
			'damage_note' => '',
			'refund'      => 0.0,
			'owed'        => 0.0,
			'currency'    => $order->get_currency(),
			'final'       => true,
		);
		$notes     = array();
		$rentals   = RentalItem::all( $order );
		foreach ( $rentals as $rental ) {
			$booking = $rental->booking_id() > 0 ? $this->bookings->get( $rental->booking_id() ) : null;
			if ( null === $booking || Booking::STATUS_COMPLETED !== $booking->status ) {
				$cancelled[] = $rental->item()->get_name();
				continue;
			}
			$settled[]              = $rental;
			$details['deposit']    += $rental->amount( RentalItem::META_DEPOSIT_KEPT ) + $rental->amount( RentalItem::META_DEPOSIT_REFUNDED );
			$details['late_fee']   += $rental->amount( RentalItem::META_LATE_FEE );
			$details['damage_fee'] += $rental->amount( RentalItem::META_DAMAGE_FEE );
			$details['refund']     += $rental->amount( RentalItem::META_DEPOSIT_REFUNDED );
			$details['owed']       += $rental->amount( RentalItem::META_OWED );
			$note                   = $rental->value( RentalItem::META_DAMAGE_NOTE );
			if ( '' !== $note ) {
				$notes[] = count( $rentals ) > 1 ? $rental->item()->get_name() . ': ' . $note : $note;
			}
		}
		$details['damage_note'] = implode( '; ', $notes );
		$details['cancelled']   = $cancelled;
		$email->trigger( $order, RentalRows::rows( $settled ), $details );
	}

	/**
	 * Tell the store about rentals of an order that ended with no pickup recorded. Rentals the
	 * store was already told about with the "pickup not recorded" email are left out.
	 *
	 * @param mixed $order    Order.
	 * @param mixed $bookings Reserved bookings whose rental has ended.
	 */
	public function send_missed_pickup( $order, $bookings = array() ): void {
		$email = self::email( MissedPickupNotice::class );
		if ( ! $order instanceof \WC_Order || null === $email || ! $email->is_enabled() ) {
			return;
		}
		$rentals = array();
		foreach ( (array) $bookings as $booking ) {
			$rental = $booking instanceof Booking ? RentalItem::find( $order, $booking->order_item_id ) : null;
			if ( null === $rental ) {
				continue;
			}
			$start = $booking->start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( BookingRepository::DATETIME );
			if ( (string) wc_get_order_item_meta( $booking->order_item_id, Notifier::META_PICKUP_LATE_EMAILED, true ) !== $start ) {
				$rentals[] = $rental;
			}
		}
		if ( array() === $rentals ) {
			return;
		}
		$email->trigger( $order, RentalRows::rows( $rentals ) );
	}

	/**
	 * Tell the customer about a rental the store cancelled with the "Cancel rental" button.
	 * Rentals cancelled by a refund, a deleted line or with their order are skipped.
	 *
	 * @param mixed $booking Cancelled booking.
	 * @param mixed $order   Order.
	 */
	public function send_cancelled( $booking, $order = null ): void {
		if ( ! $booking instanceof Booking ) {
			return;
		}
		$order   = wc_get_order( $booking->order_id );
		$summary = self::email( ReturnSummary::class );
		if ( $order instanceof \WC_Order && null !== $summary && $summary->is_enabled() && OrderCompletion::completed_by( $order ) === $booking->id ) {
			$this->send_final_summary( $summary, $order );
			return;
		}
		$email = self::email( RentalCancelled::class );
		if ( null === $email || ! $email->is_enabled() ) {
			return;
		}
		$order  = wc_get_order( $booking->order_id );
		$rental = $order instanceof \WC_Order ? RentalItem::find( $order, $booking->order_item_id ) : null;
		if ( null === $rental || RentalActions::CANCELLED_BY_STORE !== $rental->value( RentalItem::META_CANCELLED ) ) {
			return;
		}
		$email->trigger( $order, array( RentalRows::row( $rental ) ) );
	}

	/**
	 * Whether an order has a rental waiting for pickup.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function has_reserved( \WC_Order $order ): bool {
		foreach ( $this->bookings->find_by_order( $order->get_id() ) as $booking ) {
			if ( Booking::STATUS_RESERVED === $booking->status ) {
				return true;
			}
		}
		return false;
	}
}
