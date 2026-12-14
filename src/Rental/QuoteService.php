<?php
/**
 * Checks and prices a requested rental.
 *
 * @package RentPilot
 */

namespace RentPilot\Rental;

defined( 'ABSPATH' ) || exit;

/**
 * Turns customer input (start, end, quantity, extras) into a checked, priced rental:
 * a valid period, the booking rules, free items and extras, then the price.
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
	 * @param string[]             $extras     Requested extra keys; required extras are always added (since 1.1.0).
	 * @return QuoteResult
	 */
	public function quote( int $product_id, array $settings, BookingRules $rules, string $start, string $end, int $qty, \DateTimeImmutable $now, int $exclude_id = 0, array $extras = array() ): QuoteResult {
		$extras = Extras::selection( $settings, $extras );
		try {
			$period = $this->periods->from_input( $settings, $start, $end, $rules->input_max_minutes( $settings ) );
		} catch ( PeriodTooLongException $e ) {
			return new QuoteResult( null, null, array( 'too_long' => BookingRules::too_long_message() ), $extras );
		} catch ( \InvalidArgumentException $e ) {
			return new QuoteResult( null, null, array( 'invalid_period' => __( 'Please choose a valid rental period.', 'rentpilot' ) ), $extras );
		}

		$errors   = $rules->check( $settings, $period, $now );
		$free     = array();
		$capacity = null;

		if ( array() !== $errors ) {
			// A period the rules refuse is not priced: the booking form only shows the price of a
			// period that can be booked, and pricing a very long period is costly.
			return new QuoteResult( $period, null, $errors, $extras );
		}

		if ( $qty < 1 ) {
			$errors['invalid_quantity'] = __( 'Please choose a quantity of at least 1.', 'rentpilot' );
		} else {
			// Only look up bookings for a period the rules allow.
			$units = $this->free_units( $product_id, $settings, $period, $now, $exclude_id );
			if ( $units < $qty ) {
				$errors['unavailable'] = self::unavailable_message( $units );
			}
			$free     = $this->free_extras( $product_id, $settings, $period, $now, $exclude_id );
			$errors  += self::extras_errors( $settings, $extras, $free, $qty );
			$capacity = self::capacity_of( $units, Extras::required_stocks( $settings ), $free );
		}

		$quote = $this->prices->quote( $settings, $period->minutes(), max( 1, $qty ), $period, $extras );
		if ( null === $quote ) {
			$errors['no_price'] = __( 'This item has no rental price yet.', 'rentpilot' );
		}

		return new QuoteResult( $period, $quote, $errors, $extras, $free, $capacity );
	}

	/**
	 * What each extra the product offers would cost with a priced rental, chosen or not, for
	 * one item (see PriceCalculator::offered_extra_lines()). Empty when the rental has no price.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @param QuoteResult          $result   Checked and priced rental.
	 * @param int                  $qty      Quantity.
	 * @return list<array{key: string, label: string, amount: float, rate?: float, meta?: array<string, scalar>}>
	 */
	public function offered_extra_lines( array $settings, QuoteResult $result, int $qty ): array {
		$quote  = $result->quote();
		$period = $result->period();
		if ( null === $quote || null === $period ) {
			return array();
		}
		$qty = max( 1, $qty );
		return $this->prices->offered_extra_lines( $settings, $period->minutes(), $qty, $period, $quote->rental() / $qty );
	}

	/**
	 * How many of each extra with a stock are free for a period.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $settings   Rental settings.
	 * @param RentalPeriod         $period     Period.
	 * @param \DateTimeImmutable   $now        Current time.
	 * @param int                  $exclude_id Booking to leave out, 0 for none.
	 * @param list<string>|null    $keys       Only these extras; null for every extra.
	 * @return array<string, int> Free count, keyed by extra key.
	 */
	public function free_extras( int $product_id, array $settings, RentalPeriod $period, \DateTimeImmutable $now, int $exclude_id = 0, ?array $keys = null ): array {
		return $this->availability->free_extras( $product_id, $settings, $period, Extras::stocks( $settings, $keys ), $now, $exclude_id );
	}

	/**
	 * Whether the extras of a rental are free for a period and quantity.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $settings   Rental settings.
	 * @param RentalPeriod         $period     Period.
	 * @param string[]             $extras     Extra keys of the rental.
	 * @param int                  $qty        Quantity.
	 * @param \DateTimeImmutable   $now        Current time.
	 * @param int                  $exclude_id Booking to leave out, 0 for none.
	 * @return bool
	 */
	public function extras_free( int $product_id, array $settings, RentalPeriod $period, array $extras, int $qty, \DateTimeImmutable $now, int $exclude_id = 0 ): bool {
		if ( array() === $extras ) {
			return true;
		}
		$free = $this->free_extras( $product_id, $settings, $period, $now, $exclude_id, $extras );
		return array() === self::extras_errors( $settings, $extras, $free, $qty );
	}

	/**
	 * Problems with the extras of a rental: one per chosen extra that is not free enough.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @param string[]             $extras   Extra keys of the rental.
	 * @param array<string, int>   $free     Free count of each extra with a stock.
	 * @param int                  $qty      Quantity (one extra per item).
	 * @return array<string, string> Messages, keyed by `extra_unavailable:{key}`.
	 */
	public static function extras_errors( array $settings, array $extras, array $free, int $qty ): array {
		$errors      = array();
		$definitions = Extras::definitions( $settings );
		foreach ( $extras as $key ) {
			if ( isset( $free[ $key ], $definitions[ $key ] ) && $free[ $key ] < $qty ) {
				$errors[ 'extra_unavailable:' . $key ] = Extras::unavailable_message( (string) $definitions[ $key ]['label'], $free[ $key ] );
			}
		}
		return $errors;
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
	 * Most items that can be rented for a period: the free items, and no more than the free
	 * stock of each required extra that has one, as every item is rented with one of each.
	 * Optional extras do not count: the customer can leave them out.
	 *
	 * @since 1.1.0
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $settings   Rental settings.
	 * @param RentalPeriod         $period     Period.
	 * @param \DateTimeImmutable   $now        Current time.
	 * @param int                  $exclude_id Booking to leave out, 0 for none.
	 * @return int
	 */
	public function free_capacity( int $product_id, array $settings, RentalPeriod $period, \DateTimeImmutable $now, int $exclude_id = 0 ): int {
		$units    = $this->free_units( $product_id, $settings, $period, $now, $exclude_id );
		$required = Extras::required_stocks( $settings );
		if ( 0 === $units || array() === $required ) {
			return $units;
		}
		return self::capacity_of( $units, $required, $this->free_extras( $product_id, $settings, $period, $now, $exclude_id, array_keys( $required ) ) );
	}

	/**
	 * Free items, lowered to the free count of each required extra with a stock.
	 *
	 * @param int                $units    Free items.
	 * @param array<string, int> $required Stock of the required extras that have one.
	 * @param array<string, int> $free     Free count of extras, keyed by extra key.
	 * @return int
	 */
	private static function capacity_of( int $units, array $required, array $free ): int {
		foreach ( array_keys( $required ) as $key ) {
			if ( isset( $free[ $key ] ) ) {
				$units = min( $units, $free[ $key ] );
			}
		}
		return max( 0, $units );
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
