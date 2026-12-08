<?php
/**
 * Booking rows for the admin screens.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Order\MissedPickups;
use RentPilot\Order\OrderBookings;
use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Turns bookings into rows for the Rentals list and calendar: product, order, customer, times
 * in the store timezone and flags. The orders of a page are loaded with one query (HPOS-safe);
 * bookings of a deleted order still get a row.
 */
final class BookingRows {

	/**
	 * Availability, for the over-booking flag.
	 *
	 * @var AvailabilityService
	 */
	private $availability;

	/**
	 * Create the builder.
	 *
	 * @param AvailabilityService $availability Availability.
	 */
	public function __construct( AvailabilityService $availability ) {
		$this->availability = $availability;
	}

	/**
	 * Rows of bookings.
	 *
	 * @param Booking[]          $bookings       Bookings.
	 * @param \DateTimeImmutable $now            Current time.
	 * @param int[]              $late_products  Products with an item still out after its time, for the over-booking flag.
	 * @return list<array<string, mixed>>
	 */
	public function rows( array $bookings, \DateTimeImmutable $now, array $late_products = array() ): array {
		$orders   = $this->orders( $bookings );
		$products = array();
		$rows     = array();

		foreach ( $bookings as $booking ) {
			if ( ! array_key_exists( $booking->product_id, $products ) ) {
				$products[ $booking->product_id ] = wc_get_product( $booking->product_id );
			}
			$product = $products[ $booking->product_id ];
			$order   = $orders[ $booking->order_id ] ?? null;
			$item    = null === $order ? null : $order->get_item( $booking->order_item_id );

			$conflict = Booking::STATUS_RESERVED === $booking->status
				&& in_array( $booking->product_id, $late_products, true )
				&& $product instanceof RentalProduct
				&& $this->availability->is_overbooked( $booking, RentalSettings::get( $product ), $now );

			$uses_time = $item instanceof \WC_Order_Item_Product ? 'yes' === $item->get_meta( OrderBookings::META_USES_TIME ) : true;
			// A rental booked by the day ends at the next local midnight; show its last day, as the order does.
			$end = $uses_time ? $booking->end : $booking->end->setTimezone( wp_timezone() )->modify( '-1 day' );

			$row = array(
				'id'           => $booking->id,
				'status'       => $booking->status,
				'missed'       => MissedPickups::is_reported( $booking, $order, $now ),
				'qty'          => $booking->qty,
				'product_id'   => $booking->product_id,
				'product'      => $this->product_name( $product, $item ),
				'order_id'     => $booking->order_id,
				'order_number' => null === $order ? '' : (string) $order->get_order_number(),
				'order_url'    => null === $order ? '' : $order->get_edit_order_url(),
				'customer'     => null === $order ? '' : self::customer( $order ),
				'start'        => self::iso( $booking->start ),
				'end'          => self::iso( $end ),
				'blocks_until' => PHP_INT_MAX === $booking->blocks_until( $now ) ? null : self::iso( $booking->blocked_until ),
				'uses_time'    => $uses_time,
				'picked_up'    => null === $booking->picked_up ? null : self::iso( $booking->picked_up ),
				'returned'     => null === $booking->returned ? null : self::iso( $booking->returned ),
				'conflict'     => $conflict,
			);

			/**
			 * Filters a booking row of the Rentals admin list and calendar.
			 *
			 * @since 0.1.0
			 *
			 * @param array<string, mixed> $row     Row.
			 * @param Booking              $booking Booking.
			 * @param \WC_Order|null       $order   Order, null when it was deleted.
			 */
			$rows[] = (array) apply_filters( 'rentpilot_admin_booking_row', $row, $booking, $order );
		}
		return $rows;
	}

	/**
	 * The orders of some bookings, by ID, in one query.
	 *
	 * @param Booking[] $bookings Bookings.
	 * @return array<int, \WC_Order>
	 */
	private function orders( array $bookings ): array {
		$ids = array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( Booking $booking ): int {
							return $booking->order_id;
						},
						$bookings
					)
				)
			)
		);
		if ( array() === $ids ) {
			return array();
		}

		$orders = wc_get_orders(
			array(
				'post__in' => $ids,
				'limit'    => -1,
				'type'     => 'shop_order',
				'status'   => array_keys( wc_get_order_statuses() ),
			)
		);
		$by_id  = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			$by_id[ $order->get_id() ] = $order;
		}
		return $by_id;
	}

	/**
	 * Product name, falling back to the order item name when the product is gone.
	 *
	 * @param mixed $product Product.
	 * @param mixed $item    Order item.
	 * @return string
	 */
	private function product_name( $product, $item ): string {
		if ( $product instanceof \WC_Product ) {
			return $product->get_name();
		}
		return $item instanceof \WC_Order_Item ? $item->get_name() : __( '(deleted product)', 'rentpilot' );
	}

	/**
	 * Customer name, or the billing email, or "Guest".
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function customer( \WC_Order $order ): string {
		$name = trim( $order->get_formatted_billing_full_name() );
		if ( '' !== $name ) {
			return $name;
		}
		$email = $order->get_billing_email();
		return '' !== $email ? $email : __( 'Guest', 'rentpilot' );
	}

	/**
	 * A time from a row, in the site's formats (plain text).
	 *
	 * @param string $iso       ISO 8601 time.
	 * @param bool   $with_time Include the time.
	 * @return string
	 */
	public static function display_time( string $iso, bool $with_time ): string {
		$timestamp = strtotime( $iso );
		if ( false === $timestamp ) {
			return '';
		}
		$date = (string) wp_date( (string) get_option( 'date_format' ), $timestamp );
		if ( ! $with_time ) {
			return $date;
		}
		/* translators: 1: date, 2: time. */
		return sprintf( _x( '%1$s, %2$s', 'rental date and time', 'rentpilot' ), $date, wp_date( (string) get_option( 'time_format' ), $timestamp ) );
	}

	/**
	 * A UTC time as ISO 8601 in the store timezone.
	 *
	 * @param \DateTimeImmutable $time Time.
	 * @return string
	 */
	public static function iso( \DateTimeImmutable $time ): string {
		return $time->setTimezone( wp_timezone() )->format( DATE_ATOM );
	}
}
