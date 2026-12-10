<?php
/**
 * My Account rentals.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/rentpilot/myaccount/rentals.php.
 *
 * @package RentPilot\Templates
 * @version 1.1.0
 *
 * @var list<array{name: string, url: string, qty: int, pickup: string, return: string, extras?: list<string>, status: string, order_number: string, order_url: string}> $rentals Rentals of this page.
 * @var int  $current_page Current page.
 * @var int  $max_pages    Number of pages.
 * @var bool $has_rentals  Whether the customer has any rental.
 * @var string $endpoint   My Account endpoint key, for the page links.
 */

defined( 'ABSPATH' ) || exit;

$rentpilot_button_class = wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '';

/**
 * Fires before the customer's rentals in My Account.
 *
 * @since 1.0.0
 *
 * @param bool $has_rentals Whether the customer has any rental.
 */
do_action( 'rentpilot_before_account_rentals', $has_rentals );
?>

<?php if ( $has_rentals ) : ?>

	<table class="woocommerce-orders-table woocommerce-MyAccount-orders shop_table shop_table_responsive my_account_orders account-orders-table rentpilot-account-rentals">
		<thead>
			<tr>
				<th class="woocommerce-orders-table__header" scope="col"><span class="nobr"><?php esc_html_e( 'Product', 'rentpilot' ); ?></span></th>
				<th class="woocommerce-orders-table__header" scope="col"><span class="nobr"><?php esc_html_e( 'Pickup', 'rentpilot' ); ?></span></th>
				<th class="woocommerce-orders-table__header" scope="col"><span class="nobr"><?php esc_html_e( 'Return', 'rentpilot' ); ?></span></th>
				<th class="woocommerce-orders-table__header" scope="col"><span class="nobr"><?php esc_html_e( 'Status', 'rentpilot' ); ?></span></th>
				<th class="woocommerce-orders-table__header" scope="col"><span class="nobr"><?php esc_html_e( 'Order', 'rentpilot' ); ?></span></th>
				<th class="woocommerce-orders-table__header" scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'rentpilot' ); ?></span></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rentals as $rentpilot_rental ) : ?>
				<tr class="woocommerce-orders-table__row">
					<?php /* A td, not a row th: WooCommerce's small-screen styles hide th cells in the body. */ ?>
					<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-rentpilot-product" data-title="<?php esc_attr_e( 'Product', 'rentpilot' ); ?>">
						<?php if ( '' !== $rentpilot_rental['url'] ) : ?>
							<a href="<?php echo esc_url( $rentpilot_rental['url'] ); ?>"><?php echo esc_html( $rentpilot_rental['name'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $rentpilot_rental['name'] ); ?>
						<?php endif; ?>
						<?php if ( $rentpilot_rental['qty'] > 1 ) : ?>
							<?php echo esc_html( '× ' . $rentpilot_rental['qty'] ); ?>
						<?php endif; ?>
						<?php if ( ! empty( $rentpilot_rental['extras'] ) ) : ?>
							<br /><small class="rentpilot-account-rentals__extras">
							<?php
							/* translators: %s: names of the extras rented with the item, such as "Helmet, Spare battery". */
							echo esc_html( sprintf( __( 'With: %s', 'rentpilot' ), implode( ', ', (array) $rentpilot_rental['extras'] ) ) );
							?>
							</small>
						<?php endif; ?>
					</td>
					<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Pickup', 'rentpilot' ); ?>"><?php echo esc_html( $rentpilot_rental['pickup'] ); ?></td>
					<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Return', 'rentpilot' ); ?>"><?php echo esc_html( $rentpilot_rental['return'] ); ?></td>
					<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Status', 'rentpilot' ); ?>"><?php echo esc_html( $rentpilot_rental['status'] ); ?></td>
					<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Order', 'rentpilot' ); ?>">
						<a href="<?php echo esc_url( $rentpilot_rental['order_url'] ); ?>"><?php echo esc_html( _x( '#', 'hash before order number', 'rentpilot' ) . $rentpilot_rental['order_number'] ); ?></a>
					</td>
					<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-actions" data-title="<?php esc_attr_e( 'Actions', 'rentpilot' ); ?>">
						<?php
						/* translators: %s: order number. */
						$rentpilot_label = sprintf( __( 'View order number %s', 'rentpilot' ), $rentpilot_rental['order_number'] );
						?>
						<a href="<?php echo esc_url( $rentpilot_rental['order_url'] ); ?>" class="woocommerce-button<?php echo esc_attr( $rentpilot_button_class ); ?> button view" aria-label="<?php echo esc_attr( $rentpilot_label ); ?>"><?php esc_html_e( 'View', 'rentpilot' ); ?></a>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<?php if ( 1 < $max_pages ) : ?>
		<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination">
			<?php if ( 1 !== $current_page ) : ?>
				<a class="woocommerce-button woocommerce-button--previous woocommerce-Button woocommerce-Button--previous button<?php echo esc_attr( $rentpilot_button_class ); ?>" href="<?php echo esc_url( wc_get_endpoint_url( $endpoint, (string) ( $current_page - 1 ) ) ); ?>"><?php esc_html_e( 'Previous', 'rentpilot' ); ?></a>
			<?php endif; ?>
			<?php if ( $current_page < $max_pages ) : ?>
				<a class="woocommerce-button woocommerce-button--next woocommerce-Button woocommerce-Button--next button<?php echo esc_attr( $rentpilot_button_class ); ?>" href="<?php echo esc_url( wc_get_endpoint_url( $endpoint, (string) ( $current_page + 1 ) ) ); ?>"><?php esc_html_e( 'Next', 'rentpilot' ); ?></a>
			<?php endif; ?>
		</div>
	<?php endif; ?>

<?php else : ?>

	<?php
	/** This filter is documented in WooCommerce core: templates/myaccount/orders.php. */
	$rentpilot_shop_url = apply_filters( 'woocommerce_return_to_shop_redirect', wc_get_page_permalink( 'shop' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
	wc_print_notice( esc_html__( 'You have not rented anything yet.', 'rentpilot' ) . ' <a class="woocommerce-Button wc-forward button' . esc_attr( $rentpilot_button_class ) . '" href="' . esc_url( $rentpilot_shop_url ) . '">' . esc_html__( 'Browse products', 'rentpilot' ) . '</a>', 'notice' );
	?>

<?php endif; ?>
