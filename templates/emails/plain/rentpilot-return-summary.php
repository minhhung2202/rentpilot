<?php
/**
 * Rental return summary email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/rentpilot-return-summary.php.
 *
 * @package RentPilot\Templates
 * @version 1.0.0
 *
 * @var WC_Order                                                            $order              Order.
 * @var list<array{name: string, qty: int, pickup: string, return: string}> $rentals            Rentals.
 * @var array<string, mixed>                                                $details            Extra values: deposit, late_fee, damage_fee, refund, owed (float), damage_note, currency (string), final (bool: last rental of the order, sent in place of the order completed email), cancelled (string[]: names of cancelled rentals, final summary only).
 * @var string                                                              $email_heading      Heading.
 * @var string                                                              $additional_content Additional content.
 * @var bool                                                                $sent_to_admin      Whether it is sent to the store.
 * @var bool                                                                $plain_text         Whether it is plain text.
 * @var RentPilot\Email\RentalEmail                                         $email              Email.
 */

defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ( '' !== $order->get_billing_first_name() ) {
	/* translators: %s: customer first name. */
	echo sprintf( esc_html__( 'Hi %s,', 'rentpilot' ), esc_html( $order->get_billing_first_name() ) ) . "\n\n";
} else {
	echo esc_html__( 'Hi,', 'rentpilot' ) . "\n\n";
}

if ( ! empty( $details['final'] ) ) {
	/* translators: %s: order number. */
	echo sprintf( esc_html__( 'All rentals of order #%s are complete. Here is the summary:', 'rentpilot' ), esc_html( $order->get_order_number() ) ) . "\n\n";
} else {
	echo esc_html__( 'We have received your rental back. Here is the summary of your deposit:', 'rentpilot' ) . "\n\n";
}

wc_get_template(
	'emails/plain/rentpilot-rental-items.php',
	array(
		'rentals' => $rentals,
		'columns' => array( 'pickup', 'return' ),
	),
	'',
	$email->template_base
);

if ( ! empty( $details['cancelled'] ) ) {
	/* translators: %s: list of product names. */
	echo sprintf( esc_html__( 'Cancelled: %s.', 'rentpilot' ), esc_html( wp_sprintf( '%l', (array) $details['cancelled'] ) ) ) . "\n\n";
}

$rentpilot_price = array( 'currency' => (string) ( $details['currency'] ?? '' ) );
$rentpilot_lines = array(
	array( __( 'Deposit', 'rentpilot' ), (float) ( $details['deposit'] ?? 0 ), false ),
	array( __( 'Late fee', 'rentpilot' ), -1 * (float) ( $details['late_fee'] ?? 0 ), false ),
	array( __( 'Damage fee', 'rentpilot' ), -1 * (float) ( $details['damage_fee'] ?? 0 ), false ),
	array( __( 'Refunded to you', 'rentpilot' ), (float) ( $details['refund'] ?? 0 ), true ),
);
if ( empty( $details['final'] ) || (float) ( $details['deposit'] ?? 0 ) > 0 || (float) ( $details['late_fee'] ?? 0 ) > 0 || (float) ( $details['damage_fee'] ?? 0 ) > 0 ) {
	foreach ( $rentpilot_lines as $rentpilot_line ) {
		if ( $rentpilot_line[2] || 0.0 !== $rentpilot_line[1] ) {
			echo esc_html( $rentpilot_line[0] . ': ' . html_entity_decode( wp_strip_all_tags( wc_price( $rentpilot_line[1], $rentpilot_price ) ), ENT_QUOTES, 'UTF-8' ) ) . "\n";
		}
	}
	echo "\n";
}
if ( ! empty( $details['damage_note'] ) ) {
	/* translators: %s: damage note written by the store. */
	echo sprintf( esc_html__( 'Damage: %s', 'rentpilot' ), esc_html( (string) $details['damage_note'] ) ) . "\n\n";
}
if ( (float) ( $details['refund'] ?? 0 ) > 0 ) {
	echo esc_html__( 'The refund goes back to your original payment method or is paid back to you by the store. It may take a few days to show.', 'rentpilot' ) . "\n\n";
}
if ( (float) ( $details['owed'] ?? 0 ) > 0 ) {
	/* translators: %s: amount still to pay. */
	echo esc_html( sprintf( __( 'Your deposit did not cover all the fees. %s is still to be paid; the store will contact you about it.', 'rentpilot' ), html_entity_decode( wp_strip_all_tags( wc_price( (float) $details['owed'], $rentpilot_price ) ), ENT_QUOTES, 'UTF-8' ) ) ) . "\n\n";
}

if ( $order->get_customer_id() > 0 ) {
	echo esc_html__( 'View your order', 'rentpilot' ) . ': ' . esc_url( $order->get_view_order_url() ) . "\n\n";
}

echo "----------------------------------------\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

/** This filter is documented in WooCommerce core: templates/emails/plain/customer-completed-order.php. */
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
