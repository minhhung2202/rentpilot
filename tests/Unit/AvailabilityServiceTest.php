<?php
/**
 * Rental availability.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;
use RentPilot\Rental\PeriodFactory;
use RentPilot\Rental\RentalPeriod;

/**
 * Tests for AvailabilityService.
 */
final class AvailabilityServiceTest extends TestCase {

	/**
	 * A UTC period between two times.
	 *
	 * @param string $start `Y-m-d H:i`.
	 * @param string $end   `Y-m-d H:i`.
	 * @return RentalPeriod
	 */
	private function period( string $start, string $end ): RentalPeriod {
		return ( new PeriodFactory( new \DateTimeZone( 'UTC' ) ) )->from_times( $start, $end );
	}

	/**
	 * A stored booking.
	 *
	 * @param string $start          Start.
	 * @param string $end            End.
	 * @param int    $qty            Quantity.
	 * @param int    $buffer_minutes Buffer.
	 * @return Booking
	 */
	private function booking( string $start, string $end, int $qty = 1, int $buffer_minutes = 0 ): Booking {
		return Booking::create( 75, $this->period( $start, $end ), $buffer_minutes, $qty );
	}

	/**
	 * Service over an in-memory list of bookings, filtered like the SQL query.
	 *
	 * @param Booking[] $bookings Bookings.
	 * @return AvailabilityService
	 */
	private function service( array $bookings ): AvailabilityService {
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

		return new AvailabilityService( $repository );
	}

	/**
	 * Settings with a number of units and a buffer in hours.
	 *
	 * @param int $units        Units.
	 * @param int $buffer_hours Buffer.
	 * @return array<string, mixed>
	 */
	private function settings( int $units, int $buffer_hours = 0 ): array {
		$settings                    = RentalSettings::defaults();
		$settings['units']           = $units;
		$settings['rules']['buffer'] = array(
			'value' => $buffer_hours,
			'unit'  => 'hour',
		);
		return $settings;
	}

	/**
	 * Peak usage counts only bookings that are in use at the same moment.
	 */
	public function test_peak_usage(): void {
		$intervals = array(
			array(
				'start' => 0,
				'end'   => 10,
				'qty'   => 2,
			),
			array(
				'start' => 10,
				'end'   => 20,
				'qty'   => 2,
			),
			array(
				'start' => 5,
				'end'   => 15,
				'qty'   => 1,
			),
		);

		$this->assertSame( 3, AvailabilityService::peak_usage( $intervals, 0, 20 ) );
		$this->assertSame( 2, AvailabilityService::peak_usage( $intervals, 0, 5 ) );
		$this->assertSame( 0, AvailabilityService::peak_usage( $intervals, 20, 30 ) );
		$this->assertSame( 0, AvailabilityService::peak_usage( array(), 0, 30 ) );
	}

	/**
	 * Overlapping bookings add up; separate ones do not.
	 */
	public function test_quantity_against_units(): void {
		$request = $this->period( '2026-12-10 08:00', '2026-12-10 18:00' );

		$overlapping = $this->service(
			array(
				$this->booking( '2026-12-10 09:00', '2026-12-10 12:00', 1 ),
				$this->booking( '2026-12-10 10:00', '2026-12-10 14:00', 2 ),
			)
		);
		$this->assertSame( 0, $overlapping->available_units( 75, $this->settings( 3 ), $request ) );
		$this->assertFalse( $overlapping->is_available( 75, $this->settings( 3 ), $request ) );

		$separate = $this->service(
			array(
				$this->booking( '2026-12-10 08:00', '2026-12-10 12:00', 2 ),
				$this->booking( '2026-12-10 12:00', '2026-12-10 18:00', 2 ),
			)
		);
		$this->assertSame( 1, $separate->available_units( 75, $this->settings( 3 ), $request ) );
		$this->assertTrue( $separate->is_available( 75, $this->settings( 3 ), $request ) );
		$this->assertFalse( $separate->is_available( 75, $this->settings( 3 ), $request, 2 ) );
	}

	/**
	 * Back-to-back rentals without buffer do not clash.
	 */
	public function test_back_to_back_without_buffer(): void {
		$service = $this->service( array( $this->booking( '2026-12-10 08:00', '2026-12-10 12:00' ) ) );
		$this->assertSame( 1, $service->available_units( 75, $this->settings( 1 ), $this->period( '2026-12-10 12:00', '2026-12-10 14:00' ) ) );
	}

	/**
	 * An existing booking's buffer blocks the time after it.
	 */
	public function test_existing_buffer_blocks(): void {
		$service  = $this->service( array( $this->booking( '2026-12-10 08:00', '2026-12-10 12:00', 1, 120 ) ) );
		$settings = $this->settings( 1, 2 );

		$this->assertSame( 0, $service->available_units( 75, $settings, $this->period( '2026-12-10 13:00', '2026-12-10 15:00' ) ) );
		$this->assertSame( 1, $service->available_units( 75, $settings, $this->period( '2026-12-10 14:00', '2026-12-10 16:00' ) ) );
	}

	/**
	 * The request's own buffer must not run into the next booking.
	 */
	public function test_request_buffer_blocks(): void {
		$service = $this->service( array( $this->booking( '2026-12-10 13:00', '2026-12-10 15:00' ) ) );

		$this->assertSame( 0, $service->available_units( 75, $this->settings( 1, 2 ), $this->period( '2026-12-10 08:00', '2026-12-10 12:00' ) ) );
		$this->assertSame( 1, $service->available_units( 75, $this->settings( 1, 1 ), $this->period( '2026-12-10 08:00', '2026-12-10 12:00' ) ) );
	}

	/**
	 * Blocking statuses: returned and completed rentals block during their buffer only.
	 */
	public function test_blocking_statuses(): void {
		$statuses = Booking::blocking_statuses();
		$this->assertContains( Booking::STATUS_HOLD, $statuses );
		$this->assertContains( Booking::STATUS_PICKED_UP, $statuses );
		$this->assertNotContains( Booking::STATUS_CANCELLED, $statuses );
		$this->assertContains( Booking::STATUS_RETURNED, $statuses );
		$this->assertContains( Booking::STATUS_COMPLETED, $statuses );
	}
}
