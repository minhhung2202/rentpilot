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
 * reach the customer. Sent by the Notifier once per run, listing every order with such rentals;
 * rentals listed here get no "missed pickup" email later.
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
		$this->per_order      = false;

		parent::__construct();
	}

	/**
	 * Send one email listing the rentals of several orders.
	 *
	 * @param list<array{order: \WC_Order, rentals: list<array{name: string, qty: int, pickup: string, return: string}>}> $orders Rentals by order.
	 * @return bool Whether it was sent.
	 */
	public function trigger_digest( array $orders ): bool {
		$orders = array_values(
			array_filter(
				$orders,
				static function ( $entry ): bool {
					return array() !== $entry['rentals'];
				}
			)
		);
		if ( array() === $orders ) {
			return false;
		}

		$this->setup_locale();
		$this->prepare( $orders[0]['order'], $orders[0]['rentals'], array( 'orders' => $orders ) );
		$sent = $this->send_notification();
		$this->restore_locale();

		return $sent;
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: Rental pickups not recorded', 'rentpilot' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Rental pickups not recorded', 'rentpilot' );
	}
}
