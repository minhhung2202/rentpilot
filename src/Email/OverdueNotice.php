<?php
/**
 * Overdue rental email.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the customer that rented items were not returned in time.
 */
final class OverdueNotice extends RentalEmail {

	/**
	 * Create the email.
	 */
	public function __construct() {
		$this->id             = 'rentpilot_overdue';
		$this->title          = __( 'Rental overdue', 'rentpilot' );
		$this->description    = __( 'Sent to customers when a rental was not returned by its return time.', 'rentpilot' );
		$this->template_html  = 'emails/rentpilot-overdue.php';
		$this->template_plain = 'emails/plain/rentpilot-overdue.php';

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your rental from {site_title} is overdue', 'rentpilot' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your rental is overdue', 'rentpilot' );
	}

	/**
	 * Default additional content.
	 *
	 * @return string
	 */
	public function get_default_additional_content() {
		return __( 'If you have already returned the items, please ignore this email or contact us at {store_email}.', 'rentpilot' );
	}

	/**
	 * Sample values for the email preview.
	 *
	 * @return array<string, mixed>
	 */
	public function sample_details(): array {
		return array( 'late_fee' => true );
	}
}
