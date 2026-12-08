<?php
/**
 * "Rentals today" dashboard widget.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Order\MissedPickups;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * A dashboard widget with today's counts: rentals to hand out, to collect, overdue and missed
 * pickups, each
 * linking to that view of WooCommerce › Rentals. Counts only, one query, no promotion; users
 * can hide it under Screen Options like any widget.
 */
final class DashboardWidget {

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Create the widget.
	 *
	 * @param BookingRepository $bookings Bookings storage.
	 */
	public function __construct( BookingRepository $bookings ) {
		$this->bookings = $bookings;
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'add' ) );
	}

	/**
	 * Add the widget for users who manage orders.
	 */
	public function add(): void {
		if ( current_user_can( 'edit_shop_orders' ) ) {
			wp_add_dashboard_widget( 'rentpilot_today', __( 'Rentals today', 'rentpilot' ), array( $this, 'render' ) );
		}
	}

	/**
	 * Print the widget.
	 */
	public function render(): void {
		$today  = Today::window();
		$counts = $this->bookings->today_counts( $today['from'], $today['to'] );
		$items  = array(
			'handout_today'        => array( __( 'To hand out', 'rentpilot' ), $counts['handout'] ),
			'collect_today'        => array( __( 'To collect', 'rentpilot' ), $counts['collect'] ),
			'overdue'              => array( __( 'Overdue', 'rentpilot' ), $counts['overdue'] ),
			Booking::MISSED_PICKUP => array( __( 'Missed pickups', 'rentpilot' ), array_sum( MissedPickups::by_order( $this->bookings, new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) ) ),
		);

		echo '<table class="widefat striped"><tbody>';
		foreach ( $items as $view => $item ) {
			printf(
				'<tr><th scope="row"><a href="%1$s">%2$s</a></th><td>%3$s</td></tr>',
				esc_url( RentalsPage::url( $view ) ),
				esc_html( $item[0] ),
				esc_html( number_format_i18n( $item[1] ) )
			);
		}
		echo '</tbody></table>';
		printf( '<p><a href="%1$s">%2$s</a></p>', esc_url( RentalsPage::url() ), esc_html__( 'All rentals', 'rentpilot' ) );
	}
}
