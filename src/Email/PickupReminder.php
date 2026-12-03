<?php
/**
 * Pickup reminder email.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Reminds the customer of an upcoming pickup, about a day before.
 */
final class PickupReminder extends RentalEmail {

	/**
	 * Create the email.
	 */
	public function __construct() {
		$this->id             = 'rentpilot_pickup_reminder';
		$this->title          = __( 'Rental pickup reminder', 'rentpilot' );
		$this->description    = __( 'Sent to customers about a day before they pick up a rental.', 'rentpilot' );
		$this->template_html  = 'emails/rentpilot-pickup-reminder.php';
		$this->template_plain = 'emails/plain/rentpilot-pickup-reminder.php';

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your rental from {site_title} is ready for pickup soon', 'rentpilot' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your rental pickup is coming up', 'rentpilot' );
	}

	/**
	 * Default additional content.
	 *
	 * @return string
	 */
	public function get_default_additional_content() {
		return __( 'If you need to change your pickup, please contact us at {store_email}.', 'rentpilot' );
	}

	/**
	 * Sample values for the email preview.
	 *
	 * @return array<string, mixed>
	 */
	public function sample_details(): array {
		return array(
			'payment_pending' => false,
			'opening_hours'   => '',
		);
	}
}
