<?php
/**
 * Loads orders and their items in batches.
 *
 * @package RentPilot
 */

namespace RentPilot\Order;

defined( 'ABSPATH' ) || exit;

/**
 * Loads many orders with one query (HPOS-safe; their items and meta come with them) and finds
 * an order's line item without reading it from the database again, so screens and scheduled
 * checks that handle many rentals do not run queries per rental.
 */
final class OrderBatch {

	/**
	 * Orders by ID, in one query. Missing or deleted orders are left out, and trashed orders
	 * too unless asked for.
	 *
	 * @param int[] $ids        Order IDs.
	 * @param bool  $with_trash Whether to include trashed orders.
	 * @return array<int, \WC_Order>
	 */
	public static function load( array $ids, bool $with_trash = false ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$orders = wc_get_orders(
			array(
				'post__in' => $ids,
				'limit'    => -1,
				'type'     => 'shop_order',
				'status'   => array_merge( array_keys( wc_get_order_statuses() ), $with_trash ? array( 'trash' ) : array() ),
			)
		);
		$by_id  = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			$by_id[ $order->get_id() ] = $order;
		}
		return $by_id;
	}

	/**
	 * A product line of an order, from the items already loaded with it.
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $item_id Item ID.
	 * @return \WC_Order_Item_Product|null
	 */
	public static function line( \WC_Order $order, int $item_id ): ?\WC_Order_Item_Product {
		$items = $order->get_items();
		$item  = $items[ $item_id ] ?? null;
		return $item instanceof \WC_Order_Item_Product ? $item : null;
	}
}
