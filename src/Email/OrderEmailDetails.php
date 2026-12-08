<?php
/**
 * Rental section of the customer's order emails.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

use RentPilot\Order\RentalItem;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a short rental section (notes such as opening hours) to WooCommerce's customer order
 * emails while the order has rentals waiting for pickup. Pickup and return times are already
 * listed with each item.
 */
final class OrderEmailDetails {

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Create the section.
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
		add_action( 'woocommerce_email_after_order_table', array( $this, 'render' ), 10, 4 );
	}

	/**
	 * Print the section.
	 *
	 * @param mixed $order         Order.
	 * @param mixed $sent_to_admin Whether the email goes to the store.
	 * @param mixed $plain_text    Whether it is plain text.
	 * @param mixed $email         Email.
	 */
	public function render( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof \WC_Order || ! $email instanceof \WC_Email ) {
			return;
		}

		/**
		 * Filters the customer emails that get the rental section.
		 *
		 * @since 1.0.0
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

		/**
		 * Filters the notes of the rental section of a customer order email, such as what
		 * happens with a security deposit. Plain text.
		 *
		 * @since 1.0.0
		 *
		 * @param string[]     $notes   Notes.
		 * @param \WC_Order    $order   Order.
		 * @param RentalItem[] $rentals Rental items of the order.
		 */
		$notes = array_map( 'strval', (array) apply_filters( 'rentpilot_order_email_notes', array(), $order, $rentals ) );

		$hours = RentalRows::opening_hours( RentalRows::schedule( $rentals ) );
		if ( array() === $notes && '' === $hours ) {
			return;
		}

		wc_get_template(
			$plain_text ? 'emails/plain/rentpilot-order-rental-details.php' : 'emails/rentpilot-order-rental-details.php',
			array(
				'order'         => $order,
				'notes'         => $notes,
				'opening_hours' => $hours,
				'email'         => $email,
			),
			'',
			RENTPILOT_PATH . 'templates/'
		);
	}

	/**
	 * Whether the order has a rental waiting for pickup.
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
