<?php
/**
 * Rentals box markup.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Order\RentalActions;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\Booking;
use RentPilot\Rental\Settlement;

defined( 'ABSPATH' ) || exit;

/**
 * Prints one block per rental item: status, times and the next steps. Built from core admin
 * markup (widefat tables, buttons, inline notices, Woo order-status marks). The inputs have no
 * `name`, so saving the order never posts them; the box script sends them with AJAX.
 */
final class OrderRentalsView {

	/**
	 * Rental actions.
	 *
	 * @var RentalActions
	 */
	private $actions;

	/**
	 * Create the view.
	 *
	 * @param RentalActions $actions Rental actions.
	 */
	public function __construct( RentalActions $actions ) {
		$this->actions = $actions;
	}

	/**
	 * Status names.
	 *
	 * @return array<string, string>
	 */
	public static function status_labels(): array {
		return array(
			Booking::STATUS_HOLD      => __( 'In a cart', 'rentpilot' ),
			Booking::STATUS_RESERVED  => __( 'Reserved', 'rentpilot' ),
			Booking::STATUS_PICKED_UP => __( 'Picked up', 'rentpilot' ),
			Booking::STATUS_OVERDUE   => __( 'Overdue', 'rentpilot' ),
			Booking::STATUS_RETURNED  => __( 'Returned', 'rentpilot' ),
			Booking::STATUS_COMPLETED => __( 'Completed', 'rentpilot' ),
			Booking::STATUS_CANCELLED => __( 'Cancelled', 'rentpilot' ),
		);
	}

	/**
	 * Print the box content.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function render( \WC_Order $order ): void {
		foreach ( RentalItem::all( $order ) as $rental ) {
			$booking = $this->actions->booking( $rental );
			printf(
				'<div class="rentpilot-rental" data-order-id="%1$d" data-item-id="%2$d">',
				(int) $order->get_id(),
				(int) $rental->id()
			);
			$this->heading( $rental, $booking );
			echo '<div class="rentpilot-rental__error" role="alert"></div>';

			if ( null === $booking ) {
				echo '<p>' . esc_html__( 'No items are reserved for this line.', 'rentpilot' ) . '</p>';
			} else {
				$this->times( $booking );
				$this->steps( $rental, $booking );
			}
			echo '</div>';
		}
	}

	/**
	 * Product name, quantity and status.
	 *
	 * @param RentalItem   $rental  Rental item.
	 * @param Booking|null $booking Booking.
	 */
	private function heading( RentalItem $rental, ?Booking $booking ): void {
		$marks  = array(
			Booking::STATUS_RESERVED  => 'on-hold',
			Booking::STATUS_PICKED_UP => 'processing',
			Booking::STATUS_OVERDUE   => 'failed',
			Booking::STATUS_RETURNED  => 'pending',
			Booking::STATUS_COMPLETED => 'completed',
			Booking::STATUS_CANCELLED => 'cancelled',
		);
		$labels = self::status_labels();

		echo '<h4>' . esc_html( $rental->item()->get_name() );
		if ( $rental->item()->get_quantity() > 1 ) {
			echo ' &times; ' . esc_html( (string) $rental->item()->get_quantity() );
		}
		if ( null !== $booking ) {
			printf(
				' <mark class="order-status status-%1$s"><span>%2$s</span></mark>',
				esc_attr( $marks[ $booking->status ] ?? 'on-hold' ),
				esc_html( $labels[ $booking->status ] ?? $booking->status )
			);
		}
		echo '</h4>';
	}

	/**
	 * Planned period and actual pickup and return.
	 *
	 * @param Booking $booking Booking.
	 */
	private function times( Booking $booking ): void {
		$rows = array(
			__( 'Planned pickup', 'rentpilot' ) => RentalActions::local( $booking->start ),
			__( 'Planned return', 'rentpilot' ) => RentalActions::local( $booking->end ),
		);
		if ( null !== $booking->picked_up ) {
			$rows[ __( 'Picked up', 'rentpilot' ) ] = RentalActions::local( $booking->picked_up );
		}
		if ( null !== $booking->returned ) {
			$rows[ __( 'Returned', 'rentpilot' ) ] = RentalActions::local( $booking->returned );
		}

		echo '<table class="widefat striped rentpilot-rental__times"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The actions that fit the status.
	 *
	 * @param RentalItem $rental  Rental item.
	 * @param Booking    $booking Booking.
	 */
	private function steps( RentalItem $rental, Booking $booking ): void {
		switch ( $booking->status ) {
			case Booking::STATUS_RESERVED:
				$this->time_field( $rental, 'time', __( 'Pickup time', 'rentpilot' ) );
				echo '<p>';
				$this->button( 'pick_up', __( 'Mark picked up', 'rentpilot' ), true );
				echo ' ';
				$this->button( 'cancel', __( 'Cancel rental', 'rentpilot' ) );
				echo '</p>';
				break;

			case Booking::STATUS_PICKED_UP:
			case Booking::STATUS_OVERDUE:
				$fee = $this->actions->late_fee( $rental, $booking, RentalActions::now() );
				if ( $fee > 0 ) {
					/* translators: %s: late fee. */
					echo '<p>' . wp_kses_post( sprintf( __( 'Late fee if returned now: %s', 'rentpilot' ), $this->money( $rental, $fee ) ) ) . '</p>';
				}
				$this->time_field( $rental, 'time', __( 'Return time', 'rentpilot' ) );
				echo '<p>';
				$this->button( 'return', __( 'Mark returned', 'rentpilot' ), true );
				if ( Booking::STATUS_PICKED_UP === $booking->status ) {
					echo ' ';
					$this->button( 'undo_pick_up', __( 'Undo pickup', 'rentpilot' ) );
				}
				echo '</p>';
				break;

			case Booking::STATUS_RETURNED:
				$this->settle_form( $rental );
				break;

			case Booking::STATUS_COMPLETED:
				$this->summary( $rental );
				break;
		}
	}

	/**
	 * Settlement form of a returned rental.
	 *
	 * @param RentalItem $rental Rental item.
	 */
	private function settle_form( RentalItem $rental ): void {
		$id         = 'rentpilot-' . $rental->id();
		$refundable = $rental->deposit_refundable();
		$late       = $rental->amount( RentalItem::META_LATE_FEE_CALCULATED );
		$settlement = new Settlement( $refundable, $late, 0, wc_get_price_decimals() );
		$order      = $rental->order();

		if ( ! $rental->is_paid() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This order is not paid yet, so there is no deposit to refund: every fee is owed by the customer. Settle after the payment arrives to take the fees from the deposit.', 'rentpilot' ) . '</p></div>';
		}

		echo '<table class="widefat striped rentpilot-rental__settlement"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Deposit paid', 'rentpilot' ) . '</th><td>' . wp_kses_post( $this->money( $rental, $rental->deposit_paid() ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Deposit that can be refunded', 'rentpilot' ) . '</th><td>' . wp_kses_post( $this->money( $rental, $refundable ) ) . '</td></tr>';
		printf(
			'<tr><th scope="row"><label for="%1$s-late">%2$s</label></th><td><input type="number" id="%1$s-late" data-field="late_fee" class="short wc_input_price" min="0" step="any" value="%3$s"> <span class="description">%4$s</span></td></tr>',
			esc_attr( $id ),
			esc_html__( 'Late fee', 'rentpilot' ),
			esc_attr( wc_format_decimal( $late, wc_get_price_decimals() ) ),
			/* translators: %s: calculated late fee. */
			wp_kses_post( sprintf( __( 'Calculated: %s. Lower it to waive part of the fee.', 'rentpilot' ), $this->money( $rental, $late ) ) )
		);
		printf(
			'<tr><th scope="row"><label for="%1$s-damage">%2$s</label></th><td><input type="number" id="%1$s-damage" data-field="damage_fee" class="short wc_input_price" min="0" step="any" value="0"></td></tr>',
			esc_attr( $id ),
			esc_html__( 'Damage fee', 'rentpilot' )
		);
		printf(
			'<tr><th scope="row"><label for="%1$s-note">%2$s</label></th><td><textarea id="%1$s-note" data-field="damage_note" rows="2" class="large-text"></textarea></td></tr>',
			esc_attr( $id ),
			esc_html__( 'Damage note', 'rentpilot' )
		);
		printf(
			'<tr><th scope="row">%1$s</th><td><output data-refund data-deposit="%2$s" data-symbol="%3$s" aria-live="polite">%4$s</output></td></tr>',
			esc_html__( 'Refund to customer', 'rentpilot' ),
			esc_attr( (string) $refundable ),
			esc_attr( html_entity_decode( get_woocommerce_currency_symbol( $order->get_currency() ), ENT_QUOTES, 'UTF-8' ) ),
			wp_kses_post( $this->money( $rental, $settlement->refund() ) )
		);
		echo '</tbody></table>';

		if ( RentalActions::gateway_refunds( $order ) ) {
			printf(
				'<p><label><input type="checkbox" data-field="via_gateway" value="yes" checked> %s</label></p>',
				/* translators: %s: payment method name. */
				esc_html( sprintf( __( 'Refund through %s', 'rentpilot' ), $order->get_payment_method_title() ) )
			);
		} elseif ( $refundable > 0 ) {
			echo '<p class="description">' . esc_html__( 'The payment method cannot refund online: the refund is recorded and you pay the customer back yourself.', 'rentpilot' ) . '</p>';
		}

		echo '<p>';
		$this->button( 'settle', __( 'Settle return', 'rentpilot' ), true );
		echo ' ';
		$this->button( 'undo_return', __( 'Undo return', 'rentpilot' ) );
		echo '</p>';
	}

	/**
	 * Settlement summary of a completed rental, with the payment request for owed fees.
	 *
	 * @param RentalItem $rental Rental item.
	 */
	private function summary( RentalItem $rental ): void {
		$rows = array(
			__( 'Late fee', 'rentpilot' )         => $rental->amount( RentalItem::META_LATE_FEE ),
			__( 'Damage fee', 'rentpilot' )       => $rental->amount( RentalItem::META_DAMAGE_FEE ),
			__( 'Deposit kept', 'rentpilot' )     => $rental->amount( RentalItem::META_DEPOSIT_KEPT ),
			__( 'Deposit refunded', 'rentpilot' ) => $rental->amount( RentalItem::META_DEPOSIT_REFUNDED ),
		);
		$owed = $rental->amount( RentalItem::META_OWED );

		echo '<table class="widefat striped rentpilot-rental__summary"><tbody>';
		foreach ( $rows as $label => $amount ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . wp_kses_post( $this->money( $rental, $amount ) ) . '</td></tr>';
		}
		$late_calculated = $rental->amount( RentalItem::META_LATE_FEE_CALCULATED );
		if ( $late_calculated > $rental->amount( RentalItem::META_LATE_FEE ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Late fee waived', 'rentpilot' ) . '</th><td>' . wp_kses_post( $this->money( $rental, $late_calculated - $rental->amount( RentalItem::META_LATE_FEE ) ) ) . '</td></tr>';
		}
		$note = $rental->value( RentalItem::META_DAMAGE_NOTE );
		if ( '' !== $note ) {
			echo '<tr><th scope="row">' . esc_html__( 'Damage note', 'rentpilot' ) . '</th><td>' . nl2br( esc_html( $note ) ) . '</td></tr>';
		}
		if ( $owed > 0 ) {
			echo '<tr><th scope="row">' . esc_html__( 'Not covered by the deposit', 'rentpilot' ) . '</th><td>' . wp_kses_post( $this->money( $rental, $owed ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		if ( $owed <= 0 ) {
			return;
		}

		$request = wc_get_order( absint( $rental->value( RentalItem::META_PAYMENT_ORDER_ID ) ) );
		if ( $request instanceof \WC_Order ) {
			$link = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $request->get_edit_order_url() ),
				/* translators: %s: order number. */
				esc_html( sprintf( __( 'order #%s', 'rentpilot' ), $request->get_order_number() ) )
			);
			echo '<p>' . wp_kses_post(
				sprintf(
					/* translators: 1: link to the order, 2: order status. */
					__( 'Payment requested in %1$s (%2$s).', 'rentpilot' ),
					$link,
					esc_html( wc_get_order_status_name( $request->get_status() ) )
				)
			) . '</p>';
			return;
		}

		printf(
			'<p><label><input type="checkbox" data-field="email" value="yes" checked> %s</label></p><p>',
			esc_html__( 'Email the payment link to the customer', 'rentpilot' )
		);
		$this->button( 'request_payment', __( 'Request payment', 'rentpilot' ), true );
		echo '</p>';
	}

	/**
	 * An optional date and time field; left empty, the time of the click is used.
	 *
	 * @param RentalItem $rental Rental item.
	 * @param string     $field  Field key.
	 * @param string     $label  Label.
	 */
	private function time_field( RentalItem $rental, string $field, string $label ): void {
		$id = 'rentpilot-' . $rental->id() . '-' . $field;
		printf(
			'<p><label for="%1$s">%2$s</label> <input type="datetime-local" id="%1$s" data-field="%3$s" value="" max="%4$s" aria-describedby="%1$s-help"> <span id="%1$s-help" class="description">%5$s</span></p>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $field ),
			esc_attr( wp_date( 'Y-m-d\TH:i' ) ),
			esc_html__( 'Leave empty to use the current time.', 'rentpilot' )
		);
	}

	/**
	 * An action button.
	 *
	 * @param string $op      Action.
	 * @param string $label   Label.
	 * @param bool   $primary Primary button.
	 */
	private function button( string $op, string $label, bool $primary = false ): void {
		printf(
			'<button type="button" class="button%1$s" data-op="%2$s">%3$s</button>',
			$primary ? ' button-primary' : '',
			esc_attr( $op ),
			esc_html( $label )
		);
	}

	/**
	 * An amount in the order's currency.
	 *
	 * @param RentalItem $rental Rental item.
	 * @param float      $amount Amount.
	 * @return string HTML.
	 */
	private function money( RentalItem $rental, float $amount ): string {
		return wc_price( $amount, array( 'currency' => $rental->order()->get_currency() ) );
	}
}
