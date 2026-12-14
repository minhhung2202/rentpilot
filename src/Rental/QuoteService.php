<?php
/**
 * Checks and prices a requested rental.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Turns customer input (start, end, quantity) into a checked, priced rental:
 * a valid period, the booking rules, free items, then the price.
 */
final class QuoteService {

	/**
	 * Availability.
	 *
	 * @var AvailabilityService
	 */
	private $availability;

	/**
	 * Prices.
	 *
	 * @var PriceCalculator
	 */
	private $prices;

	/**
	 * Periods from input.
	 *
	 * @var PeriodFactory
	 */
	private $periods;

	/**
	 * Create the service.
	 *
	 * @param AvailabilityService $availability Availability.
	 * @param PriceCalculator     $prices       Prices.
	 * @param PeriodFactory       $periods      Periods from input.
	 */
	public function __construct( AvailabilityService $availability, PriceCalculator $prices, PeriodFactory $periods ) {
		$this->availability = $availability;
		$this->prices       = $prices;
		$this->periods      = $periods;
	}

	/**
	 * Check and price a rental.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $settings   Rental settings.
	 * @param BookingRules         $rules      Booking rules of the product.
	 * @param string               $start      Start, `Y-m-d H:i` for hourly rentals, otherwise `Y-m-d`.
	 * @param string               $end        End (hourly) or return date, same format.
	 * @param int                  $qty        Quantity.
	 * @param \DateTimeImmutable   $now        Current time.
	 * @param int                  $exclude_id Booking to leave out of availability (the cart line's own hold), 0 for none.
	 * @return QuoteResult
	 */
	public function quote( int $product_id, array $settings, BookingRules $rules, string $start, string $end, int $qty, \DateTimeImmutable $now, int $exclude_id = 0 ): QuoteResult {
		try {
			$period = $this->periods->from_input( $settings, $start, $end, $rules->input_max_minutes( $settings ) );
		} catch ( PeriodTooLongException $e ) {
			return new QuoteResult( null, null, array( 'too_long' => BookingRules::too_long_message() ) );
		} catch ( \InvalidArgumentException $e ) {
			return new QuoteResult( null, null, array( 'invalid_period' => __( 'Please choose a valid rental period.', 'rentpilot' ) ) );
		}

		$errors = $rules->check( $settings, $period, $now );

		if ( array() !== $errors ) {
			// A period the rules refuse is not priced: the booking form only shows the price of a
			// period that can be booked, and pricing a very long period is costly.
			return new QuoteResult( $period, null, $errors );
		}

		if ( $qty < 1 ) {
			$errors['invalid_quantity'] = __( 'Please choose a quantity of at least 1.', 'rentpilot' );
		} else {
			// Only look up bookings for a period the rules allow.
			$free = $this->free_units( $product_id, $settings, $period, $now, $exclude_id );
			if ( $free < $qty ) {
				$errors['unavailable'] = self::unavailable_message( $free );
			}
		}

		$quote = $this->prices->quote( $settings, $period->minutes(), max( 1, $qty ) );
		if ( null === $quote ) {
			$errors['no_price'] = __( 'This item has no rental price yet.', 'rentpilot' );
		}

		return new QuoteResult( $period, $quote, $errors );
	}

	/**
	 * Items free for a period, never more than the product has.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $settings   Rental settings.
	 * @param RentalPeriod         $period     Period.
	 * @param \DateTimeImmutable   $now        Current time.
	 * @param int                  $exclude_id Booking to leave out, 0 for none.
	 * @return int
	 */
	public function free_units( int $product_id, array $settings, RentalPeriod $period, \DateTimeImmutable $now, int $exclude_id = 0 ): int {
		return min( AvailabilityService::units( $settings ), $this->availability->available_units( $product_id, $settings, $period, $now, $exclude_id ) );
	}

	/**
	 * Message for a request that asks for more items than are free.
	 *
	 * @param int $free Items still free.
	 * @return string
	 */
	public static function unavailable_message( int $free ): string {
		return 0 === $free
			? __( 'This item is not available for the chosen period.', 'rentpilot' )
			/* translators: %d: number of items still free for the chosen period. */
			: sprintf( _n( 'Only %d item is available for the chosen period.', 'Only %d items are available for the chosen period.', $free, 'rentpilot' ), $free );
	}
}
