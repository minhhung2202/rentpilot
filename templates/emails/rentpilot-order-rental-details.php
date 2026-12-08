<?php
/**
 * Rental section of the customer's order emails (processing, on hold, completed) while the
 * order has rentals waiting for pickup. Pickup and return times are listed with each item.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/rentpilot-order-rental-details.php.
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
?>
<div style="margin-bottom: 24px;">
	<h2><?php esc_html_e( 'Your rental', 'rentpilot' ); ?></h2>
	<?php if ( $deposit > 0 ) : ?>
		<p>
			<?php
			/* translators: %s: deposit amount. */
			echo wp_kses_post( sprintf( __( 'This order includes a security deposit of %s. It is refunded after you return the items, minus any late or damage fees.', 'rentpilot' ), wc_price( $deposit, array( 'currency' => $order->get_currency() ) ) ) );
			?>
		</p>
	<?php endif; ?>
	<?php if ( $late_fee ) : ?>
		<p><?php esc_html_e( 'Please return the items on time: late returns are charged a late fee.', 'rentpilot' ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $opening_hours ) : ?>
		<p><?php echo esc_html( $opening_hours ); ?></p>
	<?php endif; ?>
</div>
