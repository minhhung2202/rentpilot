<?php
/**
 * "Rental" tab in the product data meta box.
 *
 * @package RentPilot
 */

namespace RentPilot\Product\Admin;

use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Product\RentalSettingsValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the Rental tab, saves its fields and reports validation errors next to each field.
 *
 * When a submission has errors the stored settings are left unchanged; the submitted values and
 * the errors are kept for a few minutes so the reloaded edit screen can show them.
 */
final class ProductPanel {

	/**
	 * Form field name holding all rental settings.
	 */
	const FIELD = 'rentpilot';

	/**
	 * Seconds the errors of a failed save are kept for the next page load.
	 */
	const ERRORS_TTL = 300;

	/**
	 * Keys of text fields, such as a price rule's name: their values are never read as numbers.
	 */
	const TEXT_KEYS = array( 'name', 'label', 'title', 'description', 'note', 'text' );

	/**
	 * Hook into the product edit screen.
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Add the Rental tab and show the inventory tab (SKU) for rentals.
	 *
	 * @param array<string, array<string, mixed>> $tabs Product data tabs.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_tab( array $tabs ): array {
		$tabs['rentpilot'] = array(
			'label'    => __( 'Rental', 'rentpilot' ),
			'target'   => 'rentpilot-product-data',
			'class'    => array( 'show_if_' . RentalProduct::TYPE ),
			'priority' => 15,
		);

		if ( isset( $tabs['inventory']['class'] ) && is_array( $tabs['inventory']['class'] ) ) {
			$tabs['inventory']['class'][] = 'show_if_' . RentalProduct::TYPE;
		}

		return $tabs;
	}

	/**
	 * Print the Rental panel.
	 */
	public function render_panel(): void {
		global $product_object;

		if ( ! $product_object instanceof \WC_Product ) {
			return;
		}

		$failed   = $this->pull_failed_save( $product_object->get_id() );
		$settings = null !== $failed ? RentalSettings::with_defaults( $failed['input'] ) : RentalSettings::get( $product_object );
		$errors   = null !== $failed ? $failed['errors'] : array();

		( new RentalPanelView() )->render( $product_object, $settings, $errors );
	}

	/**
	 * Validate and store the submitted settings when a rental product is saved.
	 *
	 * Runs inside WooCommerce's product save, after it checked its own nonce and the
	 * edit_post capability; both are checked again here so the method is safe on its own.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public function save( $product ): void {
		if ( ! $product instanceof RentalProduct ) {
			return;
		}
		$nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_key( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) || ! current_user_can( 'edit_post', $product->get_id() ) || ! isset( $_POST[ self::FIELD ] ) ) {
			return;
		}

		$input  = $this->normalize_decimals( $this->sanitize( wp_unslash( $_POST[ self::FIELD ] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized recursively by sanitize().
		$result = ( new RentalSettingsValidator() )->validate( $input );

		/**
		 * Filters the validated rental settings, so add-ons validate the fields they add to the
		 * panel: they add their settings and any errors (keyed by dotted field path).
		 *
		 * @since 1.0.0
		 *
		 * @param array{settings: array<string, mixed>, errors: array<string, string>} $result  Validated settings and errors.
		 * @param array<string, mixed>                                                 $input   Submitted settings, sanitized.
		 * @param RentalProduct                                                        $product Product.
		 */
		$result = self::checked_result( apply_filters( 'rentpilot_validate_rental_settings', $result, $input, $product ), $result );

		/**
		 * Filters the validation errors of submitted rental settings.
		 *
		 * Keys are dotted field paths (such as `pricing.rates.day`), values are messages.
		 * Return a non-empty array to stop the settings from being saved.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $errors   Field errors.
		 * @param array<string, mixed>  $settings Validated settings.
		 * @param RentalProduct         $product  Product being saved.
		 */
		$errors = (array) apply_filters( 'rentpilot_rental_settings_errors', $result['errors'], $result['settings'], $product );

		if ( array() !== $errors ) {
			set_transient(
				$this->failed_save_key( $product->get_id() ),
				array(
					'input'  => $input,
					'errors' => $errors,
				),
				self::ERRORS_TTL
			);
			\WC_Admin_Meta_Boxes::add_error( __( 'The rental settings were not saved. Fix the highlighted fields in the Rental tab and update the product again.', 'rentpilot' ) );
			return;
		}

		// Keep the settings of an add-on that is not active right now.
		$stored = $product->get_meta( RentalSettings::META_KEY );
		RentalSettings::set( $product, RentalSettings::keep_unknown( $result['settings'], is_array( $stored ) ? $stored : array() ) );

		/**
		 * Fires after valid rental settings were set on a product (before the product is saved).
		 *
		 * @since 1.0.0
		 *
		 * @param RentalProduct        $product  Product.
		 * @param array<string, mixed> $settings Settings.
		 */
		do_action( 'rentpilot_rental_settings_saved', $product, $result['settings'] );
	}

	/**
	 * Load the panel script and styles on product edit screens only.
	 */
	public function enqueue_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}

		wp_enqueue_style( 'rentpilot-admin-product', RENTPILOT_URL . 'assets/css/admin-product.css', array( 'woocommerce_admin_styles' ), RENTPILOT_VERSION );
		wp_enqueue_script( 'rentpilot-admin-product', RENTPILOT_URL . 'assets/js/admin-product.js', array( 'jquery', 'wc-admin-product-meta-boxes', 'clipboard', 'wp-a11y', 'wp-api-fetch' ), RENTPILOT_VERSION, true );
		wp_localize_script(
			'rentpilot-admin-product',
			'rentpilotProductPanel',
			array(
				'messages' => array(
					'copied'       => __( 'Copied!', 'rentpilot' ),
					'resetConfirm' => __( 'Make a new address? The current one stops working, so calendars that use it must be updated.', 'rentpilot' ),
					'resetDone'    => __( 'New address made. Update it in your calendars.', 'rentpilot' ),
					'failed'       => __( 'The request failed. Reload the page and try again.', 'rentpilot' ),
				),
			)
		);
	}

	/**
	 * A filtered validation result, or the unfiltered one when a filter broke its shape.
	 *
	 * Add-ons may only add settings and errors: the core settings validated by RentPilot are
	 * put back over the filtered ones (keeping keys an add-on added inside them, such as
	 * pricing tiers), and the core errors are kept.
	 *
	 * @param mixed                                                                $filtered Filtered result.
	 * @param array{settings: array<string, mixed>, errors: array<string, string>} $fallback Unfiltered result.
	 * @return array{settings: array<string, mixed>, errors: array<string, string>}
	 */
	public static function checked_result( $filtered, array $fallback ): array {
		if ( ! is_array( $filtered ) || ! is_array( $filtered['settings'] ?? null ) || ! is_array( $filtered['errors'] ?? null ) ) {
			return $fallback;
		}
		$settings = $filtered['settings'];
		foreach ( $fallback['settings'] as $key => $value ) {
			$settings[ $key ] = is_array( $value ) && is_array( $settings[ $key ] ?? null ) ? self::restore( $settings[ $key ], $value ) : $value;
		}
		return array(
			'settings' => $settings,
			'errors'   => array_merge( array_map( 'strval', $filtered['errors'] ), $fallback['errors'] ),
		);
	}

	/**
	 * Put validated values back over filtered ones, at every level, keeping extra keys. Lists
	 * are taken as validated.
	 *
	 * @param array<int|string, mixed> $filtered  Filtered values.
	 * @param array<int|string, mixed> $validated Validated values (a map or a list).
	 * @return array<int|string, mixed>
	 */
	private static function restore( array $filtered, array $validated ): array {
		if ( array_values( $validated ) === $validated ) {
			return $validated;
		}
		foreach ( $validated as $key => $value ) {
			$filtered[ $key ] = is_array( $value ) && is_array( $filtered[ $key ] ?? null ) ? self::restore( $filtered[ $key ], $value ) : $value;
		}
		return $filtered;
	}

	/**
	 * Read and delete the errors left by a failed save of this product by the current user.
	 *
	 * @param int $product_id Product ID.
	 * @return array{input: array<string, mixed>, errors: array<string, string>}|null
	 */
	private function pull_failed_save( int $product_id ): ?array {
		$key    = $this->failed_save_key( $product_id );
		$failed = get_transient( $key );
		if ( ! is_array( $failed ) || ! isset( $failed['input'], $failed['errors'] ) ) {
			return null;
		}
		delete_transient( $key );
		return array(
			'input'  => (array) $failed['input'],
			'errors' => (array) $failed['errors'],
		);
	}

	/**
	 * Transient key for a failed save, per user and product.
	 *
	 * @param int $product_id Product ID.
	 * @return string
	 */
	private function failed_save_key( int $product_id ): string {
		return 'rentpilot_failed_save_' . get_current_user_id() . '_' . $product_id;
	}

	/**
	 * Sanitize every value of a nested array as a text field.
	 *
	 * @param mixed $value Submitted value.
	 * @return mixed
	 */
	private function sanitize( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( $this, 'sanitize' ), $value );
		}
		return sanitize_text_field( (string) $value );
	}

	/**
	 * Turn the store's decimal separator into a dot so the validator can read decimals. Only
	 * numbers in fields that are not text fields change: "-12,5" becomes "-12.5", while a rule
	 * named "2,5" or "Summer, peak" keeps its comma.
	 *
	 * @param mixed      $value Sanitized value.
	 * @param int|string $key   Key of the value.
	 * @return mixed
	 */
	private function normalize_decimals( $value, $key = '' ) {
		if ( is_array( $value ) ) {
			$normalized = array();
			foreach ( $value as $child_key => $child ) {
				$normalized[ $child_key ] = $this->normalize_decimals( $child, $child_key );
			}
			return $normalized;
		}
		$separator = wc_get_price_decimal_separator();
		if ( '.' === $separator || in_array( (string) $key, self::TEXT_KEYS, true ) || ! preg_match( '/^\s*[+-]?[\d' . preg_quote( $separator, '/' ) . ']+\s*$/', (string) $value ) ) {
			return $value;
		}
		return str_replace( $separator, '.', (string) $value );
	}
}
