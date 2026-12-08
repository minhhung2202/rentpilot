<?php
/**
 * Plugin Name:          RentPilot – Rental System for WooCommerce
 * Plugin URI:           https://woocommerce.com/products/rentpilot/
 * Description:          Rent products by the hour, day, week or month, with live prices, availability by units and pickup and return tracking.
 * Version:              1.0.0
 * Author:               Minh Hung
 * Author URI:           https://github.com/minhhung2202
 * Developer:            Minh Hung
 * Developer URI:        https://github.com/minhhung2202
 * Text Domain:          rentpilot
 * Domain Path:          /languages
 * Requires at least:    7.0
 * Tested up to:         7.1
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 11.2
 * WC tested up to:      11.3
 * License:              GPL-3.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-3.0.html
 *
 * @package RentPilot
 */

defined( 'ABSPATH' ) || exit;

define( 'RENTPILOT_VERSION', '1.0.0' );
define( 'RENTPILOT_FILE', __FILE__ );
define( 'RENTPILOT_PATH', plugin_dir_path( __FILE__ ) );
define( 'RENTPILOT_URL', plugin_dir_url( __FILE__ ) );

// Composer autoloader when available, otherwise a minimal PSR-4 fallback.
if ( file_exists( RENTPILOT_PATH . 'vendor/autoload.php' ) ) {
	require_once RENTPILOT_PATH . 'vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( $class_name ) {
			$prefix = 'RentPilot\\';
			if ( 0 !== strpos( $class_name, $prefix ) ) {
				return;
			}
			$file = RENTPILOT_PATH . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	);
}

// Declare compatibility with HPOS and Cart/Checkout Blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', RENTPILOT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', RENTPILOT_FILE, true );
		}
	}
);

register_activation_hook( RENTPILOT_FILE, array( \RentPilot\Install\Installer::class, 'activate' ) );
register_deactivation_hook( RENTPILOT_FILE, array( \RentPilot\Install\Installer::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\RentPilot\Plugin::instance();
	}
);
