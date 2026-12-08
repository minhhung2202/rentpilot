<?php
/**
 * Rental return summary email.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/rentpilot-return-summary.php.
 *
 * @package RentPilot\Templates
 * @version 0.1.0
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

<?php if ( ! empty( $details['final'] ) ) : ?>
	<p>
	<?php
	/* translators: %s: order number. */
	printf( esc_html__( 'All rentals of order #%s are complete. Here is the summary:', 'rentpilot' ), esc_html( $order->get_order_number() ) );
	?>
	</p>
<?php else : ?>
	<p><?php esc_html_e( 'We have received your rental back. Here is the summary of your deposit:', 'rentpilot' ); ?></p>
<?php endif; ?>

<?php
wc_get_template(
	'emails/rentpilot-rental-items.php',
	array(
		'rentals' => $rentals,
		'columns' => array( 'pickup', 'return' ),
	),
	'',
	$email->template_base
);
?>

<?php if ( ! empty( $details['cancelled'] ) ) : ?>
	<p>
	<?php
	/* translators: %s: list of product names. */
	printf( esc_html__( 'Cancelled: %s.', 'rentpilot' ), esc_html( wp_sprintf( '%l', (array) $details['cancelled'] ) ) );
	?>
	</p>
<?php endif; ?>

<?php
$rentpilot_price = array( 'currency' => (string) ( $details['currency'] ?? '' ) );
$rentpilot_lines = array(
	array( __( 'Deposit', 'rentpilot' ), (float) ( $details['deposit'] ?? 0 ), false ),
	array( __( 'Late fee', 'rentpilot' ), -1 * (float) ( $details['late_fee'] ?? 0 ), false ),
	array( __( 'Damage fee', 'rentpilot' ), -1 * (float) ( $details['damage_fee'] ?? 0 ), false ),
	array( __( 'Refunded to you', 'rentpilot' ), (float) ( $details['refund'] ?? 0 ), true ),
);
?>
<?php if ( empty( $details['final'] ) || (float) ( $details['deposit'] ?? 0 ) > 0 || (float) ( $details['late_fee'] ?? 0 ) > 0 || (float) ( $details['damage_fee'] ?? 0 ) > 0 ) : ?>
<div style="margin-bottom: 24px;">
	<table class="td font-family" cellspacing="0" cellpadding="6" style="width: 100%;" border="1">
		<tbody>
			<?php foreach ( $rentpilot_lines as $rentpilot_line ) : ?>
				<?php if ( $rentpilot_line[2] || 0.0 !== $rentpilot_line[1] ) : ?>
					<tr>
						<th class="td text-align-left" scope="row"><?php echo esc_html( $rentpilot_line[0] ); ?></th>
						<td class="td text-align-right"><?php echo wp_kses_post( wc_price( $rentpilot_line[1], $rentpilot_price ) ); ?></td>
					</tr>
				<?php endif; ?>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>
<?php endif; ?>
<?php if ( ! empty( $details['damage_note'] ) ) : ?>
	<p>
		<?php
		/* translators: %s: damage note written by the store. */
		printf( esc_html__( 'Damage: %s', 'rentpilot' ), esc_html( (string) $details['damage_note'] ) );
		?>
	</p>
<?php endif; ?>
<?php if ( (float) ( $details['refund'] ?? 0 ) > 0 ) : ?>
	<p><?php esc_html_e( 'The refund goes back to your original payment method or is paid back to you by the store. It may take a few days to show.', 'rentpilot' ); ?></p>
<?php endif; ?>
<?php if ( (float) ( $details['owed'] ?? 0 ) > 0 ) : ?>
	<p>
		<?php
		/* translators: %s: amount still to pay. */
		echo wp_kses_post( sprintf( __( 'Your deposit did not cover all the fees. %s is still to be paid; the store will contact you about it.', 'rentpilot' ), wc_price( (float) $details['owed'], $rentpilot_price ) ) );
		?>
	</p>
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
