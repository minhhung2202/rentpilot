<?php
/**
 * Rentals box on the order screen.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Order\RentalActions;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\LifecycleException;

defined( 'ABSPATH' ) || exit;

// Exception messages here are sent as JSON and shown with textContent, or added as order notes
// (escaped when printed), never echoed as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Adds a "Rentals" box to the order edit screen (HPOS and posts storage) where the merchant
 * records pickups and returns and settles deposits. Actions are sent with AJAX, like
 * WooCommerce's own refund button, so they never save half-edited order fields.
 */
final class OrderRentalsBox {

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
	 * Box markup.
	 *
	 * @var OrderRentalsView
	 */
	private $view;

	/**
	 * Create the box.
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
		add_action( 'add_meta_boxes', array( $this, 'add_box' ), 30, 2 );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Add the box to orders that have rental items.
	 *
	 * @param string $screen_id    Screen ID.
	 * @param mixed  $post_or_order Post (posts storage) or order (HPOS).
	 */
	public function add_box( $screen_id, $post_or_order = null ): void {
		if ( self::screen_id() !== $screen_id ) {
			return;
		}
		$order = self::order( $post_or_order );
		if ( null === $order || array() === RentalItem::all( $order ) ) {
			return;
		}

		// The box is added before the page header prints, so its assets can be queued here:
		// only on order screens that show the box (not the HPOS orders list).
		$this->enqueue();

		add_meta_box(
			'rentpilot-order-rentals',
			__( 'Rentals', 'rentpilot' ),
			array( $this, 'render' ),
			$screen_id,
			'normal',
			'high'
		);
	}

	/**
	 * Print the box.
	 *
	 * @param mixed $post_or_order Post (posts storage) or order (HPOS).
	 */
	public function render( $post_or_order ): void {
		$order = self::order( $post_or_order );
		if ( null !== $order ) {
			$this->view->render( $order );
		}
	}

	/**
	 * Load the box script and style.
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
					'cancel'  => __( 'Cancel this rental? Its items become free for other customers. Refund any money yourself with the Refund button.', 'rentpilot' ),
					/* translators: %s: amount. */
					'settle'  => __( 'Settle this return and refund %s to the customer?', 'rentpilot' ),
					'failed'  => __( 'The request failed. Reload the page and try again.', 'rentpilot' ),
					'working' => __( 'Saving…', 'rentpilot' ),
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
				case 'undo_pick_up':
					$this->actions->undo_pick_up( $rental );
					break;
				case 'return':
					$this->actions->return_items( $rental, self::posted_time( 'time' ) );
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
	 * A posted `datetime-local` value in the store's timezone, or now when empty.
	 *
	 * @param string $key Field.
	 * @return \DateTimeImmutable UTC.
	 * @throws LifecycleException When the value cannot be read.
	 */
	private static function posted_time( string $key ): \DateTimeImmutable {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle().
		$value = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		if ( '' === $value ) {
			return RentalActions::now();
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $value, wp_timezone() );
		if ( false === $time ) {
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

	/**
	 * The order of a meta box callback argument.
	 *
	 * @param mixed $post_or_order Post or order.
	 * @return \WC_Order|null
	 */
	private static function order( $post_or_order ): ?\WC_Order {
		$order = $post_or_order instanceof \WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		return $order instanceof \WC_Order ? $order : null;
	}
}
