<?php
/**
 * Rental product.
 *
 * @package RentPilot
 */

namespace RentPilot\Product;

defined( 'ABSPATH' ) || exit;

/**
 * A product that is rented for a period instead of sold.
 *
 * It extends the simple product so taxes, SKU, shipping and catalog features keep working;
 * the price for a given period comes from the rental settings, not from the regular price.
 */
class RentalProduct extends \WC_Product_Simple {

	/**
	 * Product type slug.
	 */
	const TYPE = 'rental';

	/**
	 * Initialize the product.
	 *
	 * @param \WC_Product|int $product Product instance or ID.
	 */
	public function __construct( $product = 0 ) {
		parent::__construct( $product );

		// A rental needs a period, so it cannot be added to the cart straight from a product list.
		$this->supports = array_diff( $this->supports, array( 'ajax_add_to_cart' ) );
	}

	/**
	 * A rental product the current visitor may see: published (or readable by the user)
	 * and not password protected.
	 *
	 * @param int $product_id Product ID.
	 * @return self|null
	 */
	public static function find_public( int $product_id ): ?self {
		$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof self ) {
			return null;
		}

		$readable = 'publish' === $product->get_status() || current_user_can( 'read_post', $product_id );
		if ( ! $readable || post_password_required( $product_id ) ) {
			return null;
		}
		return $product;
	}

	/**
	 * Product type slug.
	 *
	 * @return string
	 */
	public function get_type() {
		return self::TYPE;
	}

	/**
	 * Price with the rental unit, such as "£10.00 / day".
	 *
	 * @param string $deprecated Unused, kept for the parent signature.
	 * @return string
	 */
	public function get_price_html( $deprecated = '' ) {
		$html = parent::get_price_html( $deprecated );
		if ( '' === $html ) {
			return $html;
		}

		$settings = RentalSettings::get( $this );
		$pricing  = (array) $settings['pricing'];
		$unit     = (string) $pricing['base_unit'];
		$per_unit = ' <span class="rentpilot-price-unit">' . esc_html( UnitLabels::per( $unit ) ) . '</span>';
		$package  = (array) ( $pricing['first_hours'] ?? array() );

		if ( 'hour' === $unit && (int) ( $package['hours'] ?? 0 ) > 0 && is_numeric( $package['price'] ?? '' ) ) {
			// "£12 for the first 3 hours, then £5 / hour".
			$html = sprintf(
				/* translators: 1: package price, 2: package length, such as "3 hours", 3: price per hour after it. */
				esc_html__( '%1$s for the first %2$s, then %3$s', 'rentpilot' ),
				wc_price( (float) wc_get_price_to_display( $this, array( 'price' => (float) $package['price'] ) ) ),
				esc_html( UnitLabels::count( 'hour', (int) $package['hours'] ) ),
				wc_price( (float) wc_get_price_to_display( $this ) ) . $per_unit
			) . $this->get_price_suffix();
		} else {
			$html .= $per_unit;
		}

		/**
		 * Filters the price HTML of a rental product.
		 *
		 * @since 1.0.0
		 *
		 * @param string        $html    Price HTML, with the rental unit.
		 * @param RentalProduct $product Product.
		 */
		return (string) apply_filters( 'rentpilot_price_html', $html, $this );
	}

	/**
	 * Product lists link to the product page, where the customer picks the rental period.
	 *
	 * @return string
	 */
	public function add_to_cart_url() {
		/** This filter is documented in WooCommerce core: WC_Product_Simple::add_to_cart_url(). Applied so theme/plugin customizations keep working. */
		return (string) apply_filters( 'woocommerce_product_add_to_cart_url', $this->get_permalink(), $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
	}

	/**
	 * Button text in product lists.
	 *
	 * @return string
	 */
	public function add_to_cart_text() {
		$text = $this->is_purchasable() && $this->is_in_stock() ? __( 'Choose dates', 'rentpilot' ) : __( 'Read more', 'rentpilot' );

		/** This filter is documented in WooCommerce core: WC_Product_Simple::add_to_cart_text(). */
		return (string) apply_filters( 'woocommerce_product_add_to_cart_text', $text, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
	}
}
