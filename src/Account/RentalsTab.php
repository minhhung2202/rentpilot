<?php
/**
 * Rentals tab in My Account.
 *
 * @package RentPilot
 */

namespace RentPilot\Account;

use RentPilot\Email\RentalRows;
use RentPilot\Order\MissedPickups;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Rentals" tab to My Account that lists the customer's rentals (newest pickup first)
 * with their pickup, return and status, and shows the rental status with each rental item on
 * the customer's order page. Only the logged-in customer's own orders are read.
 */
final class RentalsTab {

	/**
	 * Endpoint key (prefixed so it never clashes with another plugin's account page).
	 */
	const ENDPOINT = 'rentpilot-rentals';

	/**
	 * Default URL slug.
	 */
	const SLUG = 'rentals';

	/**
	 * Formatted meta key of the rental status row on the order page.
	 */
	const STATUS_KEY = 'rentpilot_status';

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Create the tab.
	 *
	 * @param BookingRepository $bookings Bookings storage.
	 */
	public function __construct( BookingRepository $bookings ) {
		$this->bookings = $bookings;
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( $this, 'title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'content' ) );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'status_row' ), 20, 2 );
	}

	/**
	 * Register the endpoint with WooCommerce (rewrite rule and URL helpers).
	 *
	 * @param array<string, string> $vars Query vars.
	 * @return array<string, string>
	 */
	public function add_query_var( $vars ) {
		$vars = (array) $vars;

		/**
		 * Filters the URL slug of the My Account rentals page. Save the permalinks after
		 * changing it.
		 *
		 * @since 1.0.0
		 *
		 * @param string $slug Slug.
		 */
		$vars[ self::ENDPOINT ] = sanitize_title( (string) apply_filters( 'rentpilot_account_rentals_slug', self::SLUG ) );
		return $vars;
	}

	/**
	 * Add "Rentals" after "Orders" in the My Account menu.
	 *
	 * @param array<string, string> $items Menu items.
	 * @return array<string, string>
	 */
	public function add_menu_item( $items ) {
		$items = (array) $items;
		$label = __( 'Rentals', 'rentpilot' );
		$at    = array_search( 'orders', array_keys( $items ), true );
		if ( false === $at ) {
			$items[ self::ENDPOINT ] = $label;
			return $items;
		}
		return array_slice( $items, 0, $at + 1, true ) + array( self::ENDPOINT => $label ) + array_slice( $items, $at + 1, null, true );
	}

	/**
	 * Page title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Rentals', 'rentpilot' );
	}

	/**
	 * Show the customer's rentals.
	 *
	 * @param mixed $page Page number from the URL.
	 */
	public function content( $page = 1 ): void {
		$customer_id = get_current_user_id();
		if ( $customer_id <= 0 ) {
			return;
		}

		$current = max( 1, absint( $page ) );

		/**
		 * Filters how many rentals the My Account rentals page shows per page.
		 *
		 * @since 1.0.0
		 *
		 * @param int $per_page Rentals per page.
		 */
		$per_page = max( 1, min( 100, (int) apply_filters( 'rentpilot_account_rentals_per_page', 10 ) ) );
		$query    = array(
			'order_ids' => $this->order_ids( $customer_id ),
			'orderby'   => 'start',
			'order'     => 'DESC',
			'limit'     => $per_page,
			'offset'    => ( $current - 1 ) * $per_page,
		);
		$found    = $this->bookings->search( $query );
		$last     = (int) ceil( $found['total'] / $per_page );
		if ( $current > $last && $last > 0 ) {
			// A page past the end (e.g. an old link): show the last page.
			$current         = $last;
			$query['offset'] = ( $current - 1 ) * $per_page;
			$found           = $this->bookings->search( $query );
		}

		wc_get_template(
			'myaccount/rentals.php',
			array(
				'rentals'      => $this->rows( $found['items'] ),
				'current_page' => $current,
				'max_pages'    => $last,
				'endpoint'     => self::ENDPOINT,
				'has_rentals'  => $found['total'] > 0,
			),
			WC()->template_path() . 'rentpilot/',
			RENTPILOT_PATH . 'templates/'
		);
	}

	/**
	 * Show the rental status with each rental item on the customer's order page.
	 *
	 * @param array<int|string, object> $formatted_meta Formatted meta.
	 * @param mixed                     $item           Order item.
	 * @return array<int|string, object>
	 */
	public function status_row( $formatted_meta, $item ) {
		if ( is_admin() || ! $item instanceof \WC_Order_Item_Product || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'view-order' ) ) {
			return $formatted_meta;
		}
		$order = wc_get_order( $item->get_order_id() );
		if ( ! $order instanceof \WC_Order ) {
			return $formatted_meta;
		}
		$rental  = RentalItem::find( $order, $item->get_id() );
		$booking = null === $rental || 0 === $rental->booking_id() ? null : $this->bookings->get( $rental->booking_id() );
		if ( null === $booking || ! $rental->owns( $booking ) ) {
			return $formatted_meta;
		}

		$label                              = self::status_label( $booking, $order );
		$formatted_meta                     = (array) $formatted_meta;
		$formatted_meta[ self::STATUS_KEY ] = (object) array(
			'key'           => self::STATUS_KEY,
			'value'         => $label,
			'display_key'   => __( 'Rental status', 'rentpilot' ),
			'display_value' => wpautop( esc_html( $label ) ),
		);
		return $formatted_meta;
	}

	/**
	 * Status of a rental in the customer's words.
	 *
	 * @param Booking   $booking Booking.
	 * @param \WC_Order $order   Order.
	 * @return string
	 */
	public static function status_label( Booking $booking, \WC_Order $order ): string {
		if ( Booking::STATUS_RESERVED === $booking->status && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			return __( 'Awaiting payment', 'rentpilot' );
		}
		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		if ( MissedPickups::is_reported( $booking, $order, $now ) ) {
			return __( 'Not picked up', 'rentpilot' );
		}
		// Still out after the rental end: overdue, even before an overdue check stored it.
		if ( $booking->is_late( $now ) ) {
			return __( 'Overdue', 'rentpilot' );
		}
		// The store completed the order without recording the pickup: the rental is over.
		if ( Booking::STATUS_RESERVED === $booking->status && $booking->end <= $now && $order->has_status( 'completed' ) ) {
			return __( 'Completed', 'rentpilot' );
		}
		$labels = array(
			Booking::STATUS_RESERVED  => __( 'Upcoming', 'rentpilot' ),
			Booking::STATUS_PICKED_UP => __( 'With you', 'rentpilot' ),
			Booking::STATUS_OVERDUE   => __( 'Overdue', 'rentpilot' ),
			Booking::STATUS_RETURNED  => __( 'Returned', 'rentpilot' ),
			Booking::STATUS_COMPLETED => __( 'Completed', 'rentpilot' ),
			Booking::STATUS_CANCELLED => __( 'Cancelled', 'rentpilot' ),
		);
		return $labels[ $booking->status ] ?? $booking->status;
	}

	/**
	 * IDs of the customer's orders (any status, no drafts), through the order API so it works
	 * with High-Performance Order Storage.
	 *
	 * @param int $customer_id Customer ID.
	 * @return int[]
	 */
	private function order_ids( int $customer_id ): array {
		$ids = wc_get_orders(
			array(
				'customer_id' => $customer_id,
				'status'      => array_keys( wc_get_order_statuses() ),
				'type'        => 'shop_order',
				'limit'       => -1,
				'return'      => 'ids',
			)
		);
		return is_array( $ids ) ? wp_parse_id_list( $ids ) : array();
	}

	/**
	 * Rows for the template.
	 *
	 * @param Booking[] $bookings Bookings.
	 * @return list<array{name: string, url: string, qty: int, pickup: string, return: string, extras: list<string>, status: string, order_number: string, order_url: string}>
	 */
	private function rows( array $bookings ): array {
		$rows   = array();
		$orders = array();
		foreach ( $bookings as $booking ) {
			if ( ! isset( $orders[ $booking->order_id ] ) ) {
				$orders[ $booking->order_id ] = wc_get_order( $booking->order_id );
			}
			$order  = $orders[ $booking->order_id ];
			$rental = $order instanceof \WC_Order ? RentalItem::find( $order, $booking->order_item_id ) : null;
			if ( ! $order instanceof \WC_Order || null === $rental ) {
				continue;
			}

			$product = $rental->item()->get_product();
			$row     = RentalRows::row( $rental );
			$rows[]  = array(
				'name'         => $row['name'],
				'url'          => $product instanceof \WC_Product && $product->is_visible() ? (string) $product->get_permalink() : '',
				'qty'          => $booking->qty,
				'pickup'       => $row['pickup'],
				'return'       => $row['return'],
				'extras'       => $row['extras'],
				'status'       => self::status_label( $booking, $order ),
				'order_number' => (string) $order->get_order_number(),
				'order_url'    => $order->get_view_order_url(),
			);
		}
		return $rows;
	}
}
