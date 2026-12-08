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
final class MissedPickupNotice extends RentalEmail {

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

		$this->customer_email = false;
		$this->recipient      = $this->store_recipient();
	}

	/**
	 * Fill the email for an order; it goes to the store, not the customer.
	 *
	 * @param \WC_Order                                                           $order   Order.
	 * @param list<array{name: string, qty: int, pickup: string, return: string}> $rentals Rentals.
	 * @param array<string, mixed>                                                $details Extra template values.
	 */
	public function prepare( \WC_Order $order, array $rentals, array $details ): void {
		parent::prepare( $order, $rentals, $details );
		$this->recipient = $this->store_recipient();
	}

	/**
	 * Settings fields, with the recipient field of WooCommerce's store emails.
	 */
	public function init_form_fields(): void {
		parent::init_form_fields();
		$this->form_fields = array_merge(
			array_slice( $this->form_fields, 0, 1, true ),
			array(
				'recipient' => array(
					'title'       => __( 'Recipient(s)', 'rentpilot' ),
					'type'        => 'text',
					/* translators: %s: admin email address. */
					'description' => sprintf( __( 'Enter recipients (comma separated) for this email. Defaults to %s.', 'rentpilot' ), '<code>' . esc_attr( get_option( 'admin_email' ) ) . '</code>' ),
					'placeholder' => '',
					'default'     => '',
					'desc_tip'    => true,
				),
			),
			array_slice( $this->form_fields, 1, null, true )
		);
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

	/**
	 * Default additional content.
	 *
	 * @return string
	 */
	public function get_default_additional_content() {
		return '';
	}

	/**
	 * Recipients set for this email, the site admin by default.
	 *
	 * @return string
	 */
	private function store_recipient(): string {
		return (string) $this->get_option( 'recipient', get_option( 'admin_email' ) );
	}
}
