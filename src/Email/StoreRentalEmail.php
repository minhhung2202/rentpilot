<?php
/**
 * Base class of the rental emails sent to the store.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * A rental email for the store, not the customer: sent to the recipients set for the email
 * (the site admin by default), with the recipient field of WooCommerce's store emails.
 */
abstract class StoreRentalEmail extends RentalEmail {

	/**
	 * Set the shared fields; subclasses set id, title, description and templates first.
	 */
	public function __construct() {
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
