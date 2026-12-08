<?php
/**
 * Pickup not recorded email to the store.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the store, while the rental is still running, that its pickup time has passed and no
 * pickup was recorded: the customer may already have the items. Recording the pickup keeps
 * the items blocked while they are out and lets the return reminder and overdue notice
 * reach the customer. Sent by the Notifier; the store gets the "missed pickup" email later if
 * the rental ends with the pickup still not recorded.
 */
final class PickupNotRecordedNotice extends StoreRentalEmail {

	/**
	 * Create the email.
	 */
	public function __construct() {
		$this->id             = 'rentpilot_pickup_not_recorded';
		$this->title          = __( 'Rental pickup not recorded', 'rentpilot' );
		$this->description    = __( 'Sent to the store when a pickup time has passed and no pickup was recorded, while the rental is still running.', 'rentpilot' );
		$this->template_html  = 'emails/rentpilot-pickup-not-recorded.php';
		$this->template_plain = 'emails/plain/rentpilot-pickup-not-recorded.php';

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: Rental pickup not recorded in order #{order_number}', 'rentpilot' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Rental pickup not recorded', 'rentpilot' );
	}
}
