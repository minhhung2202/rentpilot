<?php
/**
 * Rental status and actions in the order items table.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Email\Notifier;
use RentPilot\Order\MissedPickups;
use RentPilot\Order\RentalActions;
use RentPilot\Order\RentalItem;
use RentPilot\Rental\Booking;
use RentPilot\Rental\Settlement;

defined( 'ABSPATH' ) || exit;

/**
 * Prints, under a rental line of the order items table, its status, actual times and the next
 * steps. Built from core and Woo admin markup (Woo order-status marks, the items table's
 * `display_meta` tables, buttons, inline notices). The items table sits inside the order form,
 * so the inputs have no `name` and saving the order never posts them; the script sends them
 * with AJAX.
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
			Booking::MISSED_PICKUP    => __( 'Missed pickup', 'rentpilot' ),
			Booking::STATUS_PICKED_UP => __( 'Picked up', 'rentpilot' ),
			Booking::STATUS_OVERDUE   => __( 'Overdue', 'rentpilot' ),
			Booking::STATUS_RETURNED  => __( 'Returned', 'rentpilot' ),
			Booking::STATUS_COMPLETED => __( 'Completed', 'rentpilot' ),
			Booking::STATUS_CANCELLED => __( 'Cancelled', 'rentpilot' ),
		);
	}

	/**
	 * Print the status and steps of one rental line.
	 *
	 * @param RentalItem $rental Rental item.
	 */
	public function render_item( RentalItem $rental ): void {
		$booking = $this->actions->booking( $rental );
		printf(
			'<div class="rentpilot-rental" data-order-id="%1$d" data-item-id="%2$d">',
			(int) $rental->order()->get_id(),
			(int) $rental->id()
		);
		if ( null === $booking ) {
			echo '<p>' . esc_html__( 'No items are reserved for this line.', 'rentpilot' ) . '</p>';
		} else {
			$this->status( $booking );
			echo '<div class="rentpilot-rental__error" role="alert"></div>';
			echo '<div class="rentpilot-rental__actions">';
			$this->steps( $rental, $booking );
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Small status mark printed inline right after the item name (WooCommerce prints the name as
	 * an inline link, so the mark sits beside it unless the product shows a SKU line).
	 *
	 * @param RentalItem $rental Rental item.
	 */
	public function render_status( RentalItem $rental ): void {
		$booking = $this->actions->booking( $rental );
		if ( null === $booking ) {
			return;
		}
		$status = MissedPickups::is_reported( $booking, $rental->order(), RentalActions::now() ) ? Booking::MISSED_PICKUP : $booking->status;
		$marks  = self::status_marks();
		$labels = self::status_labels();
		printf(
			' <mark class="order-status status-%1$s rentpilot-rental-status"><span>%2$s</span></mark>',
			esc_attr( $marks[ $status ] ?? 'on-hold' ),
			esc_html( $labels[ $status ] ?? $status )
		);
	}

	/**
	 * WooCommerce order-status mark used for each rental status.
	 *
	 * @return array<string, string>
	 */
	public static function status_marks(): array {
		return array(
			Booking::STATUS_RESERVED  => 'on-hold',
			Booking::MISSED_PICKUP    => 'failed',
			Booking::STATUS_PICKED_UP => 'processing',
			Booking::STATUS_OVERDUE   => 'failed',
			Booking::STATUS_RETURNED  => 'pending',
			Booking::STATUS_COMPLETED => 'completed',
			Booking::STATUS_CANCELLED => 'cancelled',
		);
	}

	/**
	 * Actual pickup and return times. The planned period is already shown as the line's
	 * "Rental period" meta.
	 *
	 * @param Booking $booking Booking.
	 */
	private function status( Booking $booking ): void {
		$rows = array();
		if ( null !== $booking->picked_up ) {
			$rows[ __( 'Picked up', 'rentpilot' ) ] = RentalActions::local( $booking->picked_up );
		}
		if ( null !== $booking->returned ) {
			$rows[ __( 'Returned', 'rentpilot' ) ] = RentalActions::local( $booking->returned );
		}

		// A completed rental shows its times in the settlement summary table.
		if ( array() !== $rows && Booking::STATUS_COMPLETED !== $booking->status ) {
			$this->meta_table( $rows );
		}
	}

	/**
	 * Label and value rows in the items table's own meta style.
	 *
	 * @param array<string, string> $rows Label => value HTML (already escaped).
	 */
	private function meta_table( array $rows ): void {
		echo '<table cellspacing="0" class="display_meta"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th>' . esc_html( $label ) . ':</th><td>' . wp_kses_post( $value ) . '</td></tr>';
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
				$now   = RentalActions::now();
				$early = $now < $booking->start;
				if ( $booking->is_missed_pickup( $now ) ) {
					$this->missed_pickup( $rental, $booking, $now );
					break;
				}
				if ( Notifier::is_pickup_late( $booking, $rental->item(), $now ) ) {
					echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The pickup time has passed and no pickup was recorded. If the customer has the items, mark them as picked up with the time they were handed over.', 'rentpilot' ) . '</p></div>';
				}
				echo '<p class="rentpilot-rental__step">';
				if ( ! $early ) {
					$this->time_field( $rental, __( 'Picked up at', 'rentpilot' ), $booking->start, $now );
				}
				$this->button( 'pick_up', __( 'Mark picked up', 'rentpilot' ), true, $early );
				$this->button( 'cancel', __( 'Cancel rental', 'rentpilot' ) );
				if ( $early ) {
					/* translators: %s: rental start date and time. */
					echo '<span class="description">' . esc_html( sprintf( __( 'Pickup opens at %s.', 'rentpilot' ), RentalActions::local( $booking->start ) ) ) . '</span>';
				}
				echo '</p>';
				break;

			case Booking::STATUS_PICKED_UP:
			case Booking::STATUS_OVERDUE:
				$fee = $this->actions->late_fee( $rental, $booking, RentalActions::now() );
				if ( $fee > 0 ) {
					$this->meta_table( array( __( 'Late fee if returned now', 'rentpilot' ) => $this->money( $rental, $fee ) ) );
				}
				echo '<p class="rentpilot-rental__step">';
				$this->time_field( $rental, __( 'Returned at', 'rentpilot' ), $booking->picked_up ?? $booking->start, RentalActions::now() );
				$this->button( 'return', __( 'Mark returned', 'rentpilot' ), true );
				if ( Booking::STATUS_PICKED_UP === $booking->status ) {
					$this->button( 'undo_pick_up', __( 'Undo pickup', 'rentpilot' ) );
				}
				echo '</p>';
				break;

			case Booking::STATUS_RETURNED:
				$panel = 'rentpilot-' . $rental->id() . '-settle';
				echo '<p class="rentpilot-rental__step">';
				printf(
					'<button type="button" class="button button-primary" data-toggle="%1$s" aria-controls="%1$s" aria-expanded="false">%2$s</button>',
					esc_attr( $panel ),
					esc_html__( 'Settle return', 'rentpilot' )
				);
				$this->button( 'undo_return', __( 'Undo return', 'rentpilot' ) );
				echo '</p>';
				printf( '<div id="%s" class="rentpilot-rental__settle" hidden>', esc_attr( $panel ) );
				$this->settle_form( $rental, $panel );
				echo '</div>';
				break;

			case Booking::STATUS_COMPLETED:
				$this->summary( $rental, $booking );
				break;
		}
	}

	/**
	 * Steps of a rental that ended with no pickup recorded. Both times are required and start
	 * at the planned pickup and return, so "now" (after the rental ended) is never recorded by
	 * accident. Pickup and return are recorded in one request, so the overdue check cannot run
	 * in between; "Mark picked up only" is for items the customer still has.
	 *
	 * @param RentalItem         $rental  Rental item.
	 * @param Booking            $booking Booking.
	 * @param \DateTimeImmutable $now     Current time.
	 */
	private function missed_pickup( RentalItem $rental, Booking $booking, \DateTimeImmutable $now ): void {
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This rental has ended and no pickup was recorded. If the customer took the items, enter the times they really happened. If the customer did not come, cancel the rental, or refund the order to give the money back.', 'rentpilot' ) . '</p></div>';
		$id = 'rentpilot-' . $rental->id();
		echo '<p class="rentpilot-rental__step">';
		$this->time_input( $id . '-time', 'time', __( 'Picked up at', 'rentpilot' ), $booking->start, $booking->start, $booking->end, true );
		echo '</p><p class="rentpilot-rental__step">';
		$this->time_input( $id . '-return', 'return_time', __( 'Returned at', 'rentpilot' ), $booking->end, $booking->start, $now, false, 'pick_up_return' );
		echo '</p><p class="rentpilot-rental__step">';
		$this->button( 'pick_up_return', __( 'Record pickup and return', 'rentpilot' ), true );
		$this->button( 'pick_up', __( 'Mark picked up only', 'rentpilot' ) );
		$this->button( 'cancel', __( 'Cancel rental', 'rentpilot' ) );
		echo '</p>';
	}

	/**
	 * A required time input with a starting value.
	 *
	 * @param string             $id         Element ID.
	 * @param string             $field      Field key sent with the action.
	 * @param string             $label      Label.
	 * @param \DateTimeImmutable $value      Starting value.
	 * @param \DateTimeImmutable $min        Earliest time allowed.
	 * @param \DateTimeImmutable $max        Latest time allowed.
	 * @param bool               $strict_max The maximum is a rule (the rental end), not "now"
	 *                                       at page load, so the script checks it too.
	 * @param string             $op         Only this action uses the field ('' for all), so
	 *                                       the script checks it only for that action.
	 */
	private function time_input( string $id, string $field, string $label, \DateTimeImmutable $value, \DateTimeImmutable $min, \DateTimeImmutable $max, bool $strict_max = false, string $op = '' ): void {
		$zone = wp_timezone();
		printf(
			'<label for="%1$s">%2$s</label> <input type="datetime-local" id="%1$s" data-field="%3$s" value="%4$s" min="%5$s" max="%6$s" required%7$s%8$s>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $field ),
			esc_attr( $value->setTimezone( $zone )->format( 'Y-m-d\\TH:i' ) ),
			esc_attr( $min->setTimezone( $zone )->format( 'Y-m-d\\TH:i' ) ),
			esc_attr( $max->setTimezone( $zone )->format( 'Y-m-d\\TH:i' ) ),
			$strict_max ? ' data-strict-max' : '',
			'' === $op ? '' : ' data-op-only="' . esc_attr( $op ) . '"'
		);
	}

	/**
	 * Settlement form of a returned rental, opened from the "Settle return" button like
	 * WooCommerce's refund form in the same table.
	 *
	 * @param RentalItem $rental Rental item.
	 * @param string     $panel  Panel element ID.
	 */
	private function settle_form( RentalItem $rental, string $panel ): void {
		$id         = 'rentpilot-' . $rental->id();
		$refundable = $rental->deposit_refundable();
		$late       = $rental->amount( RentalItem::META_LATE_FEE_CALCULATED );
		$settlement = new Settlement( $refundable, $late, 0, wc_get_price_decimals() );
		$order      = $rental->order();

		if ( ! $rental->is_paid() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This order is not paid yet, so there is no deposit to refund: every fee is owed by the customer. Settle after the payment arrives to take the fees from the deposit.', 'rentpilot' ) . '</p></div>';
		}

		echo '<table class="form-table rentpilot-rental__settlement" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Deposit paid', 'rentpilot' ) . '</th><td>' . wp_kses_post( $this->money( $rental, $rental->deposit_paid() ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Deposit that can be refunded', 'rentpilot' ) . '</th><td>' . wp_kses_post( $this->money( $rental, $refundable ) ) . '</td></tr>';
		printf(
			'<tr><th scope="row"><label for="%1$s-late">%2$s</label></th><td><input type="number" id="%1$s-late" data-field="late_fee" class="short wc_input_price" min="0" step="any" value="%3$s" aria-describedby="%1$s-late-help"> <span id="%1$s-late-help" class="description">%4$s</span></td></tr>',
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

		echo '<p class="rentpilot-rental__step">';
		$this->button( 'settle', __( 'Settle', 'rentpilot' ), true );
		printf(
			'<button type="button" class="button" data-toggle="%1$s" aria-controls="%1$s">%2$s</button>',
			esc_attr( $panel ),
			esc_html__( 'Cancel', 'rentpilot' )
		);
		echo '</p>';
	}

	/**
	 * Times and settlement summary of a completed rental, with the payment request for owed fees.
	 *
	 * @param RentalItem $rental  Rental item.
	 * @param Booking    $booking Booking.
	 */
	private function summary( RentalItem $rental, Booking $booking ): void {
		$rows = array();
		if ( null !== $booking->picked_up ) {
			$rows[ __( 'Picked up', 'rentpilot' ) ] = RentalActions::local( $booking->picked_up );
		}
		if ( null !== $booking->returned ) {
			$rows[ __( 'Returned', 'rentpilot' ) ] = RentalActions::local( $booking->returned );
		}
		$rows           += array(
			__( 'Late fee', 'rentpilot' )         => $this->money( $rental, $rental->amount( RentalItem::META_LATE_FEE ) ),
			__( 'Damage fee', 'rentpilot' )       => $this->money( $rental, $rental->amount( RentalItem::META_DAMAGE_FEE ) ),
			__( 'Deposit kept', 'rentpilot' )     => $this->money( $rental, $rental->amount( RentalItem::META_DEPOSIT_KEPT ) ),
			__( 'Deposit refunded', 'rentpilot' ) => $this->money( $rental, $rental->amount( RentalItem::META_DEPOSIT_REFUNDED ) ),
		);
		$late_calculated = $rental->amount( RentalItem::META_LATE_FEE_CALCULATED );
		if ( $late_calculated > $rental->amount( RentalItem::META_LATE_FEE ) ) {
			$rows[ __( 'Late fee waived', 'rentpilot' ) ] = $this->money( $rental, $late_calculated - $rental->amount( RentalItem::META_LATE_FEE ) );
		}
		$note = $rental->value( RentalItem::META_DAMAGE_NOTE );
		if ( '' !== $note ) {
			$rows[ __( 'Damage note', 'rentpilot' ) ] = nl2br( esc_html( $note ) );
		}
		$owed = $rental->amount( RentalItem::META_OWED );
		if ( $owed > 0 ) {
			$rows[ __( 'Not covered by the deposit', 'rentpilot' ) ] = $this->money( $rental, $owed );
		}
		$this->meta_table( $rows );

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

		echo '<p class="rentpilot-rental__step">';
		printf(
			'<label><input type="checkbox" data-field="email" value="yes" checked> %s</label>',
			esc_html__( 'Email the payment link to the customer', 'rentpilot' )
		);
		$this->button( 'request_payment', __( 'Request payment', 'rentpilot' ), true );
		echo '</p>';
	}

	/**
	 * Optional time of a pickup or return, for recording it after the fact. Empty means now,
	 * so a page left open never records an old time by default.
	 *
	 * @param RentalItem         $rental Rental item.
	 * @param string             $label  Label.
	 * @param \DateTimeImmutable $min    Earliest time allowed.
	 * @param \DateTimeImmutable $max    Latest time allowed (now).
	 */
	private function time_field( RentalItem $rental, string $label, \DateTimeImmutable $min, \DateTimeImmutable $max ): void {
		$id   = 'rentpilot-' . $rental->id() . '-time';
		$zone = wp_timezone();
		printf(
			'<label for="%1$s">%2$s</label> <input type="datetime-local" id="%1$s" data-field="time" min="%3$s" max="%4$s" aria-describedby="%1$s-help"> <span id="%1$s-help" class="description">%5$s</span>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $min->setTimezone( $zone )->format( 'Y-m-d\\TH:i' ) ),
			esc_attr( $max->setTimezone( $zone )->format( 'Y-m-d\\TH:i' ) ),
			esc_html__( 'Leave empty for now.', 'rentpilot' )
		);
	}

	/**
	 * An action button.
	 *
	 * @param string $op       Action.
	 * @param string $label    Label.
	 * @param bool   $primary  Primary button.
	 * @param bool   $disabled Disabled until it can be used.
	 */
	private function button( string $op, string $label, bool $primary = false, bool $disabled = false ): void {
		printf(
			'<button type="button" class="button%1$s" data-op="%2$s"%4$s>%3$s</button>',
			$primary ? ' button-primary' : '',
			esc_attr( $op ),
			esc_html( $label ),
			$disabled ? ' disabled' : ''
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
