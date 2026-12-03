<?php
/**
 * Overdue rental email.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/rentpilot-overdue.php.
 *
 * @package RentPilot\Templates
 * @version 0.1.0
 *
 * @var WC_Order                                                            $order              Order.
 * @var list<array{name: string, qty: int, pickup: string, return: string}> $rentals            Rentals.
 * @var array<string, mixed>                                                $details            Extra values: late_fee (bool).
 * @var string                                                              $email_heading      Heading.
 * @var string                                                              $additional_content Additional content.
 * @var bool                                                                $sent_to_admin      Whether it is sent to the store.
 * @var bool                                                                $plain_text         Whether it is plain text.
 * @var RentPilot\Email\RentalEmail                                         $email              Email.
 */

defined( 'ABSPATH' ) || exit;

/** This action is documented in WooCommerce core: templates/emails/customer-completed-order.php. */
do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
?>

<p>
<?php
if ( '' !== $order->get_billing_first_name() ) {
	/* translators: %s: customer first name. */
	printf( esc_html__( 'Hi %s,', 'rentpilot' ), esc_html( $order->get_billing_first_name() ) );
} else {
	esc_html_e( 'Hi,', 'rentpilot' );
}
?>
</p>

<p><?php esc_html_e( 'We have not received your rental back yet. It was due back at the time below:', 'rentpilot' ); ?></p>

<?php
wc_get_template(
	'emails/rentpilot-rental-items.php',
	array(
		'rentals' => $rentals,
		'columns' => array( 'return' ),
	),
	'',
	$email->template_base
);
?>

<p><?php esc_html_e( 'Please return the items as soon as possible.', 'rentpilot' ); ?></p>
<?php if ( ! empty( $details['late_fee'] ) ) : ?>
	<p><?php esc_html_e( 'A late fee is charged for the time the items are late, and may be taken from your deposit.', 'rentpilot' ); ?></p>
<?php endif; ?>

<?php if ( $order->get_customer_id() > 0 ) : ?>
	<p><a href="<?php echo esc_url( $order->get_view_order_url() ); ?>"><?php esc_html_e( 'View your order', 'rentpilot' ); ?></a></p>
<?php endif; ?>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

/** This action is documented in WooCommerce core: templates/emails/customer-completed-order.php. */
do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
