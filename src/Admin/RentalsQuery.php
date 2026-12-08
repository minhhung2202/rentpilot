<?php
/**
 * Queries behind the WooCommerce › Rentals screen.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use RentPilot\Order\MissedPickups;
use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the screen's filters into booking queries and rows: the rentals list, the counts of
 * its views and the calendar.
 */
final class RentalsQuery {

	/**
	 * Views that pick rentals by the work to do (today's pickups and returns, missed pickups),
	 * besides the status views.
	 */
	const TODAY_VIEWS = array( 'handout_today', 'collect_today', Booking::MISSED_PICKUP );

	/**
	 * Most days the calendar shows at once.
	 */
	const MAX_CALENDAR_DAYS = 62;

	/**
	 * Most bookings the calendar shows at once.
	 */
	const MAX_CALENDAR_BOOKINGS = 2000;

	/**
	 * Most orders a search matches.
	 */
	const MAX_SEARCH_ORDERS = 500;

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Row builder.
	 *
	 * @var BookingRows
	 */
	private $rows;

	/**
	 * Create the service.
	 *
	 * @param BookingRepository $bookings Bookings storage.
	 * @param BookingRows       $rows     Row builder.
	 */
	public function __construct( BookingRepository $bookings, BookingRows $rows ) {
		$this->bookings = $bookings;
		$this->rows     = $rows;
	}

	/**
	 * Statuses shown on the screen (cart holds never are).
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return array(
			Booking::STATUS_RESERVED,
			Booking::STATUS_PICKED_UP,
			Booking::STATUS_OVERDUE,
			Booking::STATUS_RETURNED,
			Booking::STATUS_COMPLETED,
			Booking::STATUS_CANCELLED,
		);
	}

	/**
	 * Default sort of a view: the newest orders first, like WooCommerce › Orders, except the
	 * today views, which list the earliest pickup or return first (the next job to do).
	 *
	 * @param string $view View.
	 * @return array{orderby: string, order: string}
	 */
	public static function default_sort( string $view ): array {
		if ( 'handout_today' === $view ) {
			return array(
				'orderby' => 'start',
				'order'   => 'asc',
			);
		}
		if ( 'collect_today' === $view || Booking::MISSED_PICKUP === $view ) {
			return array(
				'orderby' => 'end',
				'order'   => 'asc',
			);
		}
		return array(
			'orderby' => 'order',
			'order'   => 'desc',
		);
	}

	/**
	 * One page of the rentals list.
	 *
	 * @param array<string, mixed> $args view (all, a today view or a status), product, search,
	 *                                   from / to (local pickup days, Y-m-d), orderby (order, start, end),
	 *                                   order (asc, desc), page and per_page.
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public function rentals( array $args ): array {
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$query    = array(
			'product_id' => (int) ( $args['product'] ?? 0 ),
			'orderby'    => (string) ( $args['orderby'] ?? 'order' ),
			'order'      => (string) ( $args['order'] ?? 'desc' ),
			'limit'      => $per_page,
			'offset'     => ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page,
		);

		$view  = (string) ( $args['view'] ?? 'all' );
		$today = Today::window();
		if ( 'handout_today' === $view ) {
			$query['statuses']   = array( Booking::STATUS_RESERVED );
			$query['start_from'] = $today['from'];
			$query['start_to']   = $today['to'];
		} elseif ( 'collect_today' === $view ) {
			$query['statuses'] = Booking::out_statuses();
			$query['end_from'] = $today['from'];
			$query['end_to']   = $today['to'];
		} elseif ( Booking::MISSED_PICKUP === $view ) {
			$now                = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
			$query['statuses']  = array( Booking::STATUS_RESERVED );
			$query['end_to']    = $now;
			$query['order_ids'] = array_keys( MissedPickups::by_order( $this->bookings, $now ) );
		} elseif ( in_array( $view, self::statuses(), true ) ) {
			$query['statuses'] = array( $view );
		}

		$from = (string) ( $args['from'] ?? '' );
		$to   = (string) ( $args['to'] ?? '' );
		if ( self::is_date( $from ) ) {
			$query['start_from'] = Today::start_of( $from );
		}
		if ( self::is_date( $to ) ) {
			$query['start_to'] = Today::end_of( $to );
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$found = self::matching_orders( $search );
			// Within a view limited to some orders (missed pickups), search those orders only.
			$query['order_ids'] = isset( $query['order_ids'] ) ? array_values( array_intersect( (array) $query['order_ids'], $found ) ) : $found;
		}

		$now    = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$result = $this->bookings->search( $query );
		return array(
			'rows'  => $this->rows->rows( $result['items'], $now, $this->bookings->products_with_late_items( $now ) ),
			'total' => $result['total'],
		);
	}

	/**
	 * Number of rentals in each view.
	 *
	 * @return array<string, int>
	 */
	public function view_counts(): array {
		$today  = Today::window();
		$counts = $this->bookings->status_counts();
		$days   = $this->bookings->today_counts( $today['from'], $today['to'] );
		return array_merge(
			array(
				'all'                  => array_sum( $counts ),
				'handout_today'        => $days['handout'],
				'collect_today'        => $days['collect'],
				Booking::MISSED_PICKUP => array_sum( MissedPickups::by_order( $this->bookings, new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) ),
			),
			$counts
		);
	}

	/**
	 * Calendar data: rental products that have bookings in the days (or the one asked for), with
	 * the bookings that block their items then.
	 *
	 * @param string $from    First local day, Y-m-d.
	 * @param string $to      Last local day, Y-m-d.
	 * @param int    $product Product ID, 0 for all.
	 * @return array{rows: list<array{product_id: int, product: string, units: int, bookings: list<array<string, mixed>>}>, truncated: bool}
	 */
	public function calendar( string $from, string $to, int $product = 0 ): array {
		$now       = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$bookings  = $this->bookings->in_window( Today::start_of( $from ), Today::end_of( $to ), $now, $product, self::MAX_CALENDAR_BOOKINGS + 1 );
		$truncated = count( $bookings ) > self::MAX_CALENDAR_BOOKINGS;
		$bookings  = array_slice( $bookings, 0, self::MAX_CALENDAR_BOOKINGS );

		// Rows of all products at once, so orders and products are read once per page.
		$by_product = array();
		if ( $product > 0 ) {
			$by_product[ $product ] = array();
		}
		$built = $this->rows->rows( $bookings, $now, $this->bookings->products_with_late_items( $now ) );
		foreach ( $bookings as $index => $booking ) {
			if ( isset( $built[ $index ] ) ) {
				$by_product[ $booking->product_id ][] = $built[ $index ];
			}
		}

		$rows = array();
		foreach ( $by_product as $product_id => $items ) {
			$item   = wc_get_product( $product_id );
			$rows[] = array(
				'product_id' => (int) $product_id,
				'product'    => $item instanceof \WC_Product ? $item->get_name() : __( '(deleted product)', 'rentpilot' ),
				'units'      => $item instanceof RentalProduct ? (int) RentalSettings::get( $item )['units'] : 0,
				'bookings'   => $items,
			);
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return strcasecmp( $a['product'], $b['product'] );
			}
		);

		$data = array(
			'rows'      => $rows,
			'truncated' => $truncated,
		);

		/**
		 * Filters the Rentals calendar data.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, mixed> $data    Calendar data: rows and truncated.
		 * @param string               $from    First day, Y-m-d.
		 * @param string               $to      Last day, Y-m-d.
		 * @param int                  $product Product ID, 0 for all.
		 */
		return (array) apply_filters( 'rentpilot_admin_calendar', $data, $from, $to, $product );
	}

	/**
	 * Whether a value is a real `Y-m-d` date.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_date( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return false;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * Orders matching a search: an order number, or a customer name, email or address.
	 *
	 * @param string $search Search text.
	 * @return int[]
	 */
	private static function matching_orders( string $search ): array {
		$ids = array();
		if ( ctype_digit( $search ) ) {
			$ids[] = (int) $search;
		}
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// wc_order_search() applies the default query limit (posts_per_page) with HPOS.
			$found = wc_get_orders(
				array(
					's'      => $search,
					'type'   => 'shop_order',
					'status' => array_keys( wc_get_order_statuses() ),
					'limit'  => self::MAX_SEARCH_ORDERS,
					'return' => 'ids',
				)
			);
		} else {
			$found = wc_order_search( $search );
		}
		return array_values( array_unique( array_merge( $ids, array_slice( array_map( 'intval', (array) $found ), 0, self::MAX_SEARCH_ORDERS ) ) ) );
	}
}
