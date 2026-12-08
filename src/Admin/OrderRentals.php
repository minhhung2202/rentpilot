<?php
/**
 * Rental status and actions in the order items table.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Order\OrderBookings;
use RentPilot\Order\RentalActions;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\LifecycleException;

defined( 'ABSPATH' ) || exit;

// Exception messages here are sent as JSON and shown with textContent, or added as order notes
// (escaped when printed), never echoed as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Shows the status of each rental line in the order items table (HPOS and posts storage), with
 * the steps that fit it: record pickups and returns and settle deposits. Actions are sent with
 * AJAX, like WooCommerce's own refund button, so they never save half-edited order fields.
 */
final class OrderRentals {

	/**
	 * AJAX action and nonce action.
	 */
	const ACTION = 'rentpilot_rental_action';

	/**
	 * Rental actions.
	 *
	 * @var RentalActions
	 */
	private $actions;

	/**
	 * Rental markup.
	 *
	 * @var OrderRentalsView
	 */
	private $view;

	/**
	 * Create the order screen integration.
	 *
	 * @param RentalActions $actions Rental actions.
	 */
	public function __construct( RentalActions $actions ) {
		$this->actions = $actions;
		$this->view    = new OrderRentalsView( $actions );
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'maybe_enqueue' ), 30 );
		add_action( 'woocommerce_before_order_itemmeta', array( $this, 'render_status' ), 10, 2 );
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'render_item' ), 10, 2 );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Queue the assets on the order edit screen. `add_meta_boxes` runs before the page header
	 * prints on both order storages; no box is added. The assets load on every order (not only
	 * those with rentals at page load) because WooCommerce can re-render the items with AJAX.
	 *
	 * @param string $screen_id Screen ID.
	 */
	public function maybe_enqueue( $screen_id ): void {
		if ( self::screen_id() === $screen_id ) {
			$this->enqueue();
		}
	}

	/**
	 * Print the status and steps of a rental line under its item meta. Also runs when
	 * WooCommerce reloads the items table with AJAX; other lines (and shipping lines, which fire
	 * the same hook) are skipped.
	 *
	 * @param int   $item_id Item ID.
	 * @param mixed $item    Order item.
	 */
	public function render_item( $item_id, $item ): void {
		$rental = self::rental( $item_id, $item );
		if ( null !== $rental ) {
			$this->view->render_item( $rental );
		}
	}

	/**
	 * Print the status mark of a rental line beside its name.
	 *
	 * @param int   $item_id Item ID.
	 * @param mixed $item    Order item.
	 */
	public function render_status( $item_id, $item ): void {
		$rental = self::rental( $item_id, $item );
		if ( null !== $rental ) {
			$this->view->render_status( $rental );
		}
	}

	/**
	 * The rental item of an items table row; null for other lines.
	 *
	 * @param mixed $item_id Item ID.
	 * @param mixed $item    Order item.
	 * @return RentalItem|null
	 */
	private static function rental( $item_id, $item ): ?RentalItem {
		if ( ! $item instanceof \WC_Order_Item_Product || '' === (string) $item->get_meta( OrderBookings::META_START ) ) {
			return null;
		}
		$order = wc_get_order( $item->get_order_id() );
		return $order instanceof \WC_Order ? RentalItem::find( $order, (int) $item_id ) : null;
	}

	/**
	 * Load the script and style.
	 */
	private function enqueue(): void {
		wp_enqueue_style( 'rentpilot-admin-order', RENTPILOT_URL . 'assets/css/admin-order-rentals.css', array(), RENTPILOT_VERSION );
		wp_enqueue_script( 'rentpilot-admin-order', RENTPILOT_URL . 'assets/js/admin-order-rentals.js', array( 'wp-a11y' ), RENTPILOT_VERSION, true );
		wp_localize_script(
			'rentpilot-admin-order',
			'rentpilotOrderRentals',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'action'   => self::ACTION,
				'nonce'    => wp_create_nonce( self::ACTION ),
				'money'    => array(
					'decimals' => wc_get_price_decimals(),
					'decimal'  => wc_get_price_decimal_separator(),
					'thousand' => wc_get_price_thousand_separator(),
					'format'   => html_entity_decode( get_woocommerce_price_format(), ENT_QUOTES, 'UTF-8' ),
				),
				'messages' => array(
					'cancel'  => __( "Cancel this rental and email the customer? Its items become free for other customers and no money is refunded.\n\nRefunding the customer? Use the Refund button instead: it frees the items too. Use Cancel rental only to keep the money (no-show, cancellation fee).", 'rentpilot' ),
					/* translators: %s: amount. */
					'settle'  => __( 'Settle this return and refund %s to the customer?', 'rentpilot' ),
					'failed'  => __( 'The request failed. Reload the page and try again.', 'rentpilot' ),
					'working' => __( 'Saving…', 'rentpilot' ),
					'editing' => __( 'Save or cancel your changes to the order items first.', 'rentpilot' ),
					'time'    => __( 'Enter a complete date and time within the allowed range.', 'rentpilot' ),
				),
			)
		);
	}

	/**
	 * AJAX: run one action on one rental item.
	 *
	 * @throws LifecycleException Caught here and sent back as the error message.
	 */
	public function handle(): void {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change orders.', 'rentpilot' ) ), 403 );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$item_id  = isset( $_POST['item_id'] ) ? absint( wp_unslash( $_POST['item_id'] ) ) : 0;
		$op       = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$order    = wc_get_order( $order_id );
		$rental   = $order instanceof \WC_Order ? RentalItem::find( $order, $item_id ) : null;
		if ( null === $rental ) {
			wp_send_json_error( array( 'message' => __( 'This rental item was not found.', 'rentpilot' ) ), 404 );
		}

		try {
			switch ( $op ) {
				case 'pick_up':
					$this->actions->pick_up( $rental, self::posted_time( 'time' ) );
					break;
				case 'pick_up_return':
					$this->actions->pick_up_and_return(
						$rental,
						self::required_time( 'time', __( 'Enter the time the items were picked up.', 'rentpilot' ) ),
						self::required_time( 'return_time', __( 'Enter the time the items were returned.', 'rentpilot' ) )
					);
					break;
				case 'undo_pick_up':
					$this->actions->undo_pick_up( $rental );
					break;
				case 'return':
					$this->actions->return_items( $rental, self::posted_time( 'time' ) ?? RentalActions::now() );
					break;
				case 'undo_return':
					$this->actions->undo_return( $rental );
					break;
				case 'settle':
					$this->actions->settle(
						$rental,
						self::posted_amount( 'late_fee' ),
						self::posted_amount( 'damage_fee' ),
						isset( $_POST['damage_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['damage_note'] ) ) : '',
						isset( $_POST['via_gateway'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['via_gateway'] ) )
					);
					break;
				case 'cancel':
					$this->actions->cancel( $rental );
					break;
				case 'request_payment':
					$this->actions->request_payment( $rental, isset( $_POST['email'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['email'] ) ) );
					break;
				default:
					throw new LifecycleException( __( 'Unknown rental action.', 'rentpilot' ) );
			}
		} catch ( LifecycleException $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ), 409 );
		}

		wp_send_json_success();
	}

	/**
	 * A posted `datetime-local` value that must be filled in.
	 *
	 * @param string $key     Field.
	 * @param string $message Error when it is empty.
	 * @return \DateTimeImmutable UTC.
	 * @throws LifecycleException When the value is empty or cannot be read.
	 */
	private static function required_time( string $key, string $message ): \DateTimeImmutable {
		$time = self::posted_time( $key );
		if ( null === $time ) {
			throw new LifecycleException( $message );
		}
		return $time;
	}

	/**
	 * A posted `datetime-local` value in the store's timezone; null when empty.
	 *
	 * @param string $key Field.
	 * @return \DateTimeImmutable|null UTC.
	 * @throws LifecycleException When the value cannot be read.
	 */
	private static function posted_time( string $key ): ?\DateTimeImmutable {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle().
		$value = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		if ( '' === $value ) {
			return null;
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $value, wp_timezone() );
		// Reject values PHP would roll over, such as 2026-02-30T10:00.
		if ( false === $time || $time->format( 'Y-m-d\TH:i' ) !== $value ) {
			throw new LifecycleException( __( 'Enter a valid date and time.', 'rentpilot' ) );
		}
		return $time->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * A posted amount, never below 0.
	 *
	 * @param string $key Field.
	 * @return float
	 */
	private static function posted_amount( string $key ): float {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle().
		$value = isset( $_POST[ $key ] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : '';
		return max( 0.0, (float) $value );
	}

	/**
	 * Order edit screen ID for the active order storage.
	 *
	 * @return string
	 */
	private static function screen_id(): string {
		return (string) wc_get_page_screen_id( 'shop-order' );
	}
}
