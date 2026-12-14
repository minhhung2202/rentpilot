<?php
/**
 * Booking rows for the admin screens.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Order\MissedPickups;
use RentPilot\Order\OrderBatch;
use RentPilot\Order\OrderBookings;
use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Turns bookings into rows for the Rentals list (and add-on views): product, order, customer, times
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
		$orders    = OrderBatch::load(
			array_map(
				static function ( Booking $booking ): int {
					return $booking->order_id;
				},
				$bookings
			)
		);
		$products  = $this->products( $bookings );
		$intervals = $this->late_intervals( $bookings, $late_products, $products, $now );
		$rows      = array();

		foreach ( $bookings as $booking ) {
			$product = $products[ $booking->product_id ] ?? null;
			$order   = $orders[ $booking->order_id ] ?? null;
			$item    = null === $order ? null : OrderBatch::line( $order, $booking->order_item_id );

			$conflict = Booking::STATUS_RESERVED === $booking->status
				&& isset( $intervals[ $booking->product_id ] )
				&& $product instanceof RentalProduct
				&& $this->availability->is_overbooked_in( $booking, RentalSettings::get( $product ), $intervals[ $booking->product_id ] );

			$uses_time = $item instanceof \WC_Order_Item_Product ? 'yes' === $item->get_meta( OrderBookings::META_USES_TIME ) : true;
			if ( '' !== $booking->source ) {
				// Blocked dates without an order: whole days when they start and end at the store's midnight.
				$uses_time = ! self::is_whole_days( $booking );
			}
			// A rental booked by the day ends at the next local midnight; show its last day, as the order does.
			$end = $uses_time ? $booking->end : $booking->end->setTimezone( wp_timezone() )->modify( '-1 day' );

			$row = array(
				'id'           => $booking->id,
				'status'       => $booking->is_late( $now ) ? Booking::STATUS_OVERDUE : $booking->status,
				'missed'       => MissedPickups::is_reported( $booking, $order, $now ),
				'qty'          => $booking->qty,
				'product_id'   => $booking->product_id,
				'product'      => $this->product_name( $product, $item ),
				'extras'       => $item instanceof \WC_Order_Item_Product ? OrderBookings::extra_names( $item ) : array(),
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
				'source'       => $booking->source,
				'source_label' => '' === $booking->source ? '' : self::source_label( $booking ),
			);

			/**
			 * Filters a booking row of the Rentals admin list.
			 *
			 * @since 1.0.0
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
	 * Whether a booking starts and ends at the store's midnight.
	 *
	 * @param Booking $booking Booking.
	 * @return bool
	 */
	public static function is_whole_days( Booking $booking ): bool {
		$zone = wp_timezone();
		return '00:00:00' === $booking->start->setTimezone( $zone )->format( 'H:i:s' ) && '00:00:00' === $booking->end->setTimezone( $zone )->format( 'H:i:s' );
	}

	/**
	 * Name of where a row without an order comes from, shown instead of the order.
	 *
	 * @param Booking $booking Booking with a source.
	 * @return string
	 */
	public static function source_label( Booking $booking ): string {
		/**
		 * Filters the name shown for dates blocked without an order (for example by an imported
		 * calendar) in the Rentals list and calendar.
		 *
		 * @since 1.1.0
		 *
		 * @param string  $label   Name.
		 * @param Booking $booking Booking, with its source and source_uid.
		 */
		return (string) apply_filters( 'rentpilot_booking_source_label', __( 'External calendar', 'rentpilot' ), $booking );
	}

	/**
	 * The products of some bookings, by ID, read with one query (with their meta).
	 *
	 * @param Booking[] $bookings Bookings.
	 * @return array<int, \WC_Product|null>
	 */
	private function products( array $bookings ): array {
		$ids = array();
		foreach ( $bookings as $booking ) {
			$ids[ $booking->product_id ] = $booking->product_id;
		}
		if ( array() === $ids ) {
			return array();
		}
		$products = array();
		$found    = wc_get_products(
			array(
				'include' => array_values( $ids ),
				'limit'   => -1,
				'status'  => array_keys( get_post_statuses() ),
			)
		);
		foreach ( is_array( $found ) ? $found : array() as $product ) {
			if ( $product instanceof \WC_Product ) {
				$products[ $product->get_id() ] = $product;
			}
		}
		foreach ( $ids as $id ) {
			if ( ! isset( $products[ $id ] ) ) {
				// Trashed or deleted: read on its own.
				$product         = wc_get_product( $id );
				$products[ $id ] = $product instanceof \WC_Product ? $product : null;
			}
		}
		return $products;
	}

	/**
	 * For each product with an item still out after its time, the bookings that block its items
	 * during the reserved rentals of the rows, read with one query per product.
	 *
	 * @param Booking[]                    $bookings      Bookings.
	 * @param int[]                        $late_products Products with an item still out after its time.
	 * @param array<int, \WC_Product|null> $products      Products by ID.
	 * @param \DateTimeImmutable           $now           Current time.
	 * @return array<int, list<array{start: int, end: int, qty: int}>>
	 */
	private function late_intervals( array $bookings, array $late_products, array $products, \DateTimeImmutable $now ): array {
		$windows = array();
		foreach ( $bookings as $booking ) {
			$id = $booking->product_id;
			if ( Booking::STATUS_RESERVED !== $booking->status || ! in_array( $id, $late_products, true ) || ! ( $products[ $id ] ?? null ) instanceof RentalProduct ) {
				continue;
			}
			list( $from, $to ) = AvailabilityService::blocked_window( $booking );
			$windows[ $id ]    = isset( $windows[ $id ] )
				? array( min( $windows[ $id ][0], $from ), max( $windows[ $id ][1], $to ) )
				: array( $from, $to );
		}

		$intervals = array();
		foreach ( $windows as $id => $window ) {
			$intervals[ $id ] = $this->availability->intervals( $id, $window[0], $window[1], $now );
		}
		return $intervals;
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
