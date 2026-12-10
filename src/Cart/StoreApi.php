<?php
/**
 * Rentals in the Cart and Checkout blocks.
 *
 * @package RentPilot
 */

namespace RentPilot\Cart;

use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;
use RentPilot\Frontend\PeriodText;
use RentPilot\Rental\QuoteService;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the rental period to cart items in the Store API (`extensions.rentpilot`) and limits the
 * quantity a customer can pick in the Cart block to the items free for the line's period.
 *
 * The blocks already show the pickup and return under the product name: they come from the
 * `woocommerce_get_item_data` filter in CartItems, which the Store API reads as item data.
 */
final class StoreApi {

	/**
	 * Store API namespace of our data.
	 */
	const NAMESPACE = 'rentpilot';

	/**
	 * Checks and prices requests.
	 *
	 * @var QuoteService
	 */
	private $quotes;

	/**
	 * Free items per cart line, worked out once per request.
	 *
	 * @var array<string, int>
	 */
	private $free = array();

	/**
	 * Create the Store API integration.
	 *
	 * @param QuoteService $quotes Checks and prices requests.
	 */
	public function __construct( QuoteService $quotes ) {
		$this->quotes = $quotes;
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->extend_schema();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'extend_schema' ) );
		}
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( $this, 'quantity_maximum' ), 10, 3 );
	}

	/**
	 * Register the rental data of cart items.
	 */
	public function extend_schema(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartItemSchema::IDENTIFIER,
				'namespace'       => self::NAMESPACE,
				'data_callback'   => array( $this, 'cart_item_data' ),
				'schema_callback' => array( $this, 'cart_item_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Rental data of a cart item; every value is null for other products.
	 *
	 * @param mixed $item Cart item.
	 * @return array<string, mixed>
	 */
	public function cart_item_data( $item = array() ): array {
		$line = is_array( $item ) ? RentalLine::from_cart_item( $item ) : null;
		if ( null === $line ) {
			return array_fill_keys( array( 'start', 'end', 'uses_time', 'pickup', 'return', 'extras' ), null );
		}

		return array(
			'start'     => $line->start(),
			'end'       => $line->end(),
			'uses_time' => $line->uses_time(),
			'pickup'    => PeriodText::format( $line->start(), $line->uses_time() ),
			'return'    => PeriodText::format( $line->end(), $line->uses_time() ),
			'extras'    => $line->extras(),
		);
	}

	/**
	 * Schema of the rental data of a cart item.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function cart_item_schema(): array {
		$string = static function ( string $description ): array {
			return array(
				'description' => $description,
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			);
		};

		return array(
			'start'     => $string( __( 'Rental start as chosen: date and time (Y-m-d H:i) for hourly rentals, otherwise the pickup date (Y-m-d). Null for other products.', 'rentpilot' ) ),
			'end'       => $string( __( 'Rental end as chosen: date and time for hourly rentals, otherwise the return date. Null for other products.', 'rentpilot' ) ),
			'uses_time' => array(
				'description' => __( 'Whether the rental is picked by time rather than by date. Null for other products.', 'rentpilot' ),
				'type'        => array( 'boolean', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'pickup'    => $string( __( 'Pickup, formatted for display. Null for other products.', 'rentpilot' ) ),
			'return'    => $string( __( 'Return, formatted for display. Null for other products.', 'rentpilot' ) ),
			'extras'    => array(
				'description' => __( 'Keys of the extras rented with the item, one of each per item. Null for other products.', 'rentpilot' ),
				'type'        => array( 'array', 'null' ),
				'items'       => array( 'type' => 'string' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * Cart block quantity selector: at most the items (and the line's extras with a stock) free
	 * for the line's period. Never below the line's current quantity, so WooCommerce does not
	 * lower it quietly: when those items are no longer free, the hold check removes the line with
	 * a message instead.
	 *
	 * @param mixed       $value   Maximum so far.
	 * @param \WC_Product $product Product.
	 * @param mixed       $item    Cart item, null outside the cart.
	 * @return mixed
	 */
	public function quantity_maximum( $value, $product, $item = null ) {
		unset( $product );
		$line   = is_array( $item ) ? RentalLine::from_cart_item( $item ) : null;
		$period = null === $line ? null : $line->period();
		if ( null === $line || null === $period ) {
			return $value;
		}

		$key = $line->product()->get_id() . '|' . $line->start() . '|' . $line->end() . '|' . $line->hold_id() . '|' . implode( ',', $line->extras() );
		if ( ! isset( $this->free[ $key ] ) ) {
			$now                = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
			$this->free[ $key ] = min(
				array_merge(
					array( $this->quotes->free_units( $line->product()->get_id(), $line->settings(), $period, $now, $line->hold_id() ) ),
					array_values( $this->quotes->free_extras( $line->product()->get_id(), $line->settings(), $period, $now, $line->hold_id(), $line->extras() ) )
				)
			);
		}
		return max( 1, $line->qty(), min( (int) $value, $this->free[ $key ] ) );
	}
}
