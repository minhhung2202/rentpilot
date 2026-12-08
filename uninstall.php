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

// Rental settings stored on products.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_rentpilot_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.

wp_clear_scheduled_hook( 'rentpilot_check_overdue' );
wp_clear_scheduled_hook( 'rentpilot_cleanup_holds' );

delete_option( 'rentpilot_version' );
delete_option( 'rentpilot_db_version' );
delete_option( 'rentpilot_install_lock' );
delete_option( 'rentpilot_closed_weekdays' );
delete_option( 'rentpilot_closed_dates' );
delete_option( 'rentpilot_opens' );
delete_option( 'rentpilot_closes' );
// Settings of every RentPilot email (WooCommerce stores them as woocommerce_{email id}_settings),
// found by name so an email added later is never missed.
$rentpilot_email_options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'woocommerce_rentpilot_' ) . '%' . $wpdb->esc_like( '_settings' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
foreach ( $rentpilot_email_options as $rentpilot_email_option ) {
	delete_option( $rentpilot_email_option );
}
delete_option( 'rentpilot_remove_data_on_uninstall' );
