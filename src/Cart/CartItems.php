<?php
/**
 * Rentals in the cart.
 *
 * @package RentPilot
 */

namespace RentPilot\Cart;

use RentPilot\Frontend\PeriodText;
use RentPilot\Frontend\QuoteSummary;
use RentPilot\Order\OrderBookings;
use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\Extras;
use RentPilot\Rental\HoldResult;
use RentPilot\Rental\HoldService;
use RentPilot\Rental\PriceCalculator;

defined( 'ABSPATH' ) || exit;

/**
 * Puts rentals into the cart with their period, holds their items while they are there, keeps
 * the hold alive while the customer is active, prices each line and shows the period.
 *
 * Works for the classic cart and checkout and for the Cart and Checkout blocks (Store API),
 * which use the same cart hooks.
 */
final class CartItems {

	/**
	 * Most rentals one cart may hold at a time, by default (see max_holds()).
	 */
	const MAX_HOLDS = 5;

	/**
	 * Session key: when holds no cart line refers to were last released (since 1.1.0).
	 */
	const ORPHANS_CHECKED = 'rentpilot_orphans_checked';

	/**
	 * Holds.
	 *
	 * @var HoldService
	 */
	private $holds;

	/**
	 * Prices.
	 *
	 * @var PriceCalculator
	 */
	private $prices;

	/**
	 * Holds written while validating an add-to-cart request, by period key, until the line is
	 * added: the hold, and the line's quantity before (null for a new line).
	 *
	 * @var array<string, array{booking: Booking, previous: int|null}>
	 */
	private $pending = array();

	/**
	 * Classic cart quantity changes whose hold was written during validation, by cart item key,
	 * until the change is applied: the hold ID and the old quantity.
	 *
	 * @var array<string, array{id: int, previous: int}>
	 */
	private $pending_quantities = array();

	/**
	 * Cart item keys whose hold was checked or renewed in this request.
	 *
	 * @var array<string, true>
	 */
	private $renewed = array();

	/**
	 * Create the cart integration.
	 *
	 * @param HoldService     $holds  Holds.
	 * @param PriceCalculator $prices Prices.
	 */
	public function __construct( HoldService $holds, PriceCalculator $prices ) {
		$this->holds  = $holds;
		$this->prices = $prices;
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		add_filter( 'rentpilot_can_add_to_cart', array( $this, 'has_period_input' ) );
		add_filter( 'rentpilot_booking_form_can_submit', '__return_true' );

		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart' ), 99, 3 );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'add_cart_item_data' ), 10, 2 );
		add_action( 'woocommerce_add_to_cart', array( $this, 'attach_hold' ), 10, 6 );

		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'renew_holds' ) );
		add_filter( 'woocommerce_update_cart_validation', array( $this, 'validate_quantity_update' ), 99, 4 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'quantity_updated' ), 10, 4 );
		add_action( 'woocommerce_remove_cart_item', array( $this, 'release_line' ), 10, 2 );
		add_action( 'woocommerce_cart_item_restored', array( $this, 'restore_line' ), 10, 2 );
		add_action( 'woocommerce_before_cart_emptied', array( $this, 'release_all' ) );
		add_action( 'shutdown', array( $this, 'undo_unused_holds' ) );

		add_action( 'woocommerce_check_cart_items', array( $this, 'check_holds' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'check_holds_before_checkout' ), 10, 2 );

		add_action( 'woocommerce_before_calculate_totals', array( $this, 'set_prices' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_price_rows' ), 10, 3 );
	}

	/**
	 * Whether the add-to-cart request carries a rental period. The full check runs in validate_add_to_cart().
	 *
	 * @param bool $allowed Allowed so far.
	 * @return bool
	 */
	public function has_period_input( $allowed ) {
		return $allowed || null !== self::period_input();
	}

	/**
	 * Check the requested period and hold its items before the rental goes into the cart.
	 * Adding the same product for the same period again raises the quantity of that line.
	 *
	 * @param bool       $passed     Whether the item passed validation so far.
	 * @param int|string $product_id Product ID.
	 * @param int|string $quantity   Quantity added.
	 * @return bool
	 */
	public function validate_add_to_cart( $passed, $product_id, $quantity = 1 ) {
		$product = wc_get_product( absint( $product_id ) );
		$input   = self::period_input();
		if ( ! $passed || ! $product instanceof RentalProduct || null === $input ) {
			return $passed;
		}

		$extras   = Extras::selection( RentalSettings::get( $product ), $input['extras'] );
		$existing = $this->find_line( $product->get_id(), $input['start'], $input['end'], $extras );
		$qty      = absint( $quantity ) + ( null === $existing ? 0 : $existing->qty() );
		$result   = $this->hold( $product, $input['start'], $input['end'], $qty, null === $existing ? 0 : $existing->hold_id(), $extras );

		$booking = $result->booking();
		if ( ! $result->is_held() || null === $booking ) {
			foreach ( $result->errors() as $message ) {
				wc_add_notice( $message, 'error' );
			}
			return false;
		}

		$this->pending[ self::period_key( $product->get_id(), $input['start'], $input['end'], $extras ) ] = array(
			'booking'  => $booking,
			'previous' => null === $existing ? null : $existing->qty(),
		);
		return $passed;
	}

	/**
	 * Store the period and the chosen extras on the cart item; both are part of the item key.
	 * Other plugins' data on the item (such as product add-ons) is left as it is.
	 *
	 * @param array<string, mixed> $data       Cart item data.
	 * @param int|string           $product_id Product ID.
	 * @return array<string, mixed>
	 */
	public function add_cart_item_data( $data, $product_id ) {
		$input   = self::period_input();
		$product = wc_get_product( absint( $product_id ) );
		if ( null !== $input && $product instanceof RentalProduct ) {
			$data                           = (array) $data;
			$data[ RentalLine::PERIOD_KEY ] = RentalLine::period_data( $input['start'], $input['end'] );
			$extras                         = Extras::selection( RentalSettings::get( $product ), $input['extras'] );
			if ( array() !== $extras ) {
				$data[ RentalLine::EXTRAS_KEY ] = $extras;
			}
		}
		return $data;
	}

	/**
	 * Attach the hold made during validation to the cart line that was added.
	 *
	 * @param string               $key          Cart item key.
	 * @param int                  $product_id   Product ID.
	 * @param int                  $quantity     Quantity added.
	 * @param int                  $variation_id Variation ID.
	 * @param array<string, mixed> $variation    Variation attributes.
	 * @param mixed                $data         Cart item data.
	 */
	public function attach_hold( $key, $product_id, $quantity, $variation_id, $variation, $data ): void {
		unset( $quantity, $variation_id, $variation );
		$period = is_array( $data ) ? ( $data[ RentalLine::PERIOD_KEY ] ?? null ) : null;
		if ( ! is_array( $period ) ) {
			return;
		}

		$period_key = self::period_key( (int) $product_id, (string) $period['start'], (string) $period['end'], Extras::keys( $data[ RentalLine::EXTRAS_KEY ] ?? array() ) );
		$cart       = self::cart();
		if ( null !== $cart && isset( $this->pending[ $period_key ], $cart->cart_contents[ $key ] ) ) {
			$cart->cart_contents[ $key ][ RentalLine::HOLD_KEY ] = self::hold_data( $this->pending[ $period_key ]['booking'] );
			$this->renewed[ $key ]                               = true;
			unset( $this->pending[ $period_key ] );
		}
	}

	/**
	 * Keep the holds of an active cart alive: a hold past half its time is renewed. A rental
	 * that can no longer be held (taken by someone else, or its pickup time passed) is removed
	 * from the cart with a notice.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function renew_holds( $cart ): void {
		$this->release_orphans( $cart );
		if ( $this->refresh( $cart, false ) ) {
			// Saves the changed lines to the session.
			$cart->calculate_totals();
		}
	}

	/**
	 * Classic cart: refuse a quantity that is not free for the line's period.
	 *
	 * @param bool       $passed   Whether the update passed validation so far.
	 * @param string     $key      Cart item key.
	 * @param mixed      $values   Cart item.
	 * @param int|string $quantity New quantity.
	 * @return bool
	 */
	public function validate_quantity_update( $passed, $key, $values, $quantity ) {
		$line = is_array( $values ) ? RentalLine::from_cart_item( $values ) : null;
		if ( ! $passed || null === $line || absint( $quantity ) < 1 || absint( $quantity ) === $line->qty() ) {
			return $passed;
		}

		$result  = $this->hold( $line->product(), $line->start(), $line->end(), absint( $quantity ), $line->hold_id(), $line->extras() );
		$booking = $result->booking();
		if ( ! $result->is_held() || null === $booking ) {
			foreach ( $result->errors() as $message ) {
				/* translators: 1: product name, 2: reason. */
				wc_add_notice( sprintf( __( '%1$s: %2$s', 'rentpilot' ), $line->product()->get_name(), $message ), 'error' );
			}
			return false;
		}

		$cart = self::cart();
		if ( null !== $cart && isset( $cart->cart_contents[ $key ] ) ) {
			$cart->cart_contents[ $key ][ RentalLine::HOLD_KEY ] = self::hold_data( $booking );
			$this->renewed[ (string) $key ]                      = true;
			$this->pending_quantities[ (string) $key ]           = array(
				'id'       => $booking->id,
				'previous' => $line->qty(),
			);
		}
		return $passed;
	}

	/**
	 * Hold the new quantity of a line (Cart block and other Store API updates). When it is not
	 * free any more, the old quantity is put back.
	 *
	 * @param string   $key          Cart item key.
	 * @param int      $quantity     New quantity.
	 * @param int      $old_quantity Old quantity.
	 * @param \WC_Cart $cart         Cart.
	 */
	public function quantity_updated( $key, $quantity, $old_quantity, $cart ): void {
		unset( $this->pending_quantities[ $key ] );
		$item = $cart->cart_contents[ $key ] ?? null;
		$line = is_array( $item ) ? RentalLine::from_cart_item( $item ) : null;
		if ( null === $line || isset( $this->renewed[ $key ] ) || (int) $quantity === (int) $old_quantity ) {
			return;
		}
		// Adding the same period again: validation already held the new quantity.
		if ( isset( $this->pending[ self::period_key( $line->product()->get_id(), $line->start(), $line->end(), $line->stored_extras() ) ] ) ) {
			return;
		}

		$result  = $this->hold( $line->product(), $line->start(), $line->end(), $line->qty(), $line->hold_id(), $line->extras() );
		$booking = $result->booking();
		if ( $result->is_held() && null !== $booking ) {
			$cart->cart_contents[ $key ][ RentalLine::HOLD_KEY ] = self::hold_data( $booking );
			$this->renewed[ $key ]                               = true;
			return;
		}

		$cart->cart_contents[ $key ]['quantity'] = max( 1, (int) $old_quantity );
		foreach ( $result->errors() as $message ) {
			/* translators: 1: product name, 2: reason. */
			wc_add_notice( sprintf( __( '%1$s: %2$s', 'rentpilot' ), $line->product()->get_name(), $message ), 'error' );
		}
	}

	/**
	 * Free the hold of a line that is removed from the cart.
	 *
	 * @param string   $key  Cart item key.
	 * @param \WC_Cart $cart Cart.
	 */
	public function release_line( $key, $cart ): void {
		$item = $cart->cart_contents[ $key ] ?? null;
		$line = is_array( $item ) ? RentalLine::from_cart_item( $item ) : null;
		if ( null !== $line ) {
			$this->holds->release_hold( $line->hold_id() );
		}
	}

	/**
	 * Hold the items again for a line the customer put back ("Undo" after removing it).
	 *
	 * @param string   $key  Cart item key.
	 * @param \WC_Cart $cart Cart.
	 */
	public function restore_line( $key, $cart ): void {
		$item = $cart->cart_contents[ $key ] ?? null;
		$line = is_array( $item ) ? RentalLine::from_cart_item( $item ) : null;
		if ( null === $line ) {
			return;
		}
		$result  = $this->hold( $line->product(), $line->start(), $line->end(), $line->qty(), $line->hold_id(), $line->extras() );
		$booking = $result->booking();
		if ( $result->is_held() && null !== $booking ) {
			$cart->cart_contents[ $key ][ RentalLine::HOLD_KEY ] = self::hold_data( $booking );
			$this->renewed[ $key ]                               = true;
			return;
		}
		$this->remove_line( $cart, (string) $key, $line, $result );
	}

	/**
	 * Free the holds of every line when the cart is emptied. Holds that became reservations of
	 * an order are not touched.
	 */
	public function release_all(): void {
		$cart = self::cart();
		if ( null === $cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			$line = RentalLine::from_cart_item( (array) $item );
			if ( null !== $line ) {
				$this->holds->release_hold( $line->hold_id() );
			}
		}
	}

	/**
	 * End of the request: a hold written for an add-to-cart or quantity change that WooCommerce
	 * (or another plugin) refused after our check is freed, or set back to the line's quantity.
	 */
	public function undo_unused_holds(): void {
		foreach ( $this->pending as $pending ) {
			if ( null === $pending['previous'] ) {
				$this->holds->release_hold( $pending['booking']->id );
			} else {
				$this->holds->set_hold_quantity( $pending['booking']->id, $pending['previous'] );
			}
		}
		foreach ( $this->pending_quantities as $pending ) {
			$this->holds->set_hold_quantity( $pending['id'], $pending['previous'] );
		}
		$this->pending            = array();
		$this->pending_quantities = array();
	}

	/**
	 * Cart and checkout pages, and the Store API's cart validation (Checkout block): make sure
	 * every rental is still held and allowed.
	 */
	public function check_holds(): void {
		$cart = self::cart();
		if ( null !== $cart && $this->refresh( $cart, true ) ) {
			$cart->calculate_totals();
		}
	}

	/**
	 * Right before a classic checkout creates the order: renew every hold so the order can be placed.
	 *
	 * @param array<string, mixed> $data   Posted checkout data.
	 * @param \WP_Error            $errors Checkout errors.
	 */
	public function check_holds_before_checkout( $data, $errors ): void {
		unset( $data, $errors );
		$this->check_holds();
	}

	/**
	 * Price each rental line for its period: the item price is the line's rental price plus its
	 * extras, divided by its quantity (the calculator rounds per item, so this is exact).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function set_prices( $cart ): void {
		foreach ( $cart->get_cart() as $item ) {
			$line  = RentalLine::from_cart_item( (array) $item );
			$quote = null === $line ? null : $this->line_quote( $line );
			if ( null !== $line && null !== $quote ) {
				$line->product()->set_price( (string) ( $quote->price() / $line->qty() ) );
			}
		}
	}

	/**
	 * Quote of a cart line, with its extras; null when its period is no longer valid.
	 *
	 * @param RentalLine $line Line.
	 * @return \RentPilot\Rental\Quote|null
	 */
	private function line_quote( RentalLine $line ): ?\RentPilot\Rental\Quote {
		$period = $line->period();
		return null === $period ? null : $this->prices->quote( $line->settings(), $period->minutes(), $line->qty(), $period, $line->extras() );
	}

	/**
	 * Show the pickup and return under the product name in the cart, checkout and mini cart.
	 *
	 * @param array<int, array<string, mixed>> $item_data Item data rows.
	 * @param mixed                            $item      Cart item.
	 * @return array<int, array<string, mixed>>
	 */
	public function item_data( $item_data, $item ) {
		$line = is_array( $item ) ? RentalLine::from_cart_item( $item ) : null;
		if ( null === $line ) {
			return $item_data;
		}

		$item_data = (array) $item_data;
		foreach ( PeriodText::rows( $line->start(), $line->end(), $line->uses_time() ) as $row ) {
			$item_data[] = array(
				'key'   => $row['label'],
				'value' => $row['value'],
			);
		}
		return array_merge( $item_data, $this->price_rows( $line ) );
	}

	/**
	 * Keep the price rows of a rental line (long rental discount, adjustments for the dates
	 * rented, extras) on its order item, as shown at checkout, so orders and emails show them
	 * too; and a copy of its extras (see OrderBookings::META_EXTRAS), so later changes to the
	 * product do not change the order.
	 *
	 * @param mixed  $item   Order item.
	 * @param string $key    Cart item key.
	 * @param mixed  $values Cart item.
	 */
	public function add_price_rows( $item, $key, $values ): void {
		unset( $key );
		$line = is_array( $values ) ? RentalLine::from_cart_item( $values ) : null;
		if ( null === $line || ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}
		$rows = $this->price_rows( $line, false );
		if ( array() !== $rows ) {
			$item->add_meta_data( OrderBookings::META_PRICE_ROWS, $rows, true );
		}
		$quote  = $this->line_quote( $line );
		$extras = null === $quote ? array() : self::extras_snapshot( $quote, $line->qty() );
		if ( array() !== $extras ) {
			$item->add_meta_data( OrderBookings::META_EXTRAS, $extras, true );
		}
	}

	/**
	 * The extras of a quote as kept on an order item: key, name, price of one, quantity, total
	 * and the add-on's details (`meta`, such as the unit price and how it is charged).
	 *
	 * @param \RentPilot\Rental\Quote $quote Quote.
	 * @param int                     $qty   Items rented.
	 * @return list<array{key: string, label: string, amount: float, qty: int, total: float, meta: array<string, scalar>}>
	 */
	public static function extras_snapshot( \RentPilot\Rental\Quote $quote, int $qty ): array {
		$extras = array();
		foreach ( $quote->extras() as $extra ) {
			$meta     = (array) ( $extra['meta'] ?? array() );
			$extras[] = array(
				'key'    => $extra['key'],
				'label'  => isset( $meta['name'] ) && is_string( $meta['name'] ) && '' !== $meta['name'] ? $meta['name'] : $extra['label'],
				'amount' => $extra['amount'],
				'qty'    => max( 1, $qty ),
				'total'  => round( $extra['amount'] * max( 1, $qty ), wc_get_price_decimals() ),
				'meta'   => $meta,
			);
		}
		return $extras;
	}

	/**
	 * The long rental discount, adjustments for the dates rented (such as a weekend surcharge),
	 * the extras and the security deposit of a cart line, when filters set them
	 * (`rentpilot_length_discount`, `rentpilot_price_adjustments`, `rentpilot_extra_lines`,
	 * `rentpilot_deposit`), so customers see them with the item. A deposit itself stays a fee in
	 * the totals; the extras are part of the line price.
	 *
	 * @param RentalLine $line         Rental line.
	 * @param bool       $with_deposit Whether to add the deposit row.
	 * @return list<array{key: string, value: string}>
	 */
	private function price_rows( RentalLine $line, bool $with_deposit = true ): array {
		$quote = $this->line_quote( $line );
		if ( null === $quote ) {
			return array();
		}

		$rows = array();
		if ( $quote->discount() > 0 || array() !== $quote->adjustments() || array() !== $quote->extras() ) {
			$product = $line->product();
			$summary = new QuoteSummary(
				static function ( float $price ) use ( $product ): float {
					$args = array( 'price' => $price );
					$cart = self::cart();
					return (float) ( null !== $cart && $cart->display_prices_including_tax()
						? wc_get_price_including_tax( $product, $args )
						: wc_get_price_excluding_tax( $product, $args ) );
				},
				array( self::class, 'plain_price' ),
				wc_get_price_decimals()
			);
			foreach ( $summary->lines( $quote, (string) ( $line->settings()['pricing']['base_unit'] ?? 'day' ), $line->qty() ) as $summary_line ) {
				if ( 'discount' === $summary_line['type'] ) {
					$rows[] = array(
						'key'   => __( 'Long rental discount', 'rentpilot' ),
						/* translators: 1: discount percentage, 2: discount amount, such as "-£2". */
						'value' => sprintf( __( '%1$s%% (%2$s)', 'rentpilot' ), QuoteSummary::number( $quote->discount() ), $summary_line['amount']['formatted'] ),
					);
				} elseif ( 'adjustment' === $summary_line['type'] ) {
					$rows[] = array(
						'key'   => $summary_line['label'],
						'value' => self::signed( $summary_line['amount']['amount'], $summary_line['amount']['formatted'] ),
					);
				} elseif ( 'extra' === $summary_line['type'] ) {
					$rows[] = array(
						'key'   => $summary_line['label'],
						'value' => $summary_line['amount']['formatted'],
					);
				}
			}
		}
		if ( $with_deposit && $quote->deposit() > 0 ) {
			$rows[] = array(
				'key'   => __( 'Security deposit', 'rentpilot' ),
				/* translators: %s: deposit amount. */
				'value' => sprintf( __( '%s (refundable, added to the totals)', 'rentpilot' ), self::plain_price( $quote->deposit() ) ),
			);
		}
		return $rows;
	}

	/**
	 * A formatted amount with a plus sign when it is positive, so a surcharge reads "+£6".
	 *
	 * @param float  $amount    Amount.
	 * @param string $formatted Formatted amount.
	 * @return string
	 */
	private static function signed( float $amount, string $formatted ): string {
		/* translators: %s: amount added to the price, such as "£6". */
		return $amount > 0 ? sprintf( _x( '+%s', 'price surcharge', 'rentpilot' ), $formatted ) : $formatted;
	}

	/**
	 * An amount as plain text in the store currency format, for item data rows.
	 *
	 * @param float $amount   Amount.
	 * @param int   $decimals Decimals to show; below 0 for the store's.
	 * @return string
	 */
	public static function plain_price( float $amount, int $decimals = -1 ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, $decimals >= 0 ? array( 'decimals' => $decimals ) : array() ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Check the holds of a cart against the bookings table and renew them, removing rentals that
	 * can no longer be held.
	 *
	 * @param \WC_Cart $cart  Cart.
	 * @param bool     $force Check every line again (rules and availability), not only holds past half their time.
	 * @return bool Whether the cart changed.
	 */
	private function refresh( \WC_Cart $cart, bool $force ): bool {
		$changed   = false;
		$threshold = new \DateTimeImmutable( '@' . ( time() + (int) floor( HoldService::hold_minutes() * 60 / 2 ) ) );

		foreach ( $cart->get_cart() as $key => $item ) {
			$line = RentalLine::from_cart_item( (array) $item );
			if ( null === $line || isset( $this->renewed[ $key ] ) ) {
				continue;
			}
			if ( ! $force && $this->holds->is_current( $line->hold_id(), $line->product()->get_id(), $threshold ) ) {
				continue;
			}

			$result  = $this->hold( $line->product(), $line->start(), $line->end(), $line->qty(), $line->hold_id(), $line->extras() );
			$booking = $result->booking();
			if ( $result->is_held() && null !== $booking ) {
				$this->renewed[ $key ] = true;
				if ( $booking->id !== $line->hold_id() ) {
					$cart->cart_contents[ $key ][ RentalLine::HOLD_KEY ] = self::hold_data( $booking );
					$changed = true;
				}
				continue;
			}

			$this->remove_line( $cart, (string) $key, $line, $result );
			$changed = true;
		}
		return $changed;
	}

	/**
	 * Remove a rental that can no longer be held, and tell the customer why.
	 *
	 * @param \WC_Cart   $cart   Cart.
	 * @param string     $key    Cart item key.
	 * @param RentalLine $line   Line.
	 * @param HoldResult $result Failed hold.
	 */
	private function remove_line( \WC_Cart $cart, string $key, RentalLine $line, HoldResult $result ): void {
		$reasons = $result->errors();
		$reason  = array() === $reasons ? __( 'This item is not available for the chosen period.', 'rentpilot' ) : (string) reset( $reasons );

		// Our own hold is gone with the line; do not keep it in the "undo" copy of the item.
		unset( $cart->cart_contents[ $key ][ RentalLine::HOLD_KEY ] );
		$this->holds->release_hold( $line->hold_id() );
		$cart->set_quantity( $key, 0, false );

		wc_add_notice(
			sprintf(
				/* translators: 1: product name, 2: reason, such as "This item is not available for the chosen period." */
				__( '%1$s was removed from your cart. %2$s', 'rentpilot' ),
				$line->product()->get_name(),
				$reason
			),
			'error'
		);
	}

	/**
	 * Release the holds of this shopper that no cart line refers to, such as the hold of a
	 * parallel add-to-cart request whose cart line was overwritten. Done at most once every
	 * HoldService::ORPHAN_SECONDS per session, so a page load costs no query most of the time.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	private function release_orphans( \WC_Cart $cart ): void {
		$session = function_exists( 'WC' ) ? WC()->session : null;
		$owner   = self::owner();
		if ( '' === $owner || ! $session instanceof \WC_Session_Handler || ! $session->has_session() ) {
			return;
		}
		$now  = time();
		$last = (int) $session->get( self::ORPHANS_CHECKED, 0 );
		if ( $last > $now - HoldService::ORPHAN_SECONDS && $last <= $now ) {
			return;
		}
		$session->set( self::ORPHANS_CHECKED, $now );
		$this->holds->release_orphans( $owner, self::line_holds( $cart ), new \DateTimeImmutable( '@' . $now ) );
	}

	/**
	 * Check a rental and hold it, within the most rentals one cart may hold.
	 *
	 * @param RentalProduct $product Product.
	 * @param string        $start   Start input.
	 * @param string        $end     End input.
	 * @param int           $qty     Quantity.
	 * @param int           $hold_id Current hold, 0 for none.
	 * @param string[]      $extras  Extra keys of the line.
	 * @return HoldResult
	 */
	private function hold( RentalProduct $product, string $start, string $end, int $qty, int $hold_id, array $extras ): HoldResult {
		$cart = self::cart();
		return $this->holds->hold_in_cart(
			self::owner(),
			self::max_holds(),
			null === $cart ? array() : self::line_holds( $cart ),
			$product->get_id(),
			RentalSettings::get( $product ),
			BookingRules::for_product( $product ),
			$start,
			$end,
			$qty,
			$hold_id,
			new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ),
			$extras
		);
	}

	/**
	 * Most rentals one cart may hold at a time. Each rental in a cart keeps its items from other
	 * customers until the hold expires, so one shopper cannot block a whole stock (since 1.1.0).
	 *
	 * @return int
	 */
	public static function max_holds(): int {
		/**
		 * Filters how many rentals (cart lines) one cart, that is one shopper's session, may hold
		 * at a time. Adding one more shows an error and holds nothing.
		 *
		 * @since 1.1.0
		 *
		 * @param int $rentals Rentals. Default 5.
		 */
		return max( 1, (int) apply_filters( 'rentpilot_max_holds_per_session', self::MAX_HOLDS ) );
	}

	/**
	 * Owner key of the current shopper's session, written on their cart holds (since 1.1.0).
	 *
	 * @return string Empty without a session.
	 */
	private static function owner(): string {
		$session = function_exists( 'WC' ) ? WC()->session : null;
		return $session instanceof \WC_Session ? HoldService::owner_key( (string) $session->get_customer_id() ) : '';
	}

	/**
	 * Hold IDs of a cart's rental lines.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return int[]
	 */
	private static function line_holds( \WC_Cart $cart ): array {
		$ids = array();
		foreach ( $cart->get_cart() as $item ) {
			$line = RentalLine::from_cart_item( (array) $item );
			if ( null !== $line && $line->hold_id() > 0 ) {
				$ids[] = $line->hold_id();
			}
		}
		return $ids;
	}

	/**
	 * The cart line of a product, period and extras, if there is one.
	 *
	 * @param int      $product_id Product ID.
	 * @param string   $start      Start input.
	 * @param string   $end        End input.
	 * @param string[] $extras     Extra keys, as stored on the line.
	 * @return RentalLine|null
	 */
	private function find_line( int $product_id, string $start, string $end, array $extras ): ?RentalLine {
		$cart = self::cart();
		if ( null === $cart ) {
			return null;
		}
		foreach ( $cart->get_cart() as $item ) {
			$line = RentalLine::from_cart_item( (array) $item );
			if ( null !== $line && $line->product()->get_id() === $product_id && $line->start() === $start && $line->end() === $end && $line->stored_extras() === $extras ) {
				return $line;
			}
		}
		return null;
	}

	/**
	 * Cart item data of a hold. Only the ID: the expiry lives in the bookings table, so renewing a
	 * hold does not change the cart (and its hash, which checkout uses to resume an unpaid order).
	 *
	 * @param Booking $booking Hold.
	 * @return array{id: int}
	 */
	private static function hold_data( Booking $booking ): array {
		return array( 'id' => $booking->id );
	}

	/**
	 * The session cart, null when there is none (admin, cron, REST requests without a cart).
	 *
	 * @return \WC_Cart|null
	 */
	private static function cart(): ?\WC_Cart {
		/**
		 * WooCommerce only creates the cart on the frontend.
		 *
		 * @var \WC_Cart|null $cart
		 */
		$cart = WC()->cart;
		return $cart instanceof \WC_Cart ? $cart : null;
	}

	/**
	 * Key of a product, period and extras.
	 *
	 * @param int      $product_id Product ID.
	 * @param string   $start      Start input.
	 * @param string   $end        End input.
	 * @param string[] $extras     Extra keys, as stored on the line.
	 * @return string
	 */
	private static function period_key( int $product_id, string $start, string $end, array $extras ): string {
		return $product_id . '|' . $start . '|' . $end . '|' . implode( ',', $extras );
	}

	/**
	 * The rental period posted with an add-to-cart request by the booking form, or null.
	 *
	 * Only POST requests count, so a plain link cannot put a rental in a cart and hold its items.
	 * Like WooCommerce's own add-to-cart form, the booking form has no nonce, so it works for guests
	 * and on cached product pages; these fields are read the same way WooCommerce reads
	 * `add-to-cart`. The request only creates a short cart hold for the shopper's own cart: it is
	 * limited by availability, expires after WooCommerce's "Hold stock (minutes)" and is deleted by
	 * the hourly cleanup.
	 *
	 * The chosen extras (`rentpilot_extras[]`) come with it; they are checked against the
	 * product's extras before use.
	 *
	 * @return array{start: string, end: string, extras: list<string>}|null
	 */
	private static function period_input(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- See above: like WooCommerce's add-to-cart form, it has no nonce.
		$start  = isset( $_POST['rentpilot_start'] ) ? sanitize_text_field( wp_unslash( $_POST['rentpilot_start'] ) ) : '';
		$end    = isset( $_POST['rentpilot_end'] ) ? sanitize_text_field( wp_unslash( $_POST['rentpilot_end'] ) ) : '';
		$extras = isset( $_POST['rentpilot_extras'] ) && is_array( $_POST['rentpilot_extras'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['rentpilot_extras'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $start || '' === $end ) {
			return null;
		}
		return array(
			'start'  => $start,
			'end'    => $end,
			'extras' => Extras::keys( $extras ),
		);
	}
}
