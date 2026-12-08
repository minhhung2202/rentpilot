<?php
/**
 * Base class of the rental emails.
 *
 * @package RentPilot
 */

namespace RentPilot\Email;

defined( 'ABSPATH' ) || exit;

/**
 * An email about rentals: to the customer about the rentals of one order (one email per
 * order, never one per item), or to the store (see StoreRentalEmail). It is managed like any
 * WooCommerce email under WooCommerce › Settings › Emails. Templates live in
 * `templates/emails/rentpilot-*.php` and can be copied to `yourtheme/woocommerce/emails/`.
 */
abstract class RentalEmail extends \WC_Email {

	/**
	 * Rentals the email is about, as rows from RentalRows.
	 *
	 * @var list<array{name: string, qty: int, pickup: string, return: string}>
	 */
	public $rentals = array();

	/**
	 * Extra values for the template of the email.
	 *
	 * @var array<string, mixed>
	 */
	public $details = array();

	/**
	 * Whether the email is about one order: it then offers the {order_date} and
	 * {order_number} placeholders. Subclasses set it before calling parent::__construct().
	 *
	 * @var bool
	 */
	protected $per_order = true;

	/**
	 * Set the shared fields; subclasses set id, title, description and templates first.
	 */
	public function __construct() {
		$this->customer_email = true;
		$this->email_group    = Emails::GROUP;
		$this->template_base  = RENTPILOT_PATH . 'templates/';
		$this->placeholders   = $this->per_order ? array(
			'{order_date}'   => '',
			'{order_number}' => '',
		) : array();

		parent::__construct();
	}

	/**
	 * Send the email for some rentals of an order.
	 *
	 * @param \WC_Order                                                           $order   Order.
	 * @param list<array{name: string, qty: int, pickup: string, return: string}> $rentals Rentals.
	 * @param array<string, mixed>                                                $details Extra template values.
	 * @return bool Whether it was sent.
	 */
	public function trigger( \WC_Order $order, array $rentals, array $details = array() ): bool {
		if ( array() === $rentals ) {
			return false;
		}

		$this->setup_locale();
		$this->prepare( $order, $rentals, $details );
		$sent = $this->send_notification();
		$this->restore_locale();

		return $sent;
	}

	/**
	 * Fill the email for an order.
	 *
	 * @param \WC_Order                                                           $order   Order.
	 * @param list<array{name: string, qty: int, pickup: string, return: string}> $rentals Rentals.
	 * @param array<string, mixed>                                                $details Extra template values.
	 */
	public function prepare( \WC_Order $order, array $rentals, array $details ): void {
		$this->object    = $order;
		$this->rentals   = $rentals;
		$this->details   = $details;
		$this->recipient = $order->get_billing_email();
		if ( ! $this->per_order ) {
			return;
		}
		$created                              = $order->get_date_created();
		$this->placeholders['{order_date}']   = null === $created ? '' : wc_format_datetime( $created );
		$this->placeholders['{order_number}'] = $order->get_order_number();
	}

	/**
	 * Sample values for the email preview.
	 *
	 * @return array<string, mixed>
	 */
	public function sample_details(): array {
		return array();
	}

	/**
	 * HTML content.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return $this->render( $this->template_html, false );
	}

	/**
	 * Plain text content.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return $this->render( $this->template_plain, true );
	}

	/**
	 * Render a template of the email.
	 *
	 * @param string $template   Template name.
	 * @param bool   $plain_text Whether it is the plain text version.
	 * @return string
	 */
	private function render( string $template, bool $plain_text ): string {
		return wc_get_template_html(
			$template,
			array(
				'order'              => $this->object,
				'rentals'            => $this->rentals,
				'details'            => $this->details,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => $plain_text,
				'email'              => $this,
			),
			'',
			$this->template_base
		);
	}
}
