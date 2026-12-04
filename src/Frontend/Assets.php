<?php
/**
 * Booking form scripts and styles.
 *
 * @package RentPilot
 */

namespace RentPilot\Frontend;

use RentPilot\Product\RentalProduct;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the booking form assets built into `build/` and loads them only where a form is shown.
 */
final class Assets {

	/**
	 * Handle of the booking form script and style.
	 */
	const FORM = 'rentpilot-booking-form';

	/**
	 * Handle of the block editor script.
	 */
	const EDITOR = 'rentpilot-booking-form-editor';

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_assets' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_on_product_page' ) );
	}

	/**
	 * Register the scripts and the style. Missing build files (source checkout without a build) are skipped.
	 */
	public function register_assets(): void {
		$this->register_script( self::FORM, 'booking-form' );
		$this->register_script( self::EDITOR, 'booking-form-editor' );

		$style = 'build/style-booking-form.css';
		if ( file_exists( RENTPILOT_PATH . $style ) ) {
			wp_register_style( self::FORM, RENTPILOT_URL . $style, array(), (string) filemtime( RENTPILOT_PATH . $style ) );
			// The build ships a mirrored style-booking-form-rtl.css next to it.
			wp_style_add_data( self::FORM, 'rtl', 'replace' );
		}
	}

	/**
	 * Load the form assets in the page head on rental product pages, so the form is styled at once.
	 */
	public function enqueue_on_product_page(): void {
		if ( function_exists( 'is_product' ) && is_product() && RentalProduct::find_public( (int) get_queried_object_id() ) ) {
			self::enqueue_form();
		}
	}

	/**
	 * Load the booking form assets.
	 */
	public static function enqueue_form(): void {
		wp_enqueue_script( self::FORM );
		wp_enqueue_style( self::FORM );
	}

	/**
	 * Register a built script with the dependencies listed in its `.asset.php` file.
	 *
	 * @param string $handle Handle.
	 * @param string $name   Entry name in `build/`.
	 */
	private function register_script( string $handle, string $name ): void {
		$asset_file = RENTPILOT_PATH . 'build/' . $name . '.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;
		wp_register_script(
			$handle,
			RENTPILOT_URL . 'build/' . $name . '.js',
			(array) ( $asset['dependencies'] ?? array() ),
			(string) ( $asset['version'] ?? RENTPILOT_VERSION ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( $handle, 'rentpilot', RENTPILOT_PATH . 'languages' );
	}
}
