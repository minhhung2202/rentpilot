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
 * @var string[] $notes         Notes, such as what happens with a security deposit.
 * @var string   $opening_hours Pickup and return hours, empty when the store is open all day.
 * @var WC_Email $email         Email.
 */

defined( 'ABSPATH' ) || exit;
?>
<div style="margin-bottom: 24px;">
	<h2><?php esc_html_e( 'Your rental', 'rentpilot' ); ?></h2>
	<?php foreach ( $notes as $rentpilot_note ) : ?>
		<p><?php echo esc_html( $rentpilot_note ); ?></p>
	<?php endforeach; ?>
	<?php if ( '' !== $opening_hours ) : ?>
		<p><?php echo esc_html( $opening_hours ); ?></p>
	<?php endif; ?>
</div>
