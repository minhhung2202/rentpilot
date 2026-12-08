<?php
/**
 * Rental booking form.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/rentpilot/single-product/add-to-cart/rental.php.
 * Keep the `rentpilot-booking-form__app` element and its `data-config` attribute: the date picker mounts there.
 *
 * @package RentPilot\Templates
 * @version 1.0.0
 *
 * @var RentPilot\Product\RentalProduct $product      Product.
 * @var array<string, mixed>            $config       Booking form settings for the script.
 * @var string[]                        $notes        Plain-text notes, such as a security deposit; empty on the product page, where the price details list them.
 * @var bool                            $woo_hooks    Whether WooCommerce add-to-cart form hooks run (product page).
 */

defined( 'ABSPATH' ) || exit;

if ( $woo_hooks ) {
	/** This action is documented in WooCommerce core: templates/single-product/add-to-cart/simple.php. */
	do_action( 'woocommerce_before_add_to_cart_form' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
}
?>
<form class="cart rentpilot-booking-form" action="<?php echo esc_url( $product->get_permalink() ); ?>" method="post" enctype="multipart/form-data">
	<?php
	/**
	 * Fires at the start of the rental booking form.
	 *
	 * @since 1.0.0
	 *
	 * @param RentPilot\Product\RentalProduct $product Product.
	 */
	do_action( 'rentpilot_before_booking_form', $product );
	?>

	<div class="rentpilot-booking-form__app" data-config="<?php echo esc_attr( (string) wp_json_encode( $config ) ); ?>">
		<p class="rentpilot-booking-form__loading"><?php esc_html_e( 'Loading the rental calendar…', 'rentpilot' ); ?></p>
		<noscript><p><?php esc_html_e( 'Please enable JavaScript to choose your rental dates.', 'rentpilot' ); ?></p></noscript>
	</div>

	<?php foreach ( $notes as $rentpilot_note ) : ?>
		<p class="rentpilot-booking-form__note"><?php echo esc_html( $rentpilot_note ); ?></p>
	<?php endforeach; ?>

	<?php
	if ( $woo_hooks ) {
		/** This action is documented in WooCommerce core: templates/single-product/add-to-cart/simple.php. */
		do_action( 'woocommerce_before_add_to_cart_button' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
	}
	?>

	<button type="submit" name="add-to-cart" value="<?php echo esc_attr( (string) $product->get_id() ); ?>" class="single_add_to_cart_button button alt rentpilot-booking-form__submit" disabled><?php echo esc_html( $product->single_add_to_cart_text() ); ?></button>

	<?php
	if ( $woo_hooks ) {
		/** This action is documented in WooCommerce core: templates/single-product/add-to-cart/simple.php. */
		do_action( 'woocommerce_after_add_to_cart_button' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
	}

	/**
	 * Fires at the end of the rental booking form.
	 *
	 * @since 1.0.0
	 *
	 * @param RentPilot\Product\RentalProduct $product Product.
	 */
	do_action( 'rentpilot_after_booking_form', $product );
	?>
</form>
<?php
if ( $woo_hooks ) {
	/** This action is documented in WooCommerce core: templates/single-product/add-to-cart/simple.php. */
	do_action( 'woocommerce_after_add_to_cart_form' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
}
