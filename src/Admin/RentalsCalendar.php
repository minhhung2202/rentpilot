<?php
/**
 * Rentals calendar.
 *
 * @package RentPilot
 */

namespace RentPilot\Admin;

use RentPilot\Rental\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Month or week timeline: one column per day, one row per rental, grouped by product.
 *
 * WordPress has no timeline component (W15), so this is a plain table with core admin classes
 * and a few scoped styles in assets/css/admin-rentals.css.
 */
final class RentalsCalendar {

	/**
	 * Queries.
	 *
	 * @var RentalsQuery
	 */
	private $query;

	/**
	 * Create the view.
	 *
	 * @param RentalsQuery $query Queries.
	 */
	public function __construct( RentalsQuery $query ) {
		$this->query = $query;
	}

	/**
	 * First and last day of the month or week that holds a day.
	 *
	 * @param string $mode   'month' or 'week'.
	 * @param string $anchor A day, Y-m-d.
	 * @return array{from: string, to: string}
	 */
	public static function range( string $mode, string $anchor ): array {
		$day = self::day( $anchor );
		if ( 'week' === $mode ) {
			$start = (int) get_option( 'start_of_week', 1 );
			$back  = ( (int) $day->format( 'w' ) - $start + 7 ) % 7;
			$from  = $day->modify( "-{$back} days" );
			return array(
				'from' => $from->format( 'Y-m-d' ),
				'to'   => $from->modify( '+6 days' )->format( 'Y-m-d' ),
			);
		}
		return array(
			'from' => $day->modify( 'first day of this month' )->format( 'Y-m-d' ),
			'to'   => $day->modify( 'last day of this month' )->format( 'Y-m-d' ),
		);
	}

	/**
	 * Print the calendar.
	 *
	 * @param string $mode    'month' or 'week'.
	 * @param string $anchor  A day in the range, Y-m-d.
	 * @param int    $product Product ID, 0 for all.
	 */
	public function render( string $mode, string $anchor, int $product ): void {
		$today = wp_date( 'Y-m-d' );
		$range = self::range( $mode, $anchor );
		$days  = self::days( $range['from'], $range['to'] );
		$data  = $this->query->calendar( $range['from'], $range['to'], $product );
		$step  = 'week' === $mode ? '7 days' : '1 month';
		$first = self::day( $range['from'] );

		$this->toolbar( $mode, $product, $first->modify( "-{$step}" )->format( 'Y-m-d' ), $first->modify( "+{$step}" )->format( 'Y-m-d' ), $today, $anchor );

		if ( ! empty( $data['truncated'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'There are too many rentals to show them all. Choose a product or the week view.', 'rentpilot' ) . '</p></div>';
		}

		$title = 'month' === $mode
			? self::label( 'F Y', $range['from'] )
			/* translators: 1: first day, 2: last day. */
			: sprintf( __( '%1$s – %2$s', 'rentpilot' ), self::label( 'M j', $range['from'] ), self::label( 'M j, Y', $range['to'] ) );

		$columns = count( $days ) + 1;
		echo '<div class="rentpilot-calendar">';
		echo '<table class="widefat rentpilot-calendar__table rentpilot-calendar--' . esc_attr( $mode ) . '">';
		echo '<caption>' . esc_html( $title ) . '</caption>';
		echo '<thead><tr><th scope="col" class="rentpilot-calendar__label">' . esc_html__( 'Rental', 'rentpilot' ) . '</th>';
		foreach ( $days as $day ) {
			printf(
				'<th scope="col"%1$s><abbr title="%2$s">%3$s<br />%4$s</abbr></th>',
				$day === $today ? ' class="is-today" aria-current="date"' : '',
				esc_attr( self::label( 'l, F j, Y', $day ) ),
				esc_html( self::label( 'D', $day ) ),
				esc_html( self::label( 'j', $day ) )
			);
		}
		echo '</tr></thead>';

		if ( array() === $data['rows'] ) {
			printf( '<tbody><tr><td colspan="%1$d">%2$s</td></tr></tbody>', (int) $columns, esc_html__( 'No rentals in this range.', 'rentpilot' ) );
		}
		foreach ( $data['rows'] as $row ) {
			echo '<tbody>';
			echo '<tr class="rentpilot-calendar__product"><th scope="rowgroup" colspan="' . (int) $columns . '">' . esc_html( $row['product'] );
			if ( $row['units'] > 0 ) {
				/* translators: %d: number of items in stock. */
				echo ' <span class="rentpilot-calendar__units">' . esc_html( sprintf( _n( '(%d in stock)', '(%d in stock)', $row['units'], 'rentpilot' ), $row['units'] ) ) . '</span>';
			}
			echo '</th></tr>';
			if ( array() === $row['bookings'] ) {
				printf( '<tr><td colspan="%1$d">%2$s</td></tr>', (int) $columns, esc_html__( 'No rentals in this range.', 'rentpilot' ) );
			}
			foreach ( $row['bookings'] as $booking ) {
				$this->booking_row( $booking, $days, $range, $today );
			}
			echo '</tbody>';
		}
		echo '</table></div>';

		echo '<p class="rentpilot-calendar__legend">';
		foreach ( array( Booking::STATUS_RESERVED, Booking::MISSED_PICKUP, Booking::STATUS_PICKED_UP, Booking::STATUS_OVERDUE, Booking::STATUS_RETURNED ) as $status ) {
			$labels = OrderRentalsView::status_labels();
			printf( '<span class="rentpilot-calendar__key is-%1$s"></span>%2$s ', esc_attr( str_replace( '_', '-', $status ) ), esc_html( $labels[ $status ] ) );
		}
		echo '</p>';
	}

	/**
	 * Mode switch, navigation and product filter.
	 *
	 * @param string $mode     Current mode.
	 * @param int    $product  Product ID.
	 * @param string $previous A day in the previous range.
	 * @param string $next     A day in the next range.
	 * @param string $today    Today, Y-m-d.
	 * @param string $anchor   The day being shown, Y-m-d.
	 */
	private function toolbar( string $mode, int $product, string $previous, string $next, string $today, string $anchor ): void {
		$modes = array(
			'month' => __( 'Month', 'rentpilot' ),
			'week'  => __( 'Week', 'rentpilot' ),
		);
		echo '<ul class="subsubsub">';
		foreach ( array_keys( $modes ) as $index => $key ) {
			printf(
				'<li><a href="%1$s"%2$s>%3$s</a>%4$s</li>',
				esc_url( self::url( $key, $anchor, $product ) ),
				$key === $mode ? ' class="current" aria-current="page"' : '',
				esc_html( $modes[ $key ] ),
				0 === $index ? ' |' : ''
			);
		}
		echo '</ul>';

		echo '<form method="get" class="rentpilot-calendar__toolbar"><div class="tablenav top">';
		echo '<div class="alignleft actions">';
		echo '<input type="hidden" name="page" value="' . esc_attr( RentalsPage::SLUG ) . '" />';
		echo '<input type="hidden" name="tab" value="calendar" />';
		echo '<input type="hidden" name="mode" value="' . esc_attr( $mode ) . '" />';
		echo '<input type="hidden" name="date" value="' . esc_attr( $anchor ) . '" />';
		echo '<label for="rentpilot-calendar-product" class="screen-reader-text">' . esc_html__( 'Filter by product', 'rentpilot' ) . '</label>';
		echo '<select name="product" id="rentpilot-calendar-product">';
		echo '<option value="0">' . esc_html__( 'All products', 'rentpilot' ) . '</option>';
		foreach ( RentalsPage::products() as $id => $name ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $id, selected( $product, $id, false ), esc_html( $name ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'rentpilot' ), '', '', false );
		echo '</div>';

		$week = 'week' === $mode;
		echo '<div class="alignright actions">';
		printf(
			'<a class="button" href="%1$s">%2$s</a> <a class="button" href="%3$s">%4$s</a> <a class="button" href="%5$s">%6$s</a>',
			esc_url( self::url( $mode, $previous, $product ) ),
			esc_html( $week ? __( '‹ Previous week', 'rentpilot' ) : __( '‹ Previous month', 'rentpilot' ) ),
			esc_url( self::url( $mode, $today, $product ) ),
			esc_html__( 'Today', 'rentpilot' ),
			esc_url( self::url( $mode, $next, $product ) ),
			esc_html( $week ? __( 'Next week ›', 'rentpilot' ) : __( 'Next month ›', 'rentpilot' ) )
		);
		echo '</div><br class="clear" /></div></form>';
	}

	/**
	 * One rental row: empty day cells and one cell spanning the rental's days.
	 *
	 * @param array<string, mixed>            $booking Booking row.
	 * @param string[]                        $days    Days of the range.
	 * @param array{from: string, to: string} $range   Range.
	 * @param string                          $today   Today, Y-m-d.
	 */
	private function booking_row( array $booking, array $days, array $range, string $today ): void {
		$first      = self::day_of( (string) $booking['start'] );
		$open_ended = null === $booking['blocks_until'];
		// Day rentals already come with their last day as the end.
		$last = $open_ended ? $range['to'] : self::day_of( (string) $booking['end'], (bool) $booking['uses_time'] );
		// The rental ended before the range: only its turnaround time reaches into it.
		$buffer_only = ! $open_ended && $last < $range['from'];
		if ( $buffer_only ) {
			$last = self::day_of( (string) $booking['blocks_until'], true );
		}
		$from  = max( $first, $range['from'] );
		$to    = max( $from, min( $last, $range['to'] ) );
		$start = (int) array_search( $from, $days, true );
		$span  = (int) array_search( $to, $days, true ) - $start + 1;

		$labels = OrderRentalsView::status_labels();
		$status = empty( $booking['missed'] ) ? (string) $booking['status'] : Booking::MISSED_PICKUP;
		$label  = sprintf(
			/* translators: 1: order number, 2: status, 3: pickup, 4: return. */
			__( 'Order #%1$s, %2$s, %3$s to %4$s', 'rentpilot' ),
			$booking['order_number'],
			$labels[ $status ] ?? $status,
			BookingRows::display_time( (string) $booking['start'], (bool) $booking['uses_time'] ),
			BookingRows::display_time( (string) $booking['end'], (bool) $booking['uses_time'] )
		);
		if ( $buffer_only ) {
			/* translators: 1: rental description, 2: time the item is free again. */
			$label = sprintf( __( '%1$s; turnaround until %2$s', 'rentpilot' ), $label, BookingRows::display_time( (string) $booking['blocks_until'], true ) );
		}

		$classes = array_filter(
			array(
				'rentpilot-calendar__bar',
				'is-' . str_replace( '_', '-', $status ),
				$buffer_only ? 'is-buffer' : '',
				$open_ended ? 'is-open-ended' : '',
				$first < $range['from'] ? 'is-cut-start' : '',
				$last > $range['to'] || $open_ended ? 'is-cut-end' : '',
				! empty( $booking['conflict'] ) ? 'has-conflict' : '',
			)
		);
		/* translators: %s: order number. */
		$text = sprintf( __( '#%s', 'rentpilot' ), $booking['order_number'] );
		if ( (int) $booking['qty'] > 1 ) {
			/* translators: 1: order number, 2: quantity. */
			$text = sprintf( __( '#%1$s × %2$d', 'rentpilot' ), $booking['order_number'], (int) $booking['qty'] );
		}

		echo '<tr>';
		printf(
			'<th scope="row" class="rentpilot-calendar__label">%s</th>',
			esc_html( '' !== (string) $booking['customer'] ? (string) $booking['customer'] : $text )
		);
		for ( $i = 0; $i < $start; $i++ ) {
			echo '<td' . ( $days[ $i ] === $today ? ' class="is-today"' : '' ) . '></td>';
		}
		$bar = '' !== (string) $booking['order_url']
			? sprintf(
				'<a class="%1$s" href="%2$s" title="%3$s"><span class="screen-reader-text">%3$s</span><span aria-hidden="true">%4$s</span></a>',
				esc_attr( implode( ' ', $classes ) ),
				esc_url( (string) $booking['order_url'] ),
				esc_attr( $label ),
				esc_html( $text )
			)
			: sprintf( '<span class="%1$s" title="%2$s">%3$s</span>', esc_attr( implode( ' ', $classes ) ), esc_attr( $label ), esc_html( $text ) );
		echo '<td colspan="' . (int) $span . '" class="rentpilot-calendar__booking">' . $bar . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $bar is built from escaped parts.
		$count = count( $days );
		for ( $i = $start + $span; $i < $count; $i++ ) {
			echo '<td' . ( $days[ $i ] === $today ? ' class="is-today"' : '' ) . '></td>';
		}
		echo '</tr>';
	}

	/**
	 * URL of the calendar.
	 *
	 * @param string $mode    Mode.
	 * @param string $date    A day, Y-m-d.
	 * @param int    $product Product ID.
	 * @return string
	 */
	public static function url( string $mode, string $date, int $product = 0 ): string {
		$args = array(
			'tab'  => 'calendar',
			'mode' => $mode,
			'date' => $date,
		);
		if ( $product > 0 ) {
			$args['product'] = $product;
		}
		return add_query_arg( $args, RentalsPage::url() );
	}

	/**
	 * Days from one to another, Y-m-d.
	 *
	 * @param string $from First day.
	 * @param string $to   Last day.
	 * @return string[]
	 */
	private static function days( string $from, string $to ): array {
		$first = self::day( $from );
		$total = min( RentalsQuery::MAX_CALENDAR_DAYS, (int) $first->diff( self::day( $to ) )->format( '%r%a' ) + 1 );
		$days  = array();
		for ( $i = 0; $i < $total; $i++ ) {
			$days[] = $first->modify( "+{$i} days" )->format( 'Y-m-d' );
		}
		return $days;
	}

	/**
	 * A plain day (midnight UTC), today for an invalid value.
	 *
	 * @param string $ymd Y-m-d.
	 * @return \DateTimeImmutable
	 */
	private static function day( string $ymd ): \DateTimeImmutable {
		$utc = new \DateTimeZone( 'UTC' );
		$day = RentalsQuery::is_date( $ymd ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, $utc ) : false;
		return false === $day ? \DateTimeImmutable::createFromFormat( '!Y-m-d', wp_date( 'Y-m-d' ), $utc ) : $day;
	}

	/**
	 * A translated label for a plain day.
	 *
	 * @param string $format PHP date format.
	 * @param string $ymd    Y-m-d.
	 * @return string
	 */
	private static function label( string $format, string $ymd ): string {
		return (string) wp_date( $format, self::day( $ymd )->getTimestamp() + 12 * HOUR_IN_SECONDS, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * The store-local day of an ISO time; an end exactly at midnight belongs to the day before.
	 *
	 * @param string $iso    ISO 8601 time in the store timezone.
	 * @param bool   $is_end Whether this is an end time.
	 * @return string Y-m-d.
	 */
	private static function day_of( string $iso, bool $is_end = false ): string {
		$day = substr( $iso, 0, 10 );
		return $is_end && 'T00:00' === substr( $iso, 10, 6 ) ? self::day( $day )->modify( '-1 day' )->format( 'Y-m-d' ) : $day;
	}
}
