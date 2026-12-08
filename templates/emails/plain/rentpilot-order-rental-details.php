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
 * @var float    $deposit       Security deposit of the order's rentals.
 * @var bool     $late_fee      Whether late returns are charged.
 * @var string   $opening_hours Pickup and return hours, empty when the store is open all day.
 * @var WC_Email $email         Email.
 */

defined( 'ABSPATH' ) || exit;

echo "\n" . esc_html( wc_strtoupper( __( 'Your rental', 'rentpilot' ) ) ) . "\n\n";
if ( $deposit > 0 ) {
	/* translators: %s: deposit amount. */
	echo esc_html( sprintf( __( 'This order includes a security deposit of %s. It is refunded after you return the items, minus any late or damage fees.', 'rentpilot' ), html_entity_decode( wp_strip_all_tags( wc_price( $deposit, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ) ) ) . "\n\n";
}
if ( $late_fee ) {
	echo esc_html__( 'Please return the items on time: late returns are charged a late fee.', 'rentpilot' ) . "\n\n";
}
if ( '' !== $opening_hours ) {
	echo esc_html( $opening_hours ) . "\n\n";
}
