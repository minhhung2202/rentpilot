<?php
/**
 * Uninstall RentPilot. Data is only removed when the store opts in.
 *
 * @package RentPilot
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( 'yes' !== get_option( 'rentpilot_remove_data_on_uninstall', 'no' ) ) {
	return;
}

require_once __DIR__ . '/src/Install/Schema.php';

global $wpdb;

\RentPilot\Install\Schema::drop();

// Rental settings stored on products, and rental meta of orders stored as posts.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_rentpilot_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.

// Rental data stored on order lines: the period, booking and hold IDs, the extras snapshot, and
// the readable period rows older versions stored.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s', $wpdb->prefix . 'woocommerce_order_itemmeta', $wpdb->esc_like( '_rentpilot_' ) . '%', $wpdb->esc_like( 'rentpilot_period_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.

// Rental meta of orders in High-Performance Order Storage, when its table exists.
$rentpilot_orders_meta = $wpdb->prefix . 'wc_orders_meta';
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $rentpilot_orders_meta ) ) ) === $rentpilot_orders_meta ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $rentpilot_orders_meta, $wpdb->esc_like( '_rentpilot_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
}

// Rows per page chosen on the Rentals screen.
delete_metadata( 'user', 0, 'rentpilot_rentals_per_page', '', true );

wp_clear_scheduled_hook( 'rentpilot_cleanup_holds' );

delete_option( 'rentpilot_version' );
delete_option( 'rentpilot_db_version' );
delete_option( 'rentpilot_install_lock' );
delete_option( 'rentpilot_closed_weekdays' );
delete_option( 'rentpilot_closed_dates' );
delete_option( 'rentpilot_opens' );
delete_option( 'rentpilot_closes' );
// RentPilot Pro reads this opt-in when it is deleted: keep it while Pro is still installed, and
// Pro removes it then. Pro is found by its main file name or text domain, wherever it is installed.
if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
$rentpilot_pro_installed = false;
foreach ( get_plugins() as $rentpilot_plugin_file => $rentpilot_plugin_data ) {
	if ( 'rentpilot-pro.php' === basename( $rentpilot_plugin_file ) || 'rentpilot-pro' === ( $rentpilot_plugin_data['TextDomain'] ?? '' ) ) {
		$rentpilot_pro_installed = true;
		break;
	}
}
if ( ! $rentpilot_pro_installed ) {
	delete_option( 'rentpilot_remove_data_on_uninstall' );
}
