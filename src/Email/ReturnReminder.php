<?php
/**
 * Return reminder email.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Reminds the customer to bring the items back, about a day before the return.
 */
final class ReturnReminder extends RentalEmail {

	/**
	 * Create the email.
	 */
	public function __construct() {
		$this->id             = 'rentpilot_return_reminder';
		$this->title          = __( 'Rental return reminder', 'rentpilot' );
		$this->description    = __( 'Sent to customers about a day before a rental is due back.', 'rentpilot' );
		$this->template_html  = 'emails/rentpilot-return-reminder.php';
		$this->template_plain = 'emails/plain/rentpilot-return-reminder.php';

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your rental from {site_title} is due back soon', 'rentpilot' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your rental is due back soon', 'rentpilot' );
	}

	/**
	 * Default additional content.
	 *
	 * @return string
	 */
	public function get_default_additional_content() {
		return __( 'Need more time? Please contact us at {store_email} before the return time.', 'rentpilot' );
	}

	/**
	 * Sample values for the email preview.
	 *
	 * @return array<string, mixed>
	 */
	public function sample_details(): array {
		return array(
			'late_fee'      => true,
			'opening_hours' => '',
		);
	}
}
