<?php
/**
 * Customer-facing breakdown of a rental price.
 *
 * @package RentPilot
 */

namespace RentPilot\Frontend;

use RentPilot\Product\RentalSettings;
use RentPilot\Product\UnitLabels;
use RentPilot\Rental\Quote;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a quote into the lines a customer reads: how long the rental is and how it is charged,
 * the starting package, each unit, and the discount. The lines always add up to the total shown.
 */
final class QuoteSummary {

	/**
	 * Units a rate is converted for, to read its shown price with 4 decimals (see exact_text()).
	 */
	const PRECISION = 10000;

	/**
	 * Shown amount of a price (for example with or without tax).
	 *
	 * @var callable(float): float
	 */
	private $display;

	/**
	 * Formatted text of an amount, with the store's decimals or, when given, that many.
	 *
	 * @var callable(float, int=): string
	 */
	private $format;

	/**
	 * Decimals shown amounts are rounded to.
	 *
	 * @var int
	 */
	private $decimals;

	/**
	 * Create the summary builder.
	 *
	 * @param callable(float): float        $display  Shown amount of a price.
	 * @param callable(float, int=): string $format   Formatted text of an amount; a second argument, when
	 *                                              given, is the number of decimals to show.
	 * @param int                           $decimals Decimals shown amounts are rounded to.
	 */
	public function __construct( callable $display, callable $format, int $decimals = 2 ) {
		$this->display  = $display;
		$this->format   = $format;
		$this->decimals = max( 0, $decimals );
	}

	/**
	 * Length of the rental and how it is charged, such as "9 days, charged as 2 weeks" or
	 * "30 days, charged as 1 month". Only said when more is charged than the rental length.
	 * Hourly rentals are charged for their exact time, so they never say "charged as".
	 *
	 * @param string                                $base_unit Base unit.
	 * @param int                                   $minutes   Length of the rental in minutes.
	 * @param float                                 $units     Charged length in base units.
	 * @param int                                   $quantity  Items rented.
	 * @param list<array{unit: string, count: int}> $billed    Units actually charged (billed_units()); empty to use $units.
	 * @return string
	 */
	public function rental_time( string $base_unit, int $minutes, float $units, int $quantity, array $billed = array() ): string {
		$text = self::length( $base_unit, $minutes );
		if ( array() === $billed ) {
			$billed = array(
				array(
					'unit'  => $base_unit,
					'count' => (int) round( $units ),
				),
			);
		}
		$charged = 0;
		foreach ( $billed as $part ) {
			$charged += (int) $part['count'] * ( RentalSettings::UNIT_MINUTES[ $part['unit'] ] ?? 0 );
		}
		if ( 'hour' !== $base_unit && $charged > $minutes ) {
			/* translators: 1: rental length, such as "9 days", 2: charged length, such as "2 weeks". */
			$text = sprintf( __( '%1$s, charged as %2$s', 'rentpilot' ), $text, self::billed_text( $billed ) );
		}
		if ( $quantity > 1 ) {
			/* translators: 1: rental length, 2: number of items. */
			$text = sprintf( _x( '%1$s, %2$s', 'rental length and number of items', 'rentpilot' ), $text, sprintf( _n( '%d item', '%d items', $quantity, 'rentpilot' ), $quantity ) );
		}
		return $text;
	}

	/**
	 * Price lines of a quote. The lines other than extras add up to the shown rental price. Each
	 * line has a `type`: `unit` (the package and each unit), `discount` (the long rental
	 * discount), `adjustment` (an adjustment for the dates rented), `rest` (any other change) or
	 * `extra` (an extra chosen with the rental, such as a helmet; these come last and carry the
	 * `key` of the extra).
	 *
	 * @param Quote  $quote     Quote.
	 * @param string $base_unit Base unit.
	 * @param int    $quantity  Items rented.
	 * @return list<array{label: string, amount: array{amount: float, formatted: string}, type: string, key?: string}>
	 */
	public function lines( Quote $quote, string $base_unit, int $quantity ): array {
		$breakdown = $quote->breakdown();
		$lines     = array();

		if ( null !== $breakdown['package'] ) {
			$lines[] = $this->line(
				/* translators: %s: package length, such as "3 hours". */
				self::times( sprintf( __( 'Starting package (first %s)', 'rentpilot' ), UnitLabels::count( 'hour', $breakdown['package']['hours'] ) ), $quantity ),
				$breakdown['package']['price'],
				$quantity
			);
		}

		foreach ( $breakdown['units'] as $part ) {
			$extra   = null !== $breakdown['package'] && $base_unit === $part['unit'];
			$lines[] = $this->line( self::times( $this->unit_label( $part, $extra ), $quantity ), $part['count'] * $part['rate'], $quantity );
		}

		$adjusted = array();
		foreach ( $quote->adjustments() as $adjustment ) {
			$label      = isset( $adjustment['rate'] ) ? str_replace( '{rate}', $this->text( (float) $adjustment['rate'] ), $adjustment['label'] ) : $adjustment['label'];
			$adjusted[] = $this->line( $label, $adjustment['amount'], $quantity, 'adjustment' );
		}

		// Whatever is left between the lines and the shown price: the discount, cents lost to
		// rounding each line, or a filter's change.
		$all   = array_merge( $lines, $adjusted );
		$shown = $this->money( $this->money( ( $this->display )( $quote->rental() / max( 1, $quantity ) ) ) * $quantity );
		$rest  = round( $shown - array_sum( array_column( array_column( $all, 'amount' ), 'amount' ) ), 6 );
		$cent  = count( $all ) * $quantity * pow( 10, -$this->decimals ) + 1e-9;
		if ( $quote->discount() <= 0 && 0.0 !== $rest && abs( $rest ) <= $cent && array() !== $all ) {
			if ( array() !== $adjusted ) {
				$last                        = count( $adjusted ) - 1;
				$adjusted[ $last ]['amount'] = $this->shown_line( '', $adjusted[ $last ]['amount']['amount'] + $rest )['amount'];
			} else {
				$last                     = count( $lines ) - 1;
				$lines[ $last ]['amount'] = $this->shown_line( '', $lines[ $last ]['amount']['amount'] + $rest )['amount'];
			}
			$rest = 0.0;
		}
		if ( $quote->discount() > 0 ) {
			$lines[] = $this->shown_line(
				/* translators: %s: discount percentage. */
				sprintf( __( 'Long rental discount (%s%%)', 'rentpilot' ), self::number( $quote->discount() ) ),
				$rest,
				'discount'
			);
		} elseif ( 0.0 !== $rest ) {
			$adjusted[] = $this->shown_line( __( 'Price adjustment', 'rentpilot' ), $rest, 'rest' );
		}

		return array_merge( $lines, $adjusted, $this->extra_lines( $quote, $quantity ) );
	}

	/**
	 * Lines of the extras of a quote, such as "Helmet (£2 / day × 3 days) × 2 items", each with
	 * the `key` of its extra.
	 *
	 * @param Quote $quote    Quote.
	 * @param int   $quantity Items rented.
	 * @return list<array{label: string, amount: array{amount: float, formatted: string}, type: string, key: string}>
	 */
	public function extra_lines( Quote $quote, int $quantity ): array {
		$lines = array();
		foreach ( $quote->extras() as $extra ) {
			$label       = isset( $extra['rate'] ) ? str_replace( '{rate}', $this->exact_text( (float) $extra['rate'] ), $extra['label'] ) : $extra['label'];
			$line        = $this->line( self::times( $label, $quantity ), $extra['amount'], $quantity, 'extra' );
			$line['key'] = (string) $extra['key'];
			$lines[]     = $line;
		}
		return $lines;
	}

	/**
	 * Shown amount of each extra for all items, keyed by extra key, from price lines of one item
	 * (such as QuoteService::offered_extra_lines()). Rounded like the extra lines, so a chosen
	 * extra shows the same amount as its line.
	 *
	 * @param list<array{key: string, amount: float}> $lines    Extra price lines for one item.
	 * @param int                                     $quantity Items rented.
	 * @return array<string, array{amount: float, formatted: string}>
	 */
	public function extra_amounts( array $lines, int $quantity ): array {
		$amounts = array();
		foreach ( $lines as $line ) {
			$amounts[ (string) $line['key'] ] = $this->line( '', (float) $line['amount'], max( 1, $quantity ), 'extra' )['amount'];
		}
		return $amounts;
	}

	/**
	 * Shown price of the extras of a quote: the sum of their lines.
	 *
	 * @param Quote $quote    Quote.
	 * @param int   $quantity Items rented.
	 * @return float
	 */
	public function extras_amount( Quote $quote, int $quantity ): float {
		return $this->money( array_sum( array_column( array_column( $this->extra_lines( $quote, $quantity ), 'amount' ), 'amount' ) ) );
	}

	/**
	 * A per-item label with the number of items added when there is more than one, such as
	 * "Days: 5 × £30 × 2 items", so the label adds up to the line's amount.
	 *
	 * @param string $label    Label for one item.
	 * @param int    $quantity Items rented.
	 * @return string
	 */
	private static function times( string $label, int $quantity ): string {
		if ( $quantity <= 1 ) {
			return $label;
		}
		/* translators: 1: price line for one item, such as "Days: 5 × £30", 2: number of items. */
		return sprintf( _n( '%1$s × %2$d item', '%1$s × %2$d items', $quantity, 'rentpilot' ), $label, $quantity );
	}

	/**
	 * A line for a price per item, converted to the shown amount and rounded per item like the quote.
	 *
	 * @param string $label    Label.
	 * @param float  $price    Price of one item.
	 * @param int    $quantity Items rented.
	 * @param string $type     Line type (see lines()).
	 * @return array{label: string, amount: array{amount: float, formatted: string}, type: string}
	 */
	private function line( string $label, float $price, int $quantity, string $type = 'unit' ): array {
		return $this->shown_line( $label, $this->money( $this->money( $this->shown( $price ) ) * $quantity ), $type );
	}

	/**
	 * Shown amount of a price. A negative price (such as a low-season adjustment) is converted
	 * as a positive one and keeps its sign, because WooCommerce's display functions turn
	 * negative prices into 0.
	 *
	 * @param float $price Price.
	 * @return float
	 */
	private function shown( float $price ): float {
		return $price < 0 ? -( $this->display )( -$price ) : ( $this->display )( $price );
	}

	/**
	 * An amount rounded to the shown decimals, float noise cut off first.
	 *
	 * @param float $amount Amount.
	 * @return float
	 */
	private function money( float $amount ): float {
		return round( round( $amount, 8 ), $this->decimals );
	}

	/**
	 * A line for an amount already shown as is.
	 *
	 * @param string $label  Label.
	 * @param float  $amount Shown amount.
	 * @param string $type   Line type (see lines()).
	 * @return array{label: string, amount: array{amount: float, formatted: string}, type: string}
	 */
	private function shown_line( string $label, float $amount, string $type = 'unit' ): array {
		return array(
			'label'  => $label,
			'amount' => array(
				'amount'    => $amount,
				'formatted' => ( $this->format )( $amount ),
			),
			'type'   => $type,
		);
	}

	/**
	 * Formatted shown amount of a rate.
	 *
	 * @param float $rate Rate.
	 * @return string
	 */
	private function text( float $rate ): string {
		return ( $this->format )( $this->shown( $rate ) );
	}

	/**
	 * Formatted shown amount of a rate with every decimal it has (at least 2, at most 4) when the
	 * store's decimals would round it, such as £2.40 (£2 with 20% tax) in a store without
	 * decimals, so the rate times the days matches the amount of the line.
	 *
	 * @param float $rate Rate.
	 * @return string
	 */
	private function exact_text( float $rate ): string {
		// Shown prices come rounded to the store's decimals (WooCommerce rounds the price with
		// tax), so the rate is converted for 10000 units and divided back.
		$shown = round( $this->shown( $rate * self::PRECISION ) / self::PRECISION, 4 );
		for ( $decimals = $this->decimals; $decimals < 4; $decimals++ ) {
			if ( abs( round( $shown, $decimals ) - $shown ) < 1e-9 ) {
				break;
			}
		}
		return $decimals <= $this->decimals ? ( $this->format )( $shown ) : ( $this->format )( $shown, max( 2, $decimals ) );
	}

	/**
	 * Label of a unit line, such as "Days: 3 × £30" or "Extra time: 1 hour 30 minutes at £5 / hour".
	 *
	 * @param array{unit: string, count: int|float, rate: float} $part  Unit, count and rate.
	 * @param bool                                               $extra Whether these units come after the starting package.
	 * @return string
	 */
	private function unit_label( array $part, bool $extra ): string {
		$rate = $this->text( $part['rate'] );

		if ( 'hour' === $part['unit'] ) {
			$time = self::length( 'hour', (int) round( $part['count'] * 60 ) );
			return $extra
				/* translators: 1: extra rental time, such as "1 hour 30 minutes", 2: price per hour, such as "£5". */
				? sprintf( __( 'Extra time: %1$s at %2$s / hour', 'rentpilot' ), $time, $rate )
				/* translators: 1: rental time, such as "2 hours 30 minutes", 2: price per hour, such as "£5". */
				: sprintf( __( 'Time: %1$s at %2$s / hour', 'rentpilot' ), $time, $rate );
		}

		$count = (int) $part['count'];
		switch ( $part['unit'] ) {
			case 'week':
				/* translators: 1: number of weeks, 2: price per week. */
				return sprintf( __( 'Weeks: %1$d × %2$s', 'rentpilot' ), $count, $rate );
			case 'month':
				/* translators: 1: number of months, 2: price per month. */
				return sprintf( __( 'Months: %1$d × %2$s', 'rentpilot' ), $count, $rate );
			default:
				/* translators: 1: number of days, 2: price per day. */
				return sprintf( __( 'Days: %1$d × %2$s', 'rentpilot' ), $count, $rate );
		}
	}

	/**
	 * Length of a rental in words: days for date rentals, hours and minutes for hourly ones.
	 *
	 * @param string $base_unit Base unit.
	 * @param int    $minutes   Minutes.
	 * @return string
	 */
	public static function length( string $base_unit, int $minutes ): string {
		if ( 'hour' !== $base_unit ) {
			return UnitLabels::count( 'day', intdiv( $minutes, 1440 ) );
		}

		$hours = intdiv( $minutes, 60 );
		$rest  = $minutes % 60;
		if ( 0 === $rest ) {
			return UnitLabels::count( 'hour', $hours );
		}
		/* translators: %d: number of minutes. */
		$text = sprintf( _n( '%d minute', '%d minutes', $rest, 'rentpilot' ), $rest );
		return $hours > 0 ? UnitLabels::count( 'hour', $hours ) . ' ' . $text : $text;
	}

	/**
	 * A percentage without needless decimals: 10, 12.5.
	 *
	 * @param float $value Value.
	 * @return string
	 */
	public static function number( float $value ): string {
		return rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * Units in words, such as "1 month and 1 week".
	 *
	 * @param list<array{unit: string, count: int}> $units Units (billed_units()).
	 * @return string
	 */
	public static function billed_text( array $units ): string {
		$labels = array();
		foreach ( $units as $part ) {
			$labels[] = UnitLabels::count( (string) $part['unit'], (int) $part['count'] );
		}
		return array() === $labels ? '' : wp_sprintf( '%l', $labels );
	}

	/**
	 * The units a date rental is billed as, longest first, such as 1 month and 1 week. Empty for
	 * hourly rentals, which are billed by the minute.
	 *
	 * @param Quote $quote Quote.
	 * @return list<array{unit: string, count: int}>
	 */
	public static function billed_units( Quote $quote ): array {
		$units = array();
		foreach ( $quote->breakdown()['units'] as $part ) {
			if ( 'hour' === $part['unit'] || (int) $part['count'] <= 0 ) {
				return array();
			}
			$units[] = array(
				'unit'  => (string) $part['unit'],
				'count' => (int) $part['count'],
			);
		}
		return $units;
	}
}
