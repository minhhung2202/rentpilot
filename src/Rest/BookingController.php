<?php
/**
 * REST routes of the booking form.
 *
 * @package RentPilot
 */

namespace RentPilot\Rest;

use RentPilot\Frontend\QuoteSummary;
use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Product\UnitLabels;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\Calendar;
use RentPilot\Rental\Extras;
use RentPilot\Rental\PeriodFactory;
use RentPilot\Rental\QuoteService;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only routes the booking form calls: free days, free times, the price of a period and
 * the prices of a few rental lengths from one start.
 *
 * They are public like the product page itself, but only for rental products the visitor
 * may see, and they expose counts of free items, never booking details.
 */
final class BookingController {

	/**
	 * Route namespace.
	 */
	const NAMESPACE = 'rentpilot/v1';

	/**
	 * Days shown when no range is asked for.
	 */
	const DEFAULT_DAYS = 42;

	/**
	 * Most return times one prices request may ask for.
	 */
	const MAX_PRICES = 8;

	/**
	 * Availability.
	 *
	 * @var AvailabilityService
	 */
	private $availability;

	/**
	 * Quotes.
	 *
	 * @var QuoteService
	 */
	private $quotes;

	/**
	 * Create the controller.
	 *
	 * @param AvailabilityService $availability Availability.
	 * @param QuoteService        $quotes       Quotes.
	 */
	public function __construct( AvailabilityService $availability, QuoteService $quotes ) {
		$this->availability = $availability;
		$this->quotes       = $quotes;
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$date = array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => array( Args::class, 'is_date' ),
		);
		$time = array(
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => array( Args::class, 'is_date_or_datetime' ),
		);

		register_rest_route(
			self::NAMESPACE,
			'/products/(?P<id>\d+)/availability',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_availability' ),
				'permission_callback' => array( $this, 'can_read_product' ),
				'args'                => array(
					'from' => $date,
					'to'   => $date,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/products/(?P<id>\d+)/slots',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_slots' ),
				'permission_callback' => array( $this, 'can_read_product' ),
				'args'                => array(
					'date' => array_merge( $date, array( 'required' => true ) ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/products/(?P<id>\d+)/quote',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_quote' ),
				'permission_callback' => array( $this, 'can_read_product' ),
				'args'                => array(
					'start'  => $time,
					'end'    => $time,
					'qty'    => array(
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'maximum'           => 9999,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'extras' => array(
						'type'              => 'array',
						'default'           => array(),
						'items'             => array( 'type' => 'string' ),
						'maxItems'          => Extras::MAX,
						'sanitize_callback' => array( Extras::class, 'keys' ),
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/products/(?P<id>\d+)/prices',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_prices' ),
				'permission_callback' => array( $this, 'can_read_product' ),
				'args'                => array(
					'start' => $time,
					'ends'  => array(
						'type'              => 'array',
						'required'          => true,
						'items'             => array( 'type' => 'string' ),
						'minItems'          => 1,
						'maxItems'          => self::MAX_PRICES,
						'sanitize_callback' => array( $this, 'sanitize_ends' ),
						'validate_callback' => array( $this, 'validate_ends' ),
					),
					'qty'   => array(
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'maximum'           => 9999,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
	}

	/**
	 * Only rental products the visitor may see.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function can_read_product( \WP_REST_Request $request ) {
		if ( null === RentalProduct::find_public( (int) $request['id'] ) ) {
			return new \WP_Error( 'rentpilot_invalid_product', __( 'Rental product not found.', 'rentpilot' ), array( 'status' => 404 ) );
		}
		return true;
	}

	/**
	 * Status and free items of each day in a range.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_availability( \WP_REST_Request $request ) {
		$product  = $this->product( $request );
		$settings = RentalSettings::get( $product );
		$rules    = BookingRules::for_product( $product );
		$now      = $this->now();
		$today    = $now->setTimezone( $rules->timezone() )->format( 'Y-m-d' );

		$from = (string) ( $request['from'] ?? $today );
		$to   = (string) ( $request['to'] ?? gmdate( 'Y-m-d', (int) strtotime( $from . ' +' . ( self::DEFAULT_DAYS - 1 ) . ' days' ) ) );

		/**
		 * Filters the longest range of days one availability request may ask for.
		 *
		 * @since 1.0.0
		 *
		 * @param int $days Days. Default 93.
		 */
		$max_span = max( 1, (int) apply_filters( 'rentpilot_availability_max_span', 93 ) );
		$span     = Args::days_in_range( $from, $to );
		if ( 0 === $span || $span > $max_span ) {
			/* translators: %d: maximum number of days. */
			return new \WP_Error( 'rentpilot_invalid_range', sprintf( __( 'Please ask for a range of 1 to %d days.', 'rentpilot' ), $max_span ), array( 'status' => 400 ) );
		}

		$step      = $this->slot_step( $product, $settings );
		$calendar  = new Calendar( $rules );
		$window    = $calendar->window( $settings, $from, $to, $step );
		$intervals = $this->availability->intervals( $product->get_id(), $window[0], $window[1], $now );
		$days      = $calendar->days( $settings, $from, $to, $intervals, $now, $step );

		/**
		 * Filters the availability of a rental product by day, as sent to the booking form.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, array{status: string, free: int}> $days    Days keyed by `Y-m-d`.
		 * @param RentalProduct                                   $product Product.
		 */
		$days = (array) apply_filters( 'rentpilot_availability_days', $days, $product );

		return $this->response(
			array(
				'product_id' => $product->get_id(),
				'mode'       => PeriodFactory::uses_time( $settings ) ? 'time' : 'day',
				'units'      => AvailabilityService::units( $settings ),
				'today'      => $today,
				'days'       => $days,
			)
		);
	}

	/**
	 * Free start times on a day (hourly rentals).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_slots( \WP_REST_Request $request ) {
		$product  = $this->product( $request );
		$settings = RentalSettings::get( $product );
		if ( ! PeriodFactory::uses_time( $settings ) ) {
			return new \WP_Error( 'rentpilot_not_hourly', __( 'This product is not rented by the hour.', 'rentpilot' ), array( 'status' => 400 ) );
		}

		$date      = (string) $request['date'];
		$rules     = BookingRules::for_product( $product );
		$now       = $this->now();
		$step      = $this->slot_step( $product, $settings );
		$calendar  = new Calendar( $rules );
		$window    = $calendar->window( $settings, $date, $date, $step );
		$intervals = $this->availability->intervals( $product->get_id(), $window[0], $window[1], $now );

		/**
		 * Filters the time slots of an hourly rental product on a day.
		 *
		 * @since 1.0.0
		 *
		 * @param list<array{time: string, free: int, can_start: bool}> $slots   Slots.
		 * @param RentalProduct                                         $product Product.
		 * @param string                                                $date    Day, `Y-m-d`.
		 */
		$slots = (array) apply_filters( 'rentpilot_time_slots', $calendar->slots( $settings, $date, $intervals, $now, $step ), $product, $date );

		$schedule = $rules->schedule();
		return $this->response(
			array(
				'date'     => $date,
				'closed'   => $schedule->is_closed( new \DateTimeImmutable( $date, $rules->timezone() ) ),
				'opens'    => $this->clock( $schedule->opens() ),
				'closes'   => $this->clock( $schedule->closes() ),
				'step'     => $step,
				'earliest' => $rules->earliest_start( $settings, $now )->format( 'Y-m-d H:i' ),
				'slots'    => $slots,
			)
		);
	}

	/**
	 * Check and price a rental period.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_quote( \WP_REST_Request $request ) {
		$product  = $this->product( $request );
		$settings = RentalSettings::get( $product );
		$result   = $this->quotes->quote(
			$product->get_id(),
			$settings,
			BookingRules::for_product( $product ),
			(string) $request['start'],
			(string) $request['end'],
			(int) $request['qty'],
			$this->now(),
			0,
			Extras::keys( $request['extras'] )
		);
		if ( self::is_too_long( $result ) ) {
			return self::too_long_error( $result );
		}

		$errors = array();
		foreach ( $result->errors() as $code => $message ) {
			$errors[] = array(
				'code'    => $code,
				'message' => $message,
			);
		}

		$qty     = max( 1, (int) $request['qty'] );
		$summary = new QuoteSummary(
			function ( float $price ) use ( $product ): float {
				return $this->display_price( $product, $price );
			},
			array( $this, 'format_amount' ),
			wc_get_price_decimals()
		);
		$data    = array(
			'bookable' => $result->is_bookable(),
			'errors'   => $errors,
			// Most items that can be rented for the period (required extras included), null when not checked.
			'free'     => $result->free_units(),
			'extras'   => $this->extras_state( $product, $result, $qty, $summary->extra_amounts( $this->quotes->offered_extra_lines( $settings, $result, $qty ), $qty ) ),
		);
		$quote   = $result->quote();
		$period  = $result->period();
		if ( null !== $quote && null !== $period ) {
			$base_unit = (string) $settings['pricing']['base_unit'];
			$billed    = QuoteSummary::billed_units( $quote );
			$rental    = $this->money( $product, $quote->rental(), true );
			$data     += array(
				'rental_time'  => $summary->rental_time( $base_unit, $period->minutes(), $quote->base_units(), $qty, $billed ),
				'lines'        => $summary->lines( $quote, $base_unit, $qty ),
				'duration'     => 'hour' === $base_unit
					? QuoteSummary::length( $base_unit, $period->minutes() )
					: ( array() === $billed ? UnitLabels::count( $base_unit, (int) round( $quote->base_units() ) ) : QuoteSummary::billed_text( $billed ) ),
				'discount'     => $quote->discount(),
				'rental'       => $rental,
				'extras_price' => $this->money( $product, $summary->extras_amount( $quote, $qty ), false ),
				'deposit'      => $this->money( $product, $quote->deposit(), false ),
				'total'        => $this->money( $product, $rental['amount'] + $summary->extras_amount( $quote, $qty ) + $quote->deposit(), false ),
			);
		}

		/**
		 * Filters the price quote sent to the booking form.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed>            $data    Response data.
		 * @param RentalProduct                   $product Product.
		 * @param \RentPilot\Rental\QuoteResult   $result  Checked and priced request.
		 */
		return $this->response( (array) apply_filters( 'rentpilot_quote_response', $data, $product, $result ) );
	}

	/**
	 * Extras of the product and the chosen ones, as sent with a quote: whether each one is chosen,
	 * whether enough of it is free for the period and quantity (null when the period was not
	 * checked) and what it costs with this rental for all items (null when it has no price),
	 * chosen or not (since 1.1.0).
	 *
	 * @param RentalProduct                                          $product Product.
	 * @param \RentPilot\Rental\QuoteResult                          $result  Checked request.
	 * @param int                                                    $qty     Quantity.
	 * @param array<string, array{amount: float, formatted: string}> $amounts Shown amount of each extra, keyed by key.
	 * @return list<array{key: string, selected: bool, available: bool|null, free: int|null, amount: array{amount: float, formatted: string}|null}>
	 */
	private function extras_state( RentalProduct $product, \RentPilot\Rental\QuoteResult $result, int $qty, array $amounts = array() ): array {
		$checked = null !== $result->period() && ! isset( $result->errors()['invalid_period'] );
		$free    = $result->free_extras();
		$state   = array();
		foreach ( Extras::definitions( RentalSettings::get( $product ) ) as $key => $extra ) {
			$stocked = null !== $extra['stock'];
			$state[] = array(
				'key'       => (string) $key,
				'selected'  => in_array( $key, $result->extras(), true ),
				'available' => ! $stocked ? true : ( $checked && isset( $free[ $key ] ) ? $free[ $key ] >= $qty : null ),
				'free'      => $stocked && isset( $free[ $key ] ) ? $free[ $key ] : null,
				'amount'    => $amounts[ $key ] ?? null,
			);
		}
		return $state;
	}

	/**
	 * Rental prices of a few return times from one start, so the booking form can show the
	 * price next to each rental length. Each one is checked like a quote.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_prices( \WP_REST_Request $request ) {
		$product  = $this->product( $request );
		$settings = RentalSettings::get( $product );
		$rules    = BookingRules::for_product( $product );
		$now      = $this->now();
		$start    = (string) $request['start'];
		$qty      = (int) $request['qty'];

		$prices = array();
		foreach ( (array) $request['ends'] as $end ) {
			$result = $this->quotes->quote( $product->get_id(), $settings, $rules, $start, (string) $end, $qty, $now );
			if ( self::is_too_long( $result ) ) {
				return self::too_long_error( $result );
			}
			$quote    = $result->quote();
			$billed   = null === $quote ? array() : QuoteSummary::billed_units( $quote );
			$prices[] = array(
				'end'      => (string) $end,
				'bookable' => $result->is_bookable(),
				'rental'   => null === $quote ? null : $this->money( $product, $quote->rental(), true ),
				'discount' => null === $quote ? 0.0 : $quote->discount(),
				'billed'   => array(
					'units' => $billed,
					'label' => $this->billed_label( $billed ),
				),
			);
		}

		/**
		 * Filters the prices of rental lengths sent to the booking form.
		 *
		 * @since 1.0.0
		 *
		 * @param list<array<string, mixed>> $prices  Prices, in the order asked for: end, bookable, rental
		 *                                         ({amount, formatted} or null), discount (percent, 0 when the
		 *                                         price did not come from a discount) and billed ({units, label}:
		 *                                         the units a date rental is charged as, such as 1 month and 1 week).
		 * @param RentalProduct             $product Product.
		 * @param string                    $start   Start: `Y-m-d H:i` for hourly rentals, `Y-m-d` for date rentals.
		 */
		$prices = (array) apply_filters( 'rentpilot_length_prices', $prices, $product, $start );

		return $this->response( array( 'prices' => $prices ) );
	}

	/**
	 * Whether a request was refused before any check because its period is far longer than the
	 * product could ever be rented for (see BookingRules::input_max_minutes()).
	 *
	 * @param \RentPilot\Rental\QuoteResult $result Checked request.
	 * @return bool
	 */
	private static function is_too_long( \RentPilot\Rental\QuoteResult $result ): bool {
		return null === $result->period() && isset( $result->errors()['too_long'] );
	}

	/**
	 * Error response for a period refused as too long.
	 *
	 * @param \RentPilot\Rental\QuoteResult $result Checked request.
	 * @return \WP_Error
	 */
	private static function too_long_error( \RentPilot\Rental\QuoteResult $result ): \WP_Error {
		return new \WP_Error( 'rentpilot_period_too_long', (string) $result->errors()['too_long'], array( 'status' => 400 ) );
	}

	/**
	 * Billed units as text, such as "1 month and 1 week"; empty when there are none.
	 *
	 * @param list<array{unit: string, count: int}> $units Billed units.
	 * @return string
	 */
	private function billed_label( array $units ): string {
		return QuoteSummary::billed_text( $units );
	}

	/**
	 * Return times of a prices request, as plain strings.
	 *
	 * @param mixed $value Value.
	 * @return string[]
	 */
	public function sanitize_ends( $value ): array {
		return array_map( 'sanitize_text_field', array_map( 'strval', (array) $value ) );
	}

	/**
	 * Whether every return time of a prices request is a date and time.
	 *
	 * @param mixed            $value   Value.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Parameter name.
	 * @return true|\WP_Error
	 */
	public function validate_ends( $value, $request, $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $valid ) {
			return $valid;
		}
		foreach ( (array) $value as $end ) {
			if ( ! is_string( $end ) || ! Args::is_date_or_datetime( $end ) ) {
				return new \WP_Error( 'rest_invalid_param', __( 'Please send valid return times.', 'rentpilot' ), array( 'status' => 400 ) );
			}
		}
		return true;
	}

	/**
	 * The product of a request; the permission callback already checked it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return RentalProduct
	 * @throws \LogicException When called for a request the permission callback should have refused.
	 */
	private function product( \WP_REST_Request $request ): RentalProduct {
		$product = RentalProduct::find_public( (int) $request['id'] );
		if ( null === $product ) {
			throw new \LogicException( 'The permission callback lets only rental products through.' );
		}
		return $product;
	}

	/**
	 * Length of a time slot in minutes.
	 *
	 * @param RentalProduct        $product  Product.
	 * @param array<string, mixed> $settings Rental settings.
	 * @return int
	 */
	private function slot_step( RentalProduct $product, array $settings ): int {
		/**
		 * Filters the length, in minutes, of the start-time steps of an hourly rental.
		 *
		 * @since 1.0.0
		 *
		 * @param int           $minutes Minutes. Default: the product's "Pickup times every" setting.
		 * @param RentalProduct $product Product.
		 */
		return min( 1440, max( 5, (int) apply_filters( 'rentpilot_time_slot_step', (int) ( $settings['rules']['pickup_step'] ?? 30 ), $product ) ) );
	}

	/**
	 * Price as shown in the shop (with or without tax, as set in WooCommerce).
	 *
	 * @param RentalProduct $product Product.
	 * @param float         $amount  Price.
	 * @return float
	 */
	private function display_price( RentalProduct $product, float $amount ): float {
		return (float) wc_get_price_to_display( $product, array( 'price' => $amount ) );
	}

	/**
	 * An amount and its formatted text. The amount is rounded to the store's price decimals, as
	 * shown, so sums such as the total carry no float noise (713.58, not 713.5799999999999).
	 *
	 * @param RentalProduct $product Product.
	 * @param float         $amount  Amount.
	 * @param bool          $taxable Whether shop tax display applies.
	 * @return array{amount: float, formatted: string}
	 */
	private function money( RentalProduct $product, float $amount, bool $taxable ): array {
		$amount = $taxable ? $this->display_price( $product, $amount ) : $amount;
		$amount = round( round( $amount, 8 ), wc_get_price_decimals() );
		return array(
			'amount'    => $amount,
			'formatted' => $this->format_amount( $amount ),
		);
	}

	/**
	 * An amount as plain text in the store currency, such as "£12" or "-£1".
	 *
	 * @param float $amount   Amount.
	 * @param int   $decimals Decimals to show; below 0 for the store's.
	 * @return string
	 */
	public function format_amount( float $amount, int $decimals = -1 ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, $decimals >= 0 ? array( 'decimals' => $decimals ) : array() ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * `H:i` of minutes after midnight; 1440 is `24:00`.
	 *
	 * @param int $minutes Minutes.
	 * @return string
	 */
	private function clock( int $minutes ): string {
		return sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
	}

	/**
	 * A response that browsers and proxies must not cache: availability changes all the time.
	 *
	 * @param array<string, mixed> $data Data.
	 * @return \WP_REST_Response
	 */
	private function response( array $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-cache, must-revalidate, max-age=0' );
		return $response;
	}

	/**
	 * Current time, UTC.
	 *
	 * @return \DateTimeImmutable
	 */
	private function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}
}
