<?php
// phpcs:ignoreFile -- Test stubs of WordPress and WooCommerce functions and classes.
/**
 * Minimal WordPress and WooCommerce stubs for unit tests.
 *
 * @package RentPilot
 */

	if ( ! function_exists( 'wp_timezone' ) ) {
		/**
		 * Timezone stub: the zone in $GLOBALS['rentpilot_test_timezone'], UTC by default.
		 *
		 * @return DateTimeZone
		 */
		function wp_timezone() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
			return new DateTimeZone( $GLOBALS['rentpilot_test_timezone'] ?? 'UTC' );
		}
	}

	if ( ! function_exists( 'wc_get_price_decimal_separator' ) ) {
		/**
		 * Decimal separator stub: the one in $GLOBALS['rentpilot_test_decimal_separator'], a dot by default.
		 *
		 * @return string
		 */
		function wc_get_price_decimal_separator() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WooCommerce function.
			return $GLOBALS['rentpilot_test_decimal_separator'] ?? '.';
		}
	}

	if ( ! function_exists( 'wc_get_price_decimals' ) ) {
		/**
		 * Price decimals stub: the number in $GLOBALS['rentpilot_test_price_decimals'], 2 by default.
		 *
		 * @return int
		 */
		function wc_get_price_decimals() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WooCommerce function.
			return $GLOBALS['rentpilot_test_price_decimals'] ?? 2;
		}
	}

	if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
		/**
		 * Order item stub with meta and no product.
		 */
		class WC_Order_Item_Product {
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Test stub of a WooCommerce class.

			/**
			 * Meta.
			 *
			 * @var array<string, mixed>
			 */
			public $meta = array();

			/**
			 * Item ID.
			 *
			 * @var int
			 */
			public $id = 0;

			/**
			 * Item ID.
			 *
			 * @return int
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * Meta value.
			 *
			 * @param string $key Key.
			 * @return mixed
			 */
			public function get_meta( $key ) {
				return $this->meta[ $key ] ?? '';
			}

			/**
			 * Product: none.
			 *
			 * @return null
			 */
			public function get_product() {
				return null;
			}
		}
	}

	if ( ! class_exists( 'WC_Order' ) ) {
		/**
		 * Order stub with a status.
		 */
		class WC_Order {
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Test stub of a WooCommerce class.

			/**
			 * Status.
			 *
			 * @var string
			 */
			public $status = 'processing';

			/**
			 * Order ID.
			 *
			 * @var int
			 */
			public $id = 0;

			/**
			 * Order ID.
			 *
			 * @return int
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * Whether the order has one of the statuses.
			 *
			 * @param string|string[] $statuses Statuses.
			 * @return bool
			 */
			public function has_status( $statuses ) {
				return in_array( $this->status, (array) $statuses, true );
			}
		}
	}

