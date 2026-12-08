<?php
/**
 * Rental pickup not recorded email to the store.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/rentpilot-pickup-not-recorded.php.
 *
 * @package RentPilot\Templates
 * @version 1.0.0
 *
 * @var WC_Order                                                            $order              Order.
 * @var list<array{name: string, qty: int, pickup: string, return: string}> $rentals            Rentals.
 * @var array<string, mixed>                                                $details            Extra values: `orders`, list of
 *                                                                                               {order, rentals} the email is about.
 * @var string                                                              $email_heading      Heading.
 * @var string                                                              $additional_content Additional content.
 * @var bool                                                                $sent_to_admin      Whether it is sent to the store.
 * @var bool                                                                $plain_text         Whether it is plain text.
 * @var RentPilot\Email\RentalEmail                                         $email              Email.
 */

defined( 'ABSPATH' ) || exit;

/** This action is documented in WooCommerce core: templates/emails/admin-new-order.php. */
do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
?>

<?php
$rentpilot_orders = isset( $details['orders'] ) && is_array( $details['orders'] ) ? $details['orders'] : array(
	array(
		'order'   => $order,
		'rentals' => $rentals,
	),
);
?>

<p><?php esc_html_e( 'The pickup time of these rentals has passed and no pickup was recorded:', 'rentpilot' ); ?></p>

<?php foreach ( $rentpilot_orders as $rentpilot_entry ) : ?>
	<h2>
		<?php
		/* translators: 1: order number, 2: customer full name. */
		printf( esc_html__( 'Order #%1$s (%2$s)', 'rentpilot' ), esc_html( $rentpilot_entry['order']->get_order_number() ), esc_html( $rentpilot_entry['order']->get_formatted_billing_full_name() ) );
		?>
	</h2>

	<?php
	wc_get_template(
		'emails/rentpilot-rental-items.php',
		array(
			'rentals' => $rentpilot_entry['rentals'],
			'columns' => array( 'pickup', 'return' ),
		),
		'',
		$email->template_base
	);
	?>

	<p><a href="<?php echo esc_url( $rentpilot_entry['order']->get_edit_order_url() ); ?>"><?php esc_html_e( 'Open the order', 'rentpilot' ); ?></a></p>
<?php endforeach; ?>

<p><?php esc_html_e( 'If the customer has the items, mark them as picked up with the time they were handed over: the items then stay blocked until they are back, and the customer gets the return reminder. If the customer has not come yet, nothing needs to be done now.', 'rentpilot' ); ?></p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

/** This action is documented in WooCommerce core: templates/emails/admin-new-order.php. */
do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
