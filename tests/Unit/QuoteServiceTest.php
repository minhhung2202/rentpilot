<?php
/**
 * Checking and pricing a requested rental.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\PeriodFactory;
use RentPilot\Rental\PriceCalculator;
use RentPilot\Rental\QuoteResult;
use RentPilot\Rental\QuoteService;
use RentPilot\Rental\StoreSchedule;

/**
 * Tests for QuoteService.
 */
final class QuoteServiceTest extends TestCase {

	const TIMEZONE = 'Asia/Ho_Chi_Minh';

	/**
	 * Daily settings at 10 a day.
	 *
	 * @param int    $units Units.
	 * @param string $rate  Day rate.
	 * @return array<string, mixed>
	 */
	private function settings( int $units = 1, string $rate = '10' ): array {
		$settings                            = RentalSettings::defaults();
		$settings['units']                   = $units;
		$settings['pricing']['rates']['day'] = $rate;
		return $settings;
	}

	/**
	 * Quote a request against existing bookings.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $start    Start.
	 * @param string               $end      End.
	 * @param int                  $qty      Quantity.
	 * @param Booking[]            $bookings Existing bookings.
	 * @return QuoteResult
	 */
	private function quote( array $settings, string $start, string $end, int $qty = 1, array $bookings = array() ): QuoteResult {
		$timezone   = new \DateTimeZone( self::TIMEZONE );
		$repository = new class( $bookings ) extends BookingRepository {

			/**
			 * Bookings.
			 *
			 * @var Booking[]
			 */
			private $bookings;

			/**
			 * Create the fake.
			 *
			 * @param Booking[] $bookings Bookings.
			 */
			public function __construct( array $bookings ) {
				$this->bookings = $bookings;
			}

			/**
			 * Overlapping bookings.
			 *
			 * @param int                $product_id Product ID.
			 * @param \DateTimeImmutable $from       Window start.
			 * @param \DateTimeImmutable $to         Window end.
			 * @param \DateTimeImmutable $now        Now.
			 * @param int                $exclude_id Excluded ID.
			 * @return Booking[]
			 */
			public function find_blocking( int $product_id, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now, int $exclude_id = 0 ): array {
				unset( $product_id, $now, $exclude_id );
				return array_values(
					array_filter(
						$this->bookings,
						static function ( Booking $booking ) use ( $from, $to ): bool {
							return $booking->start < $to && $booking->blocked_until > $from;
						}
					)
				);
			}
		};

		$service = new QuoteService( new AvailabilityService( $repository ), new PriceCalculator( 2 ), new PeriodFactory( $timezone ) );
		$rules   = new BookingRules( new StoreSchedule(), $timezone, 365 );

		return $service->quote( 75, $settings, $rules, $start, $end, $qty, new \DateTimeImmutable( '2026-12-01 10:00', $timezone ) );
	}

	/**
	 * A booking of some items for some days.
	 *
	 * @param string $first First day.
	 * @param string $last  Last day.
	 * @param int    $qty   Quantity.
	 * @return Booking
	 */
	private function booking( string $first, string $last, int $qty ): Booking {
		$period = ( new PeriodFactory( new \DateTimeZone( self::TIMEZONE ) ) )->from_dates( $first, $last );
		return Booking::create( 75, $period, 0, $qty );
	}

	/**
	 * A free, valid request is priced.
	 */
	public function test_bookable_quote(): void {
		$result = $this->quote( $this->settings( 2 ), '2026-12-05', '2026-12-07', 2 );

		$this->assertTrue( $result->is_bookable() );
		$this->assertSame( array(), $result->errors() );
		$this->assertNotNull( $result->quote() );
		$this->assertSame( 60.0, $result->quote()->rental() );
		$this->assertSame( 3.0, $result->quote()->base_units() );
	}

	/**
	 * Input that is not a period.
	 */
	public function test_invalid_period(): void {
		$result = $this->quote( $this->settings(), '2026-12-07', '2026-12-05' );

		$this->assertFalse( $result->is_bookable() );
		$this->assertSame( array( 'invalid_period' ), array_keys( $result->errors() ) );
		$this->assertNull( $result->period() );
	}

	/**
	 * Rule problems are reported and the period is not priced.
	 */
	public function test_rule_errors_are_not_priced(): void {
		$result = $this->quote( $this->settings(), '2026-11-30', '2026-12-01' );

		$this->assertSame( array( 'too_soon' ), array_keys( $result->errors() ) );
		$this->assertNotNull( $result->period() );
		$this->assertNull( $result->quote() );
	}

	/**
	 * A period longer than the maximum rental is refused by the rules and not priced.
	 */
	public function test_too_long_is_not_priced(): void {
		$settings                          = $this->settings();
		$settings['rules']['max_duration'] = array(
			'value' => 7,
			'unit'  => 'day',
		);
		$result                            = $this->quote( $settings, '2026-12-05', '2026-12-20' );

		$this->assertSame( array( 'too_long' ), array_keys( $result->errors() ) );
		$this->assertNull( $result->quote() );
	}

	/**
	 * An absurd end date is refused before the period is checked or priced, quickly.
	 */
	public function test_absurd_end_is_refused_early(): void {
		$started = microtime( true );
		$result  = $this->quote( $this->settings(), '2026-12-19', '9999-12-30' );

		$this->assertSame( array( 'too_long' ), array_keys( $result->errors() ) );
		$this->assertNull( $result->period() );
		$this->assertNull( $result->quote() );
		$this->assertLessThan( 1.0, microtime( true ) - $started );
	}

	/**
	 * The input limit is the booking window plus the longest rental, never more than five years.
	 */
	public function test_input_limit(): void {
		$rules = new BookingRules( new StoreSchedule(), new \DateTimeZone( self::TIMEZONE ), 365 );

		$this->assertSame( ( 366 + 365 ) * 1440, $rules->input_max_minutes( $this->settings() ) );
		$long = new BookingRules( new StoreSchedule(), new \DateTimeZone( self::TIMEZONE ), 5000 );
		$this->assertSame( PeriodFactory::MAX_DAYS * 1440, $long->input_max_minutes( $this->settings() ) );
	}

	/**
	 * Too few free items: how many are left, or none.
	 */
	public function test_unavailable(): void {
		$partly = $this->quote( $this->settings( 2 ), '2026-12-05', '2026-12-06', 2, array( $this->booking( '2026-12-06', '2026-12-08', 1 ) ) );
		$fully  = $this->quote( $this->settings( 2 ), '2026-12-05', '2026-12-06', 1, array( $this->booking( '2026-12-06', '2026-12-08', 2 ) ) );

		$this->assertSame( array( 'unavailable' => 'Only 1 item is available for the chosen period.' ), $partly->errors() );
		$this->assertSame( array( 'unavailable' => 'This item is not available for the chosen period.' ), $fully->errors() );
	}

	/**
	 * More than the product has.
	 */
	public function test_quantity_above_units(): void {
		$result = $this->quote( $this->settings( 2 ), '2026-12-05', '2026-12-06', 5 );
		$this->assertSame( array( 'unavailable' => 'Only 2 items are available for the chosen period.' ), $result->errors() );
	}

	/**
	 * No base price.
	 */
	public function test_no_price(): void {
		$result = $this->quote( $this->settings( 1, '' ), '2026-12-05', '2026-12-06' );

		$this->assertSame( array( 'no_price' ), array_keys( $result->errors() ) );
		$this->assertFalse( $result->is_bookable() );
	}
}
