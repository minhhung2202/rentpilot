<?php
/**
 * Rental pickup not recorded email to the store (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/rentpilot-pickup-not-recorded.php.
 *
 * @package RentPilot\Templates
 * @version 0.1.0
 *
 * @var WC_Order                                                            $order              Order.
 * @var list<array{name: string, qty: int, pickup: string, return: string}> $rentals            Rentals.
 * @var array<string, mixed>                                                $details            Extra values (none).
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

/* translators: 1: order number, 2: customer full name. */
echo sprintf( esc_html__( 'The pickup time of these rentals of order #%1$s (%2$s) has passed and no pickup was recorded:', 'rentpilot' ), esc_html( $order->get_order_number() ), esc_html( $order->get_formatted_billing_full_name() ) ) . "\n\n";

wc_get_template(
	'emails/plain/rentpilot-rental-items.php',
	array(
		'rentals' => $rentals,
		'columns' => array( 'pickup', 'return' ),
	),
	'',
	$email->template_base
);

echo esc_html__( 'If the customer has the items, mark them as picked up with the time they were handed over: the items then stay blocked until they are back, and the customer gets the return reminder. If the customer has not come yet, nothing needs to be done now.', 'rentpilot' ) . "\n\n";

echo esc_html__( 'Open the order', 'rentpilot' ) . ': ' . esc_url( $order->get_edit_order_url() ) . "\n\n";

echo "----------------------------------------\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

/** This filter is documented in WooCommerce core: templates/emails/plain/admin-new-order.php. */
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
