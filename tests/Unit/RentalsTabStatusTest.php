<?php
/**
 * Rental status shown to the customer.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Account\RentalsTab;
use RentPilot\Rental\Booking;
use RentPilot\Rental\RentalPeriod;

require_once dirname( __DIR__ ) . '/Support/wc-stubs.php';

/**
 * Tests for RentalsTab::status_label().
 */
final class RentalsTabStatusTest extends TestCase {

	/**
	 * A picked-up booking ending at a time relative to now.
	 *
	 * @param string $end End, relative to now.
	 * @return Booking
	 */
	private function picked_up( string $end ): Booking {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = new \DateTimeImmutable( '-3 days', $utc );
		return Booking::create( 5, new RentalPeriod( $start, new \DateTimeImmutable( $end, $utc ), 60 ), 0, 1, Booking::STATUS_PICKED_UP );
	}

	/**
	 * Items still out after the rental end are overdue, before any overdue check stored it.
	 */
	public function test_late_rental_is_overdue(): void {
		$order = new \WC_Order();
		$this->assertSame( 'Overdue', RentalsTab::status_label( $this->picked_up( '-1 day' ), $order ) );
		$this->assertSame( 'With you', RentalsTab::status_label( $this->picked_up( '+1 day' ), $order ) );
	}
}
