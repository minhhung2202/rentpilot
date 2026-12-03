<?php
/**
 * Rentals listed in a rental email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/rentpilot-rental-items.php.
 *
 * @package RentPilot\Templates
 * @version 0.1.0
 *
 * @var list<array{name: string, qty: int, pickup: string, return: string}> $rentals Rentals.
 * @var string[]                                                            $columns Time columns to show: pickup, return.
 */

defined( 'ABSPATH' ) || exit;

foreach ( $rentals as $rentpilot_rental ) {
	echo esc_html( $rentpilot_rental['name'] . ' × ' . $rentpilot_rental['qty'] ) . "\n";
	if ( in_array( 'pickup', $columns, true ) ) {
		echo esc_html__( 'Pickup', 'rentpilot' ) . ': ' . esc_html( $rentpilot_rental['pickup'] ) . "\n";
	}
	if ( in_array( 'return', $columns, true ) ) {
		echo esc_html__( 'Return', 'rentpilot' ) . ': ' . esc_html( $rentpilot_rental['return'] ) . "\n";
	}
	echo "\n";
}
