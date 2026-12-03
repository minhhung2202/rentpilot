<?php
/**
 * A rental line of an order.
 *
 * @package RentPilot
 */

namespace RentPilot\Order;

use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the rental data stored on an order item (through the Woo CRUD API, so it
 * works with High-Performance Order Storage): its booking, deposit fee line, the late-fee rule
 * that applied when it was ordered, and the return settlement.
 */
final class RentalItem {

	/**
	 * Item meta: late-fee rule copied from the product when the order was placed.
	 */
	const META_LATE_FEE_RULE = '_rentpilot_late_fee_rule';

	/**
	 * Item meta: late fee worked out from the return time.
	 */
	const META_LATE_FEE_CALCULATED = '_rentpilot_late_fee_calculated';

	/**
	 * Item meta: late fee charged at settlement (may be lower when the merchant waived part).
	 */
	const META_LATE_FEE = '_rentpilot_late_fee';

	/**
	 * Item meta: damage fee charged at settlement.
	 */
	const META_DAMAGE_FEE = '_rentpilot_damage_fee';

	/**
	 * Item meta: damage note.
	 */
	const META_DAMAGE_NOTE = '_rentpilot_damage_note';

	/**
	 * Item meta: deposit kept to pay the fees.
	 */
	const META_DEPOSIT_KEPT = '_rentpilot_deposit_kept';

	/**
	 * Item meta: deposit refunded at settlement.
	 */
	const META_DEPOSIT_REFUNDED = '_rentpilot_deposit_refunded';

	/**
	 * Item meta: ID of the deposit refund.
	 */
	const META_REFUND_ID = '_rentpilot_refund_id';

	/**
	 * Item meta: whether the deposit refund went back through the payment gateway ("yes"/"no").
	 */
	const META_REFUND_VIA_GATEWAY = '_rentpilot_refund_via_gateway';

	/**
	 * Item meta: fees the deposit did not cover.
	 */
	const META_OWED = '_rentpilot_owed';

	/**
	 * Item meta: ID of the order that asks the customer to pay the owed fees.
	 */
	const META_PAYMENT_ORDER_ID = '_rentpilot_payment_order_id';

	/**
	 * Item meta: why the rental was cancelled on its own ("admin" or "refund"); such a rental
	 * is not reserved again when the order becomes active.
	 */
	const META_CANCELLED = '_rentpilot_cancelled';

	/**
	 * Order meta of a payment-request order: the order it asks payment for.
	 */
	const META_SOURCE_ORDER = '_rentpilot_source_order';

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
	 * Current rental settings of the product, defaults when it is gone or no longer a rental.
	 *
	 * @return array<string, mixed>
	 */
	public function settings(): array {
		$product = $this->item->get_product();
		return $product instanceof RentalProduct ? RentalSettings::get( $product ) : RentalSettings::defaults();
	}

	/**
	 * Late-fee rule of the order: the copy taken when it was placed, or the product's current
	 * rule for orders placed before copies were kept.
	 *
	 * @return array<string, mixed>
	 */
	public function late_fee_rule(): array {
		$rule = $this->item->get_meta( self::META_LATE_FEE_RULE );
		if ( is_array( $rule ) && isset( $rule['type'] ) ) {
			return $rule;
		}
		return (array) ( $this->settings()['late_fee'] ?? array() );
	}

	/**
	 * The deposit fee line of this item, if any.
	 *
	 * @return \WC_Order_Item_Fee|null
	 */
	public function deposit_fee(): ?\WC_Order_Item_Fee {
		$line = (string) $this->item->get_meta( OrderBookings::META_LINE );
		if ( '' === $line ) {
			return null;
		}
		foreach ( $this->order->get_fees() as $fee ) {
			if ( $line === (string) $fee->get_meta( OrderBookings::META_LINE ) ) {
				return $fee;
			}
		}
		return null;
	}

	/**
	 * Deposit paid for this item: the total of its deposit fee line.
	 *
	 * @return float
	 */
	public function deposit_paid(): float {
		$fee = $this->deposit_fee();
		return null === $fee ? 0.0 : max( 0.0, (float) $fee->get_total() );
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
	 * Deposit that can still be refunded: paid, minus what was refunded already, and never
	 * more than the order has left to refund. 0 while the order is not paid.
	 *
	 * @return float
	 */
	public function deposit_refundable(): float {
		$fee = $this->deposit_fee();
		if ( null === $fee || ! $this->is_paid() ) {
			return 0.0;
		}
		$left = $this->deposit_paid() - (float) $this->order->get_total_refunded_for_item( $fee->get_id(), 'fee' );
		return max( 0.0, min( $left, (float) $this->order->get_remaining_refund_amount() ) );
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
