<?php
/**
 * Missed pickup email to the store.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the store that rentals have ended with no pickup recorded, so someone records the
 * pickup (the customer took the items) or cancels the rental (the customer did not come).
 * Sent to the recipients set for this email, the site admin by default.
 */
final class MissedPickupNotice extends StoreRentalEmail {

	/**
	 * Create the email.
	 */
	public function __construct() {
		$this->id             = 'rentpilot_missed_pickup';
		$this->title          = __( 'Rental missed pickup', 'rentpilot' );
		$this->description    = __( 'Sent to the store when a rental has ended and no pickup was recorded.', 'rentpilot' );
		$this->template_html  = 'emails/rentpilot-missed-pickup.php';
		$this->template_plain = 'emails/plain/rentpilot-missed-pickup.php';

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: Missed rental pickup in order #{order_number}', 'rentpilot' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Missed rental pickup', 'rentpilot' );
	}
}
