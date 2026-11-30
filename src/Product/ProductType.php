<?php
/**
 * Registers the rental product type.
 *
 * @package RentPilot
 */

namespace RentPilot\Product;

defined( 'ABSPATH' ) || exit;

/**
 * Adds "Rental product" to the product type selector and maps it to RentalProduct.
 */
final class ProductType {

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		add_filter( 'product_type_selector', array( $this, 'add_to_selector' ) );
		add_filter( 'woocommerce_product_class', array( $this, 'product_class' ), 10, 2 );
	}

	/**
	 * Add the type to the "Product data" type dropdown.
	 *
	 * @param array<string, string> $types Product types.
	 * @return array<string, string>
	 */
	public function add_to_selector( array $types ): array {
		$types[ RentalProduct::TYPE ] = __( 'Rental product', 'rentpilot' );
		return $types;
	}

	/**
	 * Use RentalProduct for products of the rental type.
	 *
	 * @param string $classname    Class WooCommerce would use.
	 * @param string $product_type Product type.
	 * @return string
	 */
	public function product_class( $classname, $product_type ) {
		return RentalProduct::TYPE === $product_type ? RentalProduct::class : $classname;
	}
}
