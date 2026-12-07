<?php
/**
 * Rental cancelled email.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the customer that the store cancelled a rental with the "Cancel rental" button. Not
 * sent when a rental is cancelled by a refund (WooCommerce's refund email covers it) or with
 * its whole order.
 */
final class RentalCancelled extends RentalEmail {

	/**
	 * Create the email.
	 */
	public function __construct() {
		$this->id             = 'rentpilot_rental_cancelled';
		$this->title          = __( 'Rental cancelled', 'rentpilot' );
		$this->description    = __( 'Sent to customers when the store cancels a rental from the order screen.', 'rentpilot' );
		$this->template_html  = 'emails/rentpilot-rental-cancelled.php';
		$this->template_plain = 'emails/plain/rentpilot-rental-cancelled.php';

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your rental from {site_title} was cancelled', 'rentpilot' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your rental was cancelled', 'rentpilot' );
	}

	/**
	 * Default additional content.
	 *
	 * @return string
	 */
	public function get_default_additional_content() {
		return __( 'If you have any questions about this cancellation or a refund, contact us at {store_email}.', 'rentpilot' );
	}
}
