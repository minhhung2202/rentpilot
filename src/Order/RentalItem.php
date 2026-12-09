<?php
/**
 * A rental line of an order.
 *
 * @package RentPilot
 */

namespace RentPilot\Order;

use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the rental data stored on an order item (through the Woo CRUD API, so it
 * works with High-Performance Order Storage): its booking and other values stored on it.
 */
final class RentalItem {

	/**
	 * Item meta: why the rental was cancelled on its own ("admin" or "refund"); such a rental
	 * is not reserved again when the order becomes active.
	 */
	const META_CANCELLED = '_rentpilot_cancelled';

	/**
	 * Order item.
	 *
	 * @var \WC_Order_Item_Product
	 */
	private $item;

	/**
	 * Order.
	 *
	 * @var \WC_Order
	 */
	private $order;

	/**
	 * Wrap an order item.
	 *
	 * @param \WC_Order              $order Order.
	 * @param \WC_Order_Item_Product $item  Item of that order.
	 */
	public function __construct( \WC_Order $order, \WC_Order_Item_Product $item ) {
		$this->order = $order;
		$this->item  = $item;
	}

	/**
	 * Rental items of an order, by item ID.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int, self>
	 */
	public static function all( \WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( OrderBookings::META_START ) ) {
				$items[ $item->get_id() ] = new self( $order, $item );
			}
		}
		return $items;
	}

	/**
	 * The rental item with this ID in an order.
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $item_id Item ID.
	 * @return self|null
	 */
	public static function find( \WC_Order $order, int $item_id ): ?self {
		$items = self::all( $order );
		return $items[ $item_id ] ?? null;
	}

	/**
	 * Order.
	 *
	 * @return \WC_Order
	 */
	public function order(): \WC_Order {
		return $this->order;
	}

	/**
	 * Order item.
	 *
	 * @return \WC_Order_Item_Product
	 */
	public function item(): \WC_Order_Item_Product {
		return $this->item;
	}

	/**
	 * Item ID.
	 *
	 * @return int
	 */
	public function id(): int {
		return $this->item->get_id();
	}

	/**
	 * Booking ID, 0 when none was reserved.
	 *
	 * @return int
	 */
	public function booking_id(): int {
		return absint( $this->item->get_meta( OrderBookings::META_BOOKING_ID ) );
	}

	/**
	 * Whether a booking is this item's own: it was reserved for this order and this line. The
	 * booking ID in the item meta is only a pointer; a booking that belongs to another order or
	 * line (or went back to being a cart hold) is not this item's booking.
	 *
	 * @param Booking $booking Booking.
	 * @return bool
	 */
	public function owns( Booking $booking ): bool {
		return $booking->order_id === $this->order->get_id() && $booking->order_item_id === $this->id();
	}

	/**
	 * Current rental settings of the product, defaults when it is gone or no longer a rental.
	 *
	 * @return array<string, mixed>
	 */
	public function settings(): array {
		$product = $this->item->get_product();
		return $product instanceof RentalProduct ? RentalSettings::get( $product ) : RentalSettings::defaults();
	}

	/**
	 * Whether the order has been paid.
	 *
	 * @return bool
	 */
	public function is_paid(): bool {
		return $this->order->is_paid() || null !== $this->order->get_date_paid();
	}

	/**
	 * Number of items not refunded.
	 *
	 * @return int
	 */
	public function qty_left(): int {
		return max( 0, (int) $this->item->get_quantity() - absint( $this->order->get_qty_refunded_for_item( $this->id() ) ) );
	}

	/**
	 * A stored amount.
	 *
	 * @param string $key Meta key.
	 * @return float
	 */
	public function amount( string $key ): float {
		return (float) $this->item->get_meta( $key );
	}

	/**
	 * A stored value.
	 *
	 * @param string $key Meta key.
	 * @return string
	 */
	public function value( string $key ): string {
		$value = $this->item->get_meta( $key );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Store values and save the item.
	 *
	 * @param array<string, mixed> $values Values by meta key.
	 */
	public function save( array $values ): void {
		foreach ( $values as $key => $value ) {
			$this->item->update_meta_data( $key, $value );
		}
		$this->item->save();
	}
}
