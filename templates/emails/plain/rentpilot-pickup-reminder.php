<?php
/**
 * Rental pickup reminder email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/rentpilot-pickup-reminder.php.
 *
 * @package RentPilot\Templates
 * @version 0.1.0
 *
 * @var WC_Order                                                            $order              Order.
 * @var list<array{name: string, qty: int, pickup: string, return: string}> $rentals            Rentals.
 * @var array<string, mixed>                                                $details            Extra values: payment_pending (bool), opening_hours (string).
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

echo esc_html__( 'This is a reminder that your rental is ready for pickup soon:', 'rentpilot' ) . "\n\n";

wc_get_template(
	'emails/plain/rentpilot-rental-items.php',
	array(
		'rentals' => $rentals,
		'columns' => array( 'pickup', 'return' ),
	),
	'',
	$email->template_base
);

if ( ! empty( $details['payment_pending'] ) ) {
	echo esc_html__( 'Payment for this order is still pending. Please complete it before your pickup.', 'rentpilot' ) . "\n\n";
}
if ( ! empty( $details['opening_hours'] ) ) {
	echo esc_html( (string) $details['opening_hours'] ) . "\n\n";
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
