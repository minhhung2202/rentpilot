<?php
/**
 * Calendar (iCal) feed of a rental product.
 *
 * @package RentPilot
 */

namespace RentPilot\Ical;

use RentPilot\Admin\BookingRows;
use RentPilot\Product\RentalProduct;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the dates a rental product is booked as an iCal feed, so the store can see them in
 * Google Calendar, Outlook or Apple Calendar, or block them on another channel such as Airbnb.
 *
 * The feed is read by calendar apps that cannot log in, so a secret token in its address is the
 * only check. It holds no customer data: only the product name and the booked dates.
 */
final class CalendarFeed {

	/**
	 * Product meta holding the secret token.
	 */
	const TOKEN_META = '_rentpilot_ical_token';

	/**
	 * Field of the product form that asks for a new token.
	 */
	const NEW_TOKEN_FIELD = 'rentpilot_ical_new_token';

	/**
	 * Route, under the rentpilot/v1 namespace.
	 */
	const ROUTE = '/products/(?P<id>\d+)/calendar.ics';

	/**
	 * Days before today the feed still lists, so recent rentals stay visible.
	 */
	const DAYS_BACK = 30;

	/**
	 * Days ahead the feed lists.
	 */
	const DAYS_AHEAD = 730;

	/**
	 * Bookings table.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Constructor.
	 *
	 * @param BookingRepository $bookings Bookings table.
	 */
	public function __construct( BookingRepository $bookings ) {
		$this->bookings = $bookings;
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve' ), 10, 3 );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
	}

	/**
	 * Register the feed route.
	 */
	public function register_route(): void {
		register_rest_route(
			'rentpilot/v1',
			self::ROUTE,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_feed' ),
				'permission_callback' => array( $this, 'can_read_feed' ),
				'args'                => array(
					'token' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	/**
	 * Whether the token in the request is the product's. Both a wrong token and a missing product
	 * answer "not found", so the address does not reveal which products exist.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function can_read_feed( \WP_REST_Request $request ) {
		$product = wc_get_product( (int) $request['id'] );
		$stored  = $product instanceof RentalProduct ? (string) $product->get_meta( self::TOKEN_META ) : '';
		if ( '' === $stored || ! hash_equals( $stored, (string) $request['token'] ) ) {
			return new \WP_Error( 'rentpilot_feed_not_found', __( 'Calendar not found.', 'rentpilot' ), array( 'status' => 404 ) );
		}
		return true;
	}

	/**
	 * The feed.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_feed( \WP_REST_Request $request ): \WP_REST_Response {
		$product  = wc_get_product( (int) $request['id'] );
		$name     = $product instanceof \WC_Product ? $product->get_name() : '';
		$response = new \WP_REST_Response( IcalWriter::calendar( $name, $this->events( (int) $request['id'], $name ) ) );
		$response->header( 'Content-Type', 'text/calendar; charset=utf-8' );
		$response->header( 'Content-Disposition', 'inline; filename="rentpilot-' . (int) $request['id'] . '.ics"' );
		$response->header( 'Cache-Control', 'private, max-age=0, no-store' );
		$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
		return $response;
	}

	/**
	 * Print the feed as plain iCal text instead of JSON.
	 *
	 * @param bool  $served  Whether the request was already served.
	 * @param mixed $result  Response.
	 * @param mixed $request Request.
	 * @return bool
	 */
	public function serve( $served, $result, $request ) {
		if ( $served || ! $result instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return $served;
		}
		if ( '/rentpilot/v1' . self::ROUTE !== $result->get_matched_route() || 200 !== $result->get_status() || ! is_string( $result->get_data() ) ) {
			return $served;
		}
		if ( 'HEAD' !== $request->get_method() ) {
			echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- iCalendar text, escaped for its format by IcalWriter.
		}
		return true;
	}

	/**
	 * Events of a product: every rental and blocked period from DAYS_BACK ago to DAYS_AHEAD on,
	 * without cart holds or cancelled rentals.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $name       Product name.
	 * @return list<array<string, mixed>>
	 */
	public function events( int $product_id, string $name ): array {
		$now      = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$bookings = $this->bookings->in_window( $now->modify( '-' . self::DAYS_BACK . ' days' ), $now->modify( '+' . self::DAYS_AHEAD . ' days' ), $now, $product_id );

		$host   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$events = array();
		foreach ( $bookings as $booking ) {
			$events[] = self::event( $booking, $name, $host );
		}

		/**
		 * Filters the events of a product's iCal feed. Each event has uid, start, end (\DateTimeImmutable),
		 * all_day (bool), summary and stamp.
		 *
		 * @since 1.1.0
		 *
		 * @param list<array<string, mixed>> $events     Events.
		 * @param int                        $product_id Product ID.
		 * @param Booking[]                  $bookings   Bookings the events come from.
		 */
		$events = array_values( array_filter( (array) apply_filters( 'rentpilot_ical_feed_events', $events, $product_id, $bookings ), 'is_array' ) );
		return $events;
	}

	/**
	 * One event: all-day dates when the rental starts and ends at the store's midnight (rented by
	 * the day), else exact times.
	 *
	 * @param Booking $booking Booking.
	 * @param string  $name    Product name.
	 * @param string  $host    Site host, for unique event IDs.
	 * @return array<string, mixed>
	 */
	public static function event( Booking $booking, string $name, string $host ): array {
		$zone    = wp_timezone();
		$start   = $booking->start->setTimezone( $zone );
		$end     = $booking->end->setTimezone( $zone );
		$all_day = BookingRows::is_whole_days( $booking );

		if ( Booking::STATUS_BLOCKED === $booking->status ) {
			/* translators: %s: product name. */
			$summary = sprintf( __( '%s: unavailable', 'rentpilot' ), $name );
		} elseif ( $booking->qty > 1 ) {
			/* translators: 1: product name, 2: number of items. */
			$summary = sprintf( __( '%1$s: booked × %2$d', 'rentpilot' ), $name, $booking->qty );
		} else {
			/* translators: %s: product name. */
			$summary = sprintf( __( '%s: booked', 'rentpilot' ), $name );
		}

		return array(
			'uid'     => 'rentpilot-booking-' . $booking->id . '@' . $host,
			'start'   => $start,
			'end'     => $end,
			'all_day' => $all_day,
			'summary' => $summary,
			'stamp'   => $booking->updated ?? $booking->start,
		);
	}

	/**
	 * The product's token, made on first use.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function token( \WC_Product $product ): string {
		$token = (string) $product->get_meta( self::TOKEN_META );
		if ( '' === $token && $product->get_id() > 0 ) {
			$token = self::new_token();
			update_post_meta( $product->get_id(), self::TOKEN_META, $token );
			$product->update_meta_data( self::TOKEN_META, $token );
		}
		return $token;
	}

	/**
	 * Address of a product's feed, with its token.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function url( \WC_Product $product ): string {
		return add_query_arg( 'token', self::token( $product ), rest_url( 'rentpilot/v1/products/' . $product->get_id() . '/calendar.ics' ) );
	}

	/**
	 * Make a new token when the store asks for one, so the old address stops working.
	 *
	 * Runs inside WooCommerce's product save, after it checked its nonce; the nonce and the
	 * capability are checked again here so the method is safe on its own.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public function save( $product ): void {
		if ( ! $product instanceof RentalProduct ) {
			return;
		}
		$nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_key( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}
		if ( isset( $_POST[ self::NEW_TOKEN_FIELD ] ) && 'yes' === sanitize_key( wp_unslash( $_POST[ self::NEW_TOKEN_FIELD ] ) ) ) {
			$product->update_meta_data( self::TOKEN_META, self::new_token() );
		}
	}

	/**
	 * A random token.
	 *
	 * @return string
	 */
	private static function new_token(): string {
		return strtolower( wp_generate_password( 32, false, false ) );
	}
}
