<?php
/**
 * Rental return summary email.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Sent when a returned rental is settled: the deposit, the late and damage fees taken from
 * it, what was refunded and what is still owed. It replaces WooCommerce's refund email for
 * the deposit refund, so the customer gets one email. When the last rental of an order is
 * settled or cancelled and RentPilot completes the order, a final summary of every rental is
 * sent in place of WooCommerce's "Completed order" email.
 */
final class ReturnSummary extends RentalEmail {

	/**
	 * Create the email.
	 */
	public function __construct() {
		$this->id             = 'rentpilot_return_summary';
		$this->title          = __( 'Rental return summary', 'rentpilot' );
		$this->description    = __( 'Sent to customers when a returned rental is settled: deposit refunded, fees and any amount still due. Replaces the refund email for the deposit refund.', 'rentpilot' );
		$this->template_html  = 'emails/rentpilot-return-summary.php';
		$this->template_plain = 'emails/plain/rentpilot-return-summary.php';

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		if ( $this->is_final() ) {
			return __( 'Your rental at {site_title} is complete', 'rentpilot' );
		}
		return __( 'Your rental return at {site_title}', 'rentpilot' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		if ( $this->is_final() ) {
			return __( 'Your rental is complete', 'rentpilot' );
		}
		return __( 'Thanks for returning your rental', 'rentpilot' );
	}

	/**
	 * Whether this is the final summary of an order, sent in place of WooCommerce's
	 * "Completed order" email.
	 *
	 * @return bool
	 */
	private function is_final(): bool {
		return ! empty( $this->details['final'] );
	}

	/**
	 * Default additional content.
	 *
	 * @return string
	 */
	public function get_default_additional_content() {
		return __( 'If you have any questions about this summary, please contact us at {store_email}.', 'rentpilot' );
	}

	/**
	 * Sample values for the email preview.
	 *
	 * @return array<string, mixed>
	 */
	public function sample_details(): array {
		return array(
			'deposit'     => 100.0,
			'late_fee'    => 15.0,
			'damage_fee'  => 0.0,
			'damage_note' => '',
			'refund'      => 85.0,
			'owed'        => 0.0,
			'currency'    => get_woocommerce_currency(),
		);
	}
}
