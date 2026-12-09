<?php
/**
 * Internal order item meta is kept out of formatted meta.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Order\OrderBookings;

/**
 * Tests for OrderBookings::remove_internal_meta() and hidden_meta().
 */
final class OrderItemMetaTest extends TestCase {

	/**
	 * Order integration without its services (the methods under test do not use them).
	 *
	 * @return OrderBookings
	 */
	private function bookings(): OrderBookings {
		return ( new \ReflectionClass( OrderBookings::class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * Build a formatted meta row like WooCommerce does.
	 *
	 * @param string $key Meta key.
	 * @return object
	 */
	private function row( string $key ): object {
		return (object) array(
			'key'           => $key,
			'value'         => '1',
			'display_key'   => $key,
			'display_value' => '<p>1</p>',
		);
	}

	/**
	 * Every `_rentpilot_*` row is removed; readable rows and other plugins' meta stay, keys intact.
	 */
	public function test_removes_only_internal_rows(): void {
		$meta = array(
			11                   => $this->row( '_rentpilot_deposit' ),
			12                   => $this->row( '_rentpilot_missed_pickup_noted' ),
			13                   => $this->row( '_rentpilot_late_fee_total' ),
			14                   => $this->row( 'Color' ),
			15                   => $this->row( '_other_plugin_key' ),
			16                   => $this->row( 'rentpilot_note' ),
			'rentpilot_period_0' => $this->row( 'rentpilot_period_0' ),
			'rentpilot_period_1' => $this->row( 'rentpilot_period_1' ),
			'rentpilot_status'   => $this->row( 'rentpilot_status' ),
		);

		$result = $this->bookings()->remove_internal_meta( $meta );

		$this->assertSame( array( 14, 15, 16, 'rentpilot_period_0', 'rentpilot_period_1', 'rentpilot_status' ), array_keys( $result ) );
	}

	/**
	 * Unexpected input is passed through untouched.
	 */
	public function test_ignores_unexpected_input(): void {
		$bookings = $this->bookings();
		$this->assertSame( array(), $bookings->remove_internal_meta( array() ) );
		$this->assertSame( 'x', $bookings->remove_internal_meta( 'x' ) );
		$this->assertSame( array( 'a' => 'b' ), $bookings->remove_internal_meta( array( 'a' => 'b' ) ) );
	}

	/**
	 * The legacy deposit key stays in the hidden list, next to the keys already there.
	 */
	public function test_hidden_meta_has_legacy_deposit(): void {
		$keys = $this->bookings()->hidden_meta( array( '_reduced_stock' ) );
		$this->assertContains( '_reduced_stock', $keys );
		$this->assertContains( '_rentpilot_deposit', $keys );
		$this->assertContains( '_rentpilot_booking_id', $keys );
	}
}
