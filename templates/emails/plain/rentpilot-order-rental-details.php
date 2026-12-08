<?php
/**
 * Rental section of the customer's order emails (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/rentpilot-order-rental-details.php.
 *
 * @package RentPilot\Templates
 * @version 1.0.0
 *
 * @var WC_Order $order         Order.
 * @var string[] $notes         Notes, such as what happens with a security deposit.
 * @var string   $opening_hours Pickup and return hours, empty when the store is open all day.
 * @var WC_Email $email         Email.
 */

defined( 'ABSPATH' ) || exit;

echo "\n" . esc_html( wc_strtoupper( __( 'Your rental', 'rentpilot' ) ) ) . "\n\n";
foreach ( $notes as $rentpilot_note ) {
	echo esc_html( $rentpilot_note ) . "\n\n";
}
if ( '' !== $opening_hours ) {
	echo esc_html( $opening_hours ) . "\n\n";
}
