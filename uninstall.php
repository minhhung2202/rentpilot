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

delete_option( 'rentpilot_version' );
delete_option( 'rentpilot_install_lock' );
delete_option( 'rentpilot_remove_data_on_uninstall' );
