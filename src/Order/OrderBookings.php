<?php
/**
 * Bookings of orders.
 *
 * @package RentPilot
 */

namespace RentPilot\Order;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use RentPilot\Cart\RentalLine;
use RentPilot\Frontend\PeriodText;
use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRepository;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\Extras;
use RentPilot\Rental\HoldService;
use RentPilot\Rental\PeriodFactory;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the rental period onto order items, reserves the items when the order is placed
 * (classic checkout and Checkout block) and frees them when the order fails, is cancelled,
 * refunded, trashed or deleted.
 *
 * Orders are only read and written through the WooCommerce CRUD API, so this works with
 * High-Performance Order Storage.
 */
final class OrderBookings {

	/**
	 * Order item meta: start input.
	 */
	const META_START = '_rentpilot_start';

	/**
	 * Order item meta: end input.
	 */
	const META_END = '_rentpilot_end';

	/**
	 * Order item meta: start, UTC (`Y-m-d H:i:s`).
	 */
	const META_START_GMT = '_rentpilot_start_gmt';

	/**
	 * Order item meta: end (exclusive), UTC (`Y-m-d H:i:s`).
	 */
	const META_END_GMT = '_rentpilot_end_gmt';

	/**
	 * Order item meta: whether the rental is picked by time ("yes"/"no").
	 */
	const META_USES_TIME = '_rentpilot_uses_time';

	/**
	 * Order item meta: the cart hold the item came from.
	 */
	const META_HOLD_ID = '_rentpilot_hold_id';

	/**
	 * Order item meta: the booking reserved for the item.
	 */
	const META_BOOKING_ID = '_rentpilot_booking_id';

	/**
	 * Line item meta: cart item key of the rental line, so add-ons can link fee lines to it.
	 */
	const META_LINE = '_rentpilot_line';

	/**
	 * Line item meta: price rows shown at checkout (long rental discount, adjustments for the
	 * dates rented), as a list of `key` / `value` texts.
	 */
	const META_PRICE_ROWS = '_rentpilot_price_rows';

	/**
	 * Line item meta: the extras ordered with the rental (since 1.1.0), as a list of `key`,
	 * `label`, `amount` (price of one), `qty`, `total` and the add-on's `meta`. A copy taken at
	 * checkout, so later changes to the product do not change the order.
	 */
	const META_EXTRAS = '_rentpilot_extras';

	/**
	 * Key prefix of the price rows added to an item's formatted meta.
	 */
	const PRICE_DISPLAY_KEY = 'rentpilot_price_';

	/**
	 * Key prefix of the pickup and return rows added to an item's formatted meta.
	 */
	const DISPLAY_KEY = 'rentpilot_period_';

	/**
	 * Legacy order item meta: rental deposit, written by versions before the Free/Pro split.
	 * Nothing writes it any more; it is only kept out of the admin meta list on old orders.
	 */
	const META_LEGACY_DEPOSIT = '_rentpilot_deposit';

	/**
	 * Prefix of internal item meta keys that are never shown as raw rows, whoever wrote them.
	 */
	const INTERNAL_META_PREFIX = '_rentpilot_';

	/**
	 * Order statuses in which an order keeps its rental items.
	 */
	const ACTIVE_STATUSES = array( 'pending', 'on-hold', 'processing', 'completed' );

	/**
	 * Order statuses in which an order has released its rental items (see release()).
	 */
	const RELEASED_STATUSES = array( 'cancelled', 'failed', 'refunded', 'trash' );

	/**
	 * Holds and reservations.
	 *
	 * @var HoldService
	 */
	private $holds;

	/**
	 * Bookings storage.
	 *
	 * @var BookingRepository
	 */
	private $bookings;

	/**
	 * Order item being printed on the admin order screen, while its meta is printed; 0 otherwise.
	 * Its price rows are then printed by admin_period(), under the rental period.
	 *
	 * @var int
	 */
	private $admin_item = 0;

	/**
	 * Create the order integration.
	 *
	 * @param HoldService       $holds    Holds and reservations.
	 * @param BookingRepository $bookings Bookings storage.
	 */
	public function __construct( HoldService $holds, BookingRepository $bookings ) {
		$this->holds    = $holds;
		$this->bookings = $bookings;
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_line_item_meta' ), 10, 3 );

		add_action( 'woocommerce_checkout_order_processed', array( $this, 'reserve_classic' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'reserve_store_api' ) );

		add_action( 'woocommerce_order_status_cancelled', array( $this, 'release' ), 10, 2 );
		add_action( 'woocommerce_order_status_failed', array( $this, 'release' ), 10, 2 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'release' ), 10, 2 );
		add_action( 'woocommerce_trash_order', array( $this, 'release' ) );
		add_action( 'woocommerce_before_delete_order', array( $this, 'release' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_restore' ), 10, 4 );
		add_action( 'woocommerce_untrash_order', array( $this, 'restore_untrashed' ) );

		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'formatted_meta' ), 10, 2 );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'remove_internal_meta' ), 99 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hidden_meta' ) );
		add_action( 'woocommerce_before_order_itemmeta', array( $this, 'admin_item_start' ), 10, 2 );
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'admin_period' ), 10, 2 );
	}

	/**
	 * Copy the rental period of a cart line onto its order item.
	 *
	 * @param \WC_Order_Item_Product $item   Order item.
	 * @param string                 $key    Cart item key.
	 * @param mixed                  $values Cart item.
	 */
	public function add_line_item_meta( $item, $key, $values ): void {
		$line   = is_array( $values ) ? RentalLine::from_cart_item( $values ) : null;
		$period = null === $line ? null : $line->period();
		if ( null === $line || null === $period ) {
			return;
		}

		$item->add_meta_data( self::META_START, $line->start(), true );
		$item->add_meta_data( self::META_END, $line->end(), true );
		$item->add_meta_data( self::META_START_GMT, $period->start()->format( BookingRepository::DATETIME ), true );
		$item->add_meta_data( self::META_END_GMT, $period->end()->format( BookingRepository::DATETIME ), true );
		$item->add_meta_data( self::META_USES_TIME, $line->uses_time() ? 'yes' : 'no', true );
		$item->add_meta_data( self::META_HOLD_ID, (string) $line->hold_id(), true );
		$item->add_meta_data( self::META_LINE, (string) $key, true );
	}

	/**
	 * Classic checkout: reserve the rentals of the new order.
	 *
	 * @param int                  $order_id    Order ID.
	 * @param array<string, mixed> $posted_data Posted data.
	 * @param mixed                $order       Order.
	 * @throws \Exception When an item is no longer free; checkout shows the message.
	 */
	public function reserve_classic( $order_id, $posted_data, $order ): void {
		unset( $order_id, $posted_data );
		$error = $order instanceof \WC_Order ? $this->reserve( $order ) : '';
		if ( '' !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce shows it with wc_add_notice(), which escapes notices on output.
			throw new \Exception( $error );
		}
	}

	/**
	 * Checkout block: reserve the rentals of the new order.
	 *
	 * @param mixed $order Order.
	 * @throws RouteException When an item is no longer free; the block shows the message.
	 */
	public function reserve_store_api( $order ): void {
		$error = $order instanceof \WC_Order ? $this->reserve( $order ) : '';
		if ( '' !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON; the Checkout block shows it as text.
			throw new RouteException( 'rentpilot_rental_unavailable', $error, 409 );
		}
	}

	/**
	 * Free the items of an order that failed, was cancelled, refunded, trashed or deleted.
	 *
	 * @param int|string $order_id Order ID.
	 * @param mixed      $order    Order, when the hook passes it.
	 */
	public function release( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$cancelled = $this->holds->cancel_order( $order->get_id() );
		foreach ( $cancelled as $booking ) {
			/**
			 * Fires when a reserved rental is cancelled because its order failed, was cancelled,
			 * refunded, trashed or deleted. Its items are free again.
			 *
			 * @since 1.0.0
			 *
			 * @param Booking   $booking Cancelled booking.
			 * @param \WC_Order $order   Order.
			 */
			do_action( 'rentpilot_booking_cancelled', $booking, $order );
		}
		if ( array() !== $cancelled ) {
			$order->add_order_note( __( 'The rental items of this order were released and can be booked by others.', 'rentpilot' ) );
		}
	}

	/**
	 * An order whose items were released is back in an active status (paid after failing, or
	 * reopened): reserve its items again when they are still free, otherwise leave a note.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 * @param mixed  $order    Order.
	 */
	public function maybe_restore( $order_id, $from, $to, $order ): void {
		unset( $order_id );
		if ( ! $order instanceof \WC_Order || ! in_array( $to, self::ACTIVE_STATUSES, true ) ) {
			return;
		}
		$this->restore_order( $order );
		// Only when the order leaves an unpaid status, so later changes add no repeat notes.
		if ( 'pending' !== $to && in_array( $from, array( 'pending', 'failed', 'checkout-draft' ), true ) ) {
			$this->reclaim_items( $order );
		}
	}

	/**
	 * An unpaid order was paid (or put on hold) after its cart changed: the cart may have turned
	 * the order's reservation back into a hold, or given it to a newer order. Reserve every rental
	 * item that no longer has its own reservation again, if the items are still free; otherwise
	 * leave a note for the store.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function reclaim_items( \WC_Order $order ): void {
		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || '' === (string) $item->get_meta( self::META_START ) || '' !== (string) $item->get_meta( RentalItem::META_CANCELLED ) ) {
				continue;
			}

			$own = $this->own_booking( $order, $item );
			if ( null !== $own ) {
				// Still this order's (reserved, picked up, … or cancelled, which restore_order() handles).
				if ( absint( $item->get_meta( self::META_BOOKING_ID ) ) !== $own->id ) {
					$item->update_meta_data( self::META_BOOKING_ID, (string) $own->id );
					$item->save();
				}
				continue;
			}

			$product = $item->get_product();
			if ( ! $product instanceof RentalProduct ) {
				continue;
			}
			// Only the cart hold the item came from may be taken over: the cart may have turned
			// this order's reservation back into a hold, or given it to a newer unpaid order. The
			// stored booking ID is not used here, so a booking that never was this item's (another
			// order's reservation, someone else's cart hold) is never moved to this order.
			// The order is paid: only free items matter, not the booking rules. A free item is
			// preferred over the reservation of another unpaid order, which is taken only when
			// nothing else is free.
			$hold_id  = absint( $item->get_meta( self::META_HOLD_ID ) );
			$hold     = $hold_id > 0 ? $this->bookings->get( $hold_id ) : null;
			$other    = null !== $hold && Booking::STATUS_RESERVED === $hold->status && $hold->order_id > 0 ? $hold->order_id : 0;
			$origin   = null;
			$reserved = $this->reserve_item( $order, $item, $product, $now, $origin, false, $other > 0 ? 0 : $hold_id );
			if ( null === $reserved && $other > 0 ) {
				$reserved = $this->reserve_item( $order, $item, $product, $now, $origin, false, $hold_id );
				$previous = null === $reserved ? false : wc_get_order( $other );
				if ( $previous instanceof \WC_Order ) {
					$previous->add_order_note(
						sprintf(
							/* translators: 1: product name, 2: order number. */
							__( '%1$s was given to the paid order #%2$s and is no longer reserved for this order.', 'rentpilot' ),
							$item->get_name(),
							$order->get_order_number()
						)
					);
				}
			}
			if ( null === $reserved ) {
				$order->add_order_note( $this->not_free_note( $order, $item, $product, $now ) );
				continue;
			}

			$item->update_meta_data( self::META_BOOKING_ID, (string) $reserved->id );
			$item->save();
			/** This action is documented in src/Order/OrderBookings.php */
			do_action( 'rentpilot_booking_reserved', $reserved, $order );
		}
	}

	/**
	 * An order taken out of the trash: reserve its items again when its status keeps them.
	 *
	 * @param int|string $order_id Order ID.
	 */
	public function restore_untrashed( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( $order instanceof \WC_Order && $order->has_status( self::ACTIVE_STATUSES ) ) {
			$this->restore_order( $order );
		}
	}

	/**
	 * Release the items of checkout orders left unpaid for longer than the hold time since
	 * their last update (as WooCommerce does for unpaid orders), so an abandoned checkout does
	 * not block them for good, while a customer retrying payment on an older order keeps them. WooCommerce cancels such orders itself
	 * only when stock management is on. Orders created in the admin are left alone, like
	 * WooCommerce does. Runs from WP-Cron; the order itself is not changed.
	 *
	 * Only orders that still hold reserved items are looked at, so old pending orders whose
	 * items were already released (or that never had rentals) never crowd out new ones.
	 */
	public function release_unpaid_orders(): void {
		$cutoff   = time() - HoldService::hold_minutes() * MINUTE_IN_SECONDS;
		$after_id = 0;
		$page     = 200;

		// At most 50 pages (10,000 orders with reserved items) per run.
		for ( $round = 0; $round < 50; $round++ ) {
			$ids = $this->bookings->reserved_order_ids( $after_id, $page );
			if ( array() === $ids ) {
				return;
			}
			$after_id = (int) max( $ids );

			$orders = wc_get_orders(
				array(
					'post__in'      => $ids,
					'status'        => array( 'pending' ),
					'date_modified' => '<' . $cutoff,
					'limit'         => -1,
				)
			);
			foreach ( (array) $orders as $order ) {
				if ( $order instanceof \WC_Order && in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true ) ) {
					$this->release( $order->get_id(), $order );
				}
			}

			if ( count( $ids ) < $page ) {
				return;
			}
		}
	}

	/**
	 * Show the pickup and return with the item in orders, emails and My Account.
	 *
	 * @param array<int|string, object> $formatted_meta Formatted meta.
	 * @param mixed                     $item           Order item.
	 * @return array<int|string, object>
	 */
	public function formatted_meta( $formatted_meta, $item ) {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return $formatted_meta;
		}
		$rows = $this->period_rows( $item );
		if ( array() === $rows ) {
			return $formatted_meta;
		}

		$formatted_meta = (array) $formatted_meta;
		foreach ( $rows as $index => $row ) {
			$formatted_meta[ self::DISPLAY_KEY . $index ] = (object) array(
				'key'           => self::DISPLAY_KEY . $index,
				'value'         => $row['value'],
				'display_key'   => $row['label'],
				'display_value' => wpautop( esc_html( $row['value'] ) ),
			);
		}
		// The admin order screen prints the price rows under the period (admin_period()).
		$price_rows = $this->admin_item === $item->get_id() ? array() : self::price_rows( $item );
		foreach ( $price_rows as $index => $row ) {
			$formatted_meta[ self::PRICE_DISPLAY_KEY . $index ] = (object) array(
				'key'           => self::PRICE_DISPLAY_KEY . $index,
				'value'         => $row['value'],
				'display_key'   => $row['key'],
				'display_value' => wpautop( esc_html( $row['value'] ) ),
			);
		}
		return $formatted_meta;
	}

	/**
	 * Price rows kept on an order item at checkout (see CartItems::add_price_rows()).
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @return list<array{key: string, value: string}>
	 */
	public static function price_rows( \WC_Order_Item_Product $item ): array {
		$rows = array();
		foreach ( (array) $item->get_meta( self::META_PRICE_ROWS ) as $row ) {
			if ( is_array( $row ) && isset( $row['key'], $row['value'] ) && is_scalar( $row['key'] ) && is_scalar( $row['value'] ) ) {
				$rows[] = array(
					'key'   => (string) $row['key'],
					'value' => (string) $row['value'],
				);
			}
		}
		return $rows;
	}

	/**
	 * Extras kept on an order item at checkout (see META_EXTRAS); empty for none.
	 *
	 * @since 1.1.0
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @return list<array{key: string, label: string, amount: float, qty: int, total: float, meta: array<int|string, mixed>}>
	 */
	public static function extras( \WC_Order_Item_Product $item ): array {
		$extras = array();
		foreach ( (array) $item->get_meta( self::META_EXTRAS ) as $extra ) {
			if ( ! is_array( $extra ) || array() === Extras::keys( array( $extra['key'] ?? null ) ) ) {
				continue;
			}
			$extras[] = array(
				'key'    => (string) $extra['key'],
				'label'  => is_scalar( $extra['label'] ?? null ) ? (string) $extra['label'] : '',
				'amount' => (float) ( $extra['amount'] ?? 0 ),
				'qty'    => max( 1, (int) ( $extra['qty'] ?? 1 ) ),
				'total'  => (float) ( $extra['total'] ?? 0 ),
				'meta'   => (array) ( $extra['meta'] ?? array() ),
			);
		}
		return $extras;
	}

	/**
	 * Names of the extras saved on a rental order item (since 1.1.0), one of each per item.
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @return list<string>
	 */
	public static function extra_names( \WC_Order_Item_Product $item ): array {
		return array_values(
			array_filter(
				array_column( self::extras( $item ), 'label' ),
				static function ( string $name ): bool {
					return '' !== $name;
				}
			)
		);
	}

	/**
	 * Drop internal `_rentpilot_*` rows from an item's formatted meta. The admin order screen and
	 * the order preview ask for every meta key and hide only the exact keys of
	 * `woocommerce_hidden_order_itemmeta`, so keys written by an inactive add-on or by an older
	 * version would otherwise show as raw rows. Readable rows (`rentpilot_period_*`, …) and the
	 * meta of other plugins are kept.
	 *
	 * @param mixed $formatted_meta Formatted meta; other filters may hand over a non-array.
	 * @return mixed
	 */
	public function remove_internal_meta( $formatted_meta ) {
		if ( ! is_array( $formatted_meta ) ) {
			return $formatted_meta;
		}
		foreach ( $formatted_meta as $index => $meta ) {
			$key = is_object( $meta ) && isset( $meta->key ) ? (string) $meta->key : '';
			if ( 0 === strpos( $key, self::INTERNAL_META_PREFIX ) ) {
				unset( $formatted_meta[ $index ] );
			}
		}
		return $formatted_meta;
	}

	/**
	 * Keep our item meta out of the admin's editable meta list. The pickup and return are shown
	 * read-only by admin_period() instead, so saving an order never stores them as plain meta.
	 *
	 * @param string[] $keys Hidden meta keys.
	 * @return string[]
	 */
	public function hidden_meta( $keys ) {
		return array_merge(
			(array) $keys,
			array(
				self::META_START,
				self::META_END,
				self::META_START_GMT,
				self::META_END_GMT,
				self::META_USES_TIME,
				self::META_HOLD_ID,
				self::META_BOOKING_ID,
				self::META_LINE,
				self::META_PRICE_ROWS,
				self::META_EXTRAS,
				RentalItem::META_CANCELLED,
				self::META_LEGACY_DEPOSIT,
				self::DISPLAY_KEY . '0',
				self::DISPLAY_KEY . '1',
			)
		);
	}

	/**
	 * Admin order screen: note which item's meta is about to be printed, so its price rows are
	 * left out of the meta list and printed under the period instead (see admin_period()).
	 *
	 * @param int   $item_id Order item ID.
	 * @param mixed $item    Order item.
	 */
	public function admin_item_start( $item_id, $item ): void {
		$this->admin_item = $item instanceof \WC_Order_Item_Product ? (int) $item_id : 0;
	}

	/**
	 * Admin order screen: the pickup and return under the item, then its price rows, read-only,
	 * in the same order as the cart, checkout, emails and My Account.
	 *
	 * @param int   $item_id Order item ID.
	 * @param mixed $item    Order item.
	 */
	public function admin_period( $item_id, $item ): void {
		unset( $item_id );
		$this->admin_item = 0;
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}
		$rows = $this->period_rows( $item );
		if ( array() === $rows ) {
			return;
		}
		foreach ( self::price_rows( $item ) as $row ) {
			$rows[] = array(
				'label' => $row['key'],
				'value' => $row['value'],
			);
		}

		echo '<table cellspacing="0" class="display_meta rentpilot-order-period">';
		foreach ( $rows as $row ) {
			echo '<tr><th>' . esc_html( $row['label'] ) . ':</th><td>' . esc_html( $row['value'] ) . '</td></tr>';
		}
		echo '</table>';
	}

	/**
	 * Pickup and return rows of an order item; empty for items that are not rentals.
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @return list<array{label: string, value: string}>
	 */
	private function period_rows( \WC_Order_Item_Product $item ): array {
		$start = (string) $item->get_meta( self::META_START );
		$end   = (string) $item->get_meta( self::META_END );
		if ( '' === $start || '' === $end ) {
			return array();
		}
		return PeriodText::rows( $start, $end, 'yes' === $item->get_meta( self::META_USES_TIME ) );
	}

	/**
	 * Reserve again the cancelled bookings of an order whose items still exist, if still free.
	 * Rentals cancelled on their own (by the merchant, or because their line was refunded) stay
	 * cancelled, and so do lines with every item refunded, even without the cancel reason.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function restore_order( \WC_Order $order ): void {
		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		foreach ( $this->bookings->find_by_order( $order->get_id() ) as $booking ) {
			$item = OrderBatch::line( $order, $booking->order_item_id );
			if ( Booking::STATUS_CANCELLED !== $booking->status || null === $item || '' !== (string) $item->get_meta( RentalItem::META_CANCELLED ) || 0 === ( new RentalItem( $order, $item ) )->qty_left() ) {
				continue;
			}

			$product  = wc_get_product( $booking->product_id );
			$restored = false;
			if ( $product instanceof RentalProduct ) {
				try {
					$restored = $this->holds->restore( $booking, RentalSettings::get( $product ), $now );
				} catch ( \RuntimeException $e ) {
					$restored = false;
				}
			}

			if ( $restored ) {
				/**
				 * Fires when a cancelled rental is reserved again because its order became active.
				 *
				 * @since 1.0.0
				 *
				 * @param Booking   $booking Booking.
				 * @param \WC_Order $order   Order.
				 */
				do_action( 'rentpilot_booking_restored', $booking, $order );
				continue;
			}

			$order->add_order_note(
				$product instanceof RentalProduct
					? $this->not_free_note( $order, $item, $product, $now, $booking->id )
					: self::product_not_free_note( $item )
			);
		}
	}

	/**
	 * Order note for a rental item that could not be reserved: names the extras that are taken
	 * when the items themselves are free, else the product.
	 *
	 * @param \WC_Order              $order      Order.
	 * @param \WC_Order_Item_Product $item       Order item.
	 * @param RentalProduct          $product    Product.
	 * @param \DateTimeImmutable     $now        Current time.
	 * @param int|null               $exclude_id The rental's own booking to leave out; null to find it.
	 * @return string
	 */
	private function not_free_note( \WC_Order $order, \WC_Order_Item_Product $item, RentalProduct $product, \DateTimeImmutable $now, ?int $exclude_id = null ): string {
		$extras = self::extras( $item );
		if ( array() === $extras ) {
			return self::product_not_free_note( $item );
		}
		$settings = RentalSettings::get( $product );
		try {
			$period = PeriodFactory::for_store()->from_input( $settings, (string) $item->get_meta( self::META_START ), (string) $item->get_meta( self::META_END ) );
		} catch ( \InvalidArgumentException $e ) {
			return self::product_not_free_note( $item );
		}
		if ( null === $exclude_id ) {
			$own        = $this->own_booking( $order, $item );
			$exclude_id = null !== $own ? $own->id : absint( $item->get_meta( self::META_HOLD_ID ) );
		}

		$short  = $this->holds->short_extras( $product->get_id(), $settings, $period, array_column( $extras, 'key' ), max( 1, (int) $item->get_quantity() ), $now, $exclude_id );
		$labels = array();
		foreach ( $extras as $extra ) {
			if ( in_array( $extra['key'], $short, true ) ) {
				$labels[] = '' !== $extra['label'] ? $extra['label'] : $extra['key'];
			}
		}
		if ( array() === $labels ) {
			return self::product_not_free_note( $item );
		}
		return sprintf(
			/* translators: 1: names of the extras, such as "Helmet, Lock", 2: product name. */
			_n(
				'%1$s (an extra of %2$s) is no longer free for the rental period of this order. Please check the booking.',
				'%1$s (extras of %2$s) are no longer free for the rental period of this order. Please check the booking.',
				count( $labels ),
				'rentpilot'
			),
			implode( ', ', $labels ),
			$item->get_name()
		);
	}

	/**
	 * Order note for a rental item whose items are no longer free.
	 *
	 * @param \WC_Order_Item_Product $item Order item.
	 * @return string
	 */
	private static function product_not_free_note( \WC_Order_Item_Product $item ): string {
		return sprintf(
			/* translators: %s: product name. */
			__( '%s is no longer free for the rental period of this order. Please check the booking.', 'rentpilot' ),
			$item->get_name()
		);
	}

	/**
	 * Reserve every rental item of an order. When one cannot be reserved, the reservations made
	 * here are undone so the customer can change the cart and try again.
	 *
	 * @param \WC_Order $order Order.
	 * @return string Error message, empty when every item is reserved.
	 */
	private function reserve( \WC_Order $order ): string {
		$now  = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$made = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || '' === (string) $item->get_meta( self::META_START ) ) {
				continue;
			}

			$product = $item->get_product();
			$origin  = null;
			$booking = $product instanceof RentalProduct ? $this->reserve_item( $order, $item, $product, $now, $origin ) : null;

			if ( null === $booking || null === $origin ) {
				foreach ( $made as $done ) {
					$this->holds->undo_reserve( $done['booking'], $done['origin'], $now );
				}
				return sprintf(
					/* translators: %s: product name. */
					__( 'Sorry, %s is no longer available for the chosen period. Please choose another period.', 'rentpilot' ),
					$item->get_name()
				);
			}

			$made[] = array(
				'booking' => $booking,
				'origin'  => $origin,
			);
			$item->update_meta_data( self::META_BOOKING_ID, (string) $booking->id );
			$item->save();
		}

		foreach ( $made as $done ) {
			/**
			 * Fires when a rental is reserved for a placed order.
			 *
			 * @since 1.0.0
			 *
			 * @param Booking   $booking Reserved booking.
			 * @param \WC_Order $order   Order.
			 */
			do_action( 'rentpilot_booking_reserved', $done['booking'], $order );
		}
		return '';
	}

	/**
	 * Reserve one order item.
	 *
	 * @param \WC_Order              $order   Order.
	 * @param \WC_Order_Item_Product $item    Order item.
	 * @param RentalProduct          $product Product.
	 * @param \DateTimeImmutable     $now     Current time.
	 * @param string|null            $origin  Set to what the reservation was before (see HoldService::reserve()).
	 * @param bool                   $check_rules Whether to apply the booking rules (false once the order is paid).
	 * @param int|null               $booking_id  Booking to take over; null for the item's own reservation
	 *                                            in this order, or else the cart hold it came from.
	 * @return Booking|null
	 */
	private function reserve_item( \WC_Order $order, \WC_Order_Item_Product $item, RentalProduct $product, \DateTimeImmutable $now, ?string &$origin, bool $check_rules = true, ?int $booking_id = null ): ?Booking {
		$settings = RentalSettings::get( $product );
		try {
			$period = PeriodFactory::for_store()->from_input( $settings, (string) $item->get_meta( self::META_START ), (string) $item->get_meta( self::META_END ) );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}

		if ( null === $booking_id ) {
			$own        = $this->own_booking( $order, $item );
			$booking_id = null !== $own ? $own->id : absint( $item->get_meta( self::META_HOLD_ID ) );
		}

		try {
			return $this->holds->reserve(
				$product->get_id(),
				$settings,
				BookingRules::for_product( $product ),
				$period,
				max( 1, (int) $item->get_quantity() ),
				$booking_id,
				$order->get_id(),
				$item->get_id(),
				$now,
				$origin,
				$check_rules,
				array_column( self::extras( $item ), 'key' )
			);
		} catch ( \RuntimeException $e ) {
			return null;
		}
	}

	/**
	 * The item's booking in this order: the booking its stored booking ID points to, or else the
	 * one its cart hold ID points to (the hold became this order's reservation at checkout), when
	 * that booking belongs to this order. Null otherwise: the IDs are only pointers in item meta,
	 * and a booking of another order or a cart hold is not this order's.
	 *
	 * @param \WC_Order              $order Order.
	 * @param \WC_Order_Item_Product $item  Order item.
	 * @return Booking|null
	 */
	private function own_booking( \WC_Order $order, \WC_Order_Item_Product $item ): ?Booking {
		foreach ( array( self::META_BOOKING_ID, self::META_HOLD_ID ) as $key ) {
			$id      = absint( $item->get_meta( $key ) );
			$booking = $id > 0 ? $this->bookings->get( $id ) : null;
			if ( null !== $booking && $order->get_id() > 0 && $booking->order_id === $order->get_id() ) {
				return $booking;
			}
		}
		return null;
	}
}
