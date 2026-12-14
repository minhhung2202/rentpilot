<?php
/**
 * Queries behind the WooCommerce › Rentals screen.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use RentPilot\Order\MissedPickups;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the screen's filters into booking queries and rows: the rentals list and the counts
 * of its views.
 */
final class RentalsQuery {

	/**
	 * Views that pick rentals by the work to do (today's pickups and returns, missed pickups),
	 * besides the status views.
	 */
	const TODAY_VIEWS = array( 'handout_today', 'collect_today', Booking::MISSED_PICKUP );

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
	 * Bookings in each status, read once per request (the list and its views both use them).
	 *
	 * @var array<string, int>|null
	 */
	private $status_counts = null;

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
			Booking::STATUS_BLOCKED,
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
		} elseif ( Booking::STATUS_OVERDUE === $view ) {
			// Picked-up rentals past their end are overdue even before an overdue check stores it.
			$query['statuses'] = Booking::out_statuses();
			$query['end_to']   = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		} elseif ( Booking::STATUS_PICKED_UP === $view ) {
			$query['statuses'] = array( $view );
			$query['end_from'] = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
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

		if ( ! isset( $query['statuses'] ) && ! isset( $query['start_from'] ) && ! isset( $query['start_to'] ) && ! isset( $query['order_ids'] ) && 0 === $query['product_id'] ) {
			// The unfiltered list: its total is the sum of the view counts, so it is not counted again.
			$query['total'] = array_sum( $this->status_counts() );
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
		$now    = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$counts = $this->status_counts();
		$late   = $this->bookings->search(
			array(
				'statuses' => array( Booking::STATUS_PICKED_UP ),
				'end_to'   => $now,
				'limit'    => 1,
			)
		)['total'];
		if ( $late > 0 ) {
			$counts[ Booking::STATUS_PICKED_UP ] = max( 0, ( $counts[ Booking::STATUS_PICKED_UP ] ?? 0 ) - $late );
			$counts[ Booking::STATUS_OVERDUE ]   = ( $counts[ Booking::STATUS_OVERDUE ] ?? 0 ) + $late;
		}
		$days = $this->bookings->today_counts( $today['from'], $today['to'] );
		return array_merge(
			array(
				'all'                  => array_sum( $counts ),
				'handout_today'        => $days['handout'],
				'collect_today'        => $days['collect'],
				Booking::MISSED_PICKUP => array_sum( MissedPickups::by_order( $this->bookings, $now ) ),
			),
			$counts
		);
	}

	/**
	 * Bookings in each status, without cart holds; read once per request.
	 *
	 * @return array<string, int>
	 */
	private function status_counts(): array {
		if ( null === $this->status_counts ) {
			$this->status_counts = $this->bookings->status_counts();
		}
		return $this->status_counts;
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
