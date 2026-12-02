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
	 * Shown amount of a price (for example with or without tax).
	 *
	 * @var callable(float): float
	 */
	private $display;

	/**
	 * Formatted text of an amount.
	 *
	 * @var callable(float): string
	 */
	private $format;

	/**
	 * Create the summary builder.
	 *
	 * @param callable(float): float  $display Shown amount of a price.
	 * @param callable(float): string $format  Formatted text of an amount.
	 */
	public function __construct( callable $display, callable $format ) {
		$this->display = $display;
		$this->format  = $format;
	}

	/**
	 * Length of the rental and how it is charged, such as "2 hours 15 minutes, charged as 3 hours".
	 *
	 * @param string $base_unit Base unit.
	 * @param int    $minutes   Length of the rental in minutes.
	 * @param int    $units     Charged length in base units.
	 * @param int    $quantity  Items rented.
	 * @return string
	 */
	public function rental_time( string $base_unit, int $minutes, int $units, int $quantity ): string {
		$text    = self::length( $base_unit, $minutes );
		$charged = $units * ( RentalSettings::UNIT_MINUTES[ $base_unit ] ?? 0 );
		if ( $charged > $minutes ) {
			/* translators: 1: rental length, such as "2 hours 15 minutes", 2: charged length, such as "3 hours". */
			$text = sprintf( __( '%1$s, charged as %2$s', 'rentpilot' ), $text, UnitLabels::count( $base_unit, $units ) );
		}
		if ( $quantity > 1 ) {
			/* translators: 1: rental length, 2: number of items. */
			$text = sprintf( __( '%1$s, %2$s', 'rentpilot' ), $text, sprintf( _n( '%d item', '%d items', $quantity, 'rentpilot' ), $quantity ) );
		}
		return $text;
	}

	/**
	 * Price lines of a quote; their amounts add up to the shown rental price.
	 *
	 * @param Quote  $quote     Quote.
	 * @param string $base_unit Base unit.
	 * @param int    $quantity  Items rented.
	 * @return list<array{label: string, amount: array{amount: float, formatted: string}}>
	 */
	public function lines( Quote $quote, string $base_unit, int $quantity ): array {
		$breakdown = $quote->breakdown();
		$lines     = array();

		if ( null !== $breakdown['package'] ) {
			$lines[] = $this->line(
				/* translators: %s: package length, such as "3 hours". */
				sprintf( __( 'Starting package (first %s)', 'rentpilot' ), UnitLabels::count( 'hour', $breakdown['package']['hours'] ) ),
				$breakdown['package']['price'] * $quantity
			);
		}

		foreach ( $breakdown['units'] as $part ) {
			$extra   = null !== $breakdown['package'] && $base_unit === $part['unit'];
			$lines[] = $this->line(
				sprintf( self::unit_line_format( $part['unit'], $extra ), $part['count'], $this->text( $part['rate'] ) ),
				$part['count'] * $part['rate'] * $quantity
			);
		}

		// Whatever is left between the lines and the shown price: the discount (or a filter's change).
		$shown = ( $this->display )( $quote->rental() );
		$rest  = round( $shown - array_sum( array_column( array_column( $lines, 'amount' ), 'amount' ) ), 6 );
		if ( $quote->discount() > 0 ) {
			$lines[] = $this->shown_line(
				/* translators: %s: discount percentage. */
				sprintf( __( 'Long rental discount (%s%%)', 'rentpilot' ), self::number( $quote->discount() ) ),
				$rest
			);
		} elseif ( 0.0 !== $rest ) {
			$lines[] = $this->shown_line( __( 'Price adjustment', 'rentpilot' ), $rest );
		}

		return $lines;
	}

	/**
	 * A line for a price, converted to the shown amount.
	 *
	 * @param string $label Label.
	 * @param float  $price Price.
	 * @return array{label: string, amount: array{amount: float, formatted: string}}
	 */
	private function line( string $label, float $price ): array {
		return $this->shown_line( $label, ( $this->display )( $price ) );
	}

	/**
	 * A line for an amount already shown as is.
	 *
	 * @param string $label  Label.
	 * @param float  $amount Shown amount.
	 * @return array{label: string, amount: array{amount: float, formatted: string}}
	 */
	private function shown_line( string $label, float $amount ): array {
		return array(
			'label'  => $label,
			'amount' => array(
				'amount'    => $amount,
				'formatted' => ( $this->format )( $amount ),
			),
		);
	}

	/**
	 * Formatted shown amount of a rate.
	 *
	 * @param float $rate Rate.
	 * @return string
	 */
	private function text( float $rate ): string {
		return ( $this->format )( ( $this->display )( $rate ) );
	}

	/**
	 * Label format of a unit line: count, then the formatted rate.
	 *
	 * @param string $unit  Unit.
	 * @param bool   $extra Whether these units come after the starting package.
	 * @return string
	 */
	private static function unit_line_format( string $unit, bool $extra ): string {
		if ( $extra ) {
			/* translators: 1: number of extra hours, 2: price per hour. */
			return __( 'Extra hours: %1$d × %2$s', 'rentpilot' );
		}
		switch ( $unit ) {
			case 'hour':
				/* translators: 1: number of hours, 2: price per hour. */
				return __( 'Hours: %1$d × %2$s', 'rentpilot' );
			case 'week':
				/* translators: 1: number of weeks, 2: price per week. */
				return __( 'Weeks: %1$d × %2$s', 'rentpilot' );
			case 'month':
				/* translators: 1: number of months, 2: price per month. */
				return __( 'Months: %1$d × %2$s', 'rentpilot' );
			default:
				/* translators: 1: number of days, 2: price per day. */
				return __( 'Days: %1$d × %2$s', 'rentpilot' );
		}
	}

	/**
	 * Length of a rental in words: days for date rentals, hours and minutes for hourly ones.
	 *
	 * @param string $base_unit Base unit.
	 * @param int    $minutes   Minutes.
	 * @return string
	 */
	private static function length( string $base_unit, int $minutes ): string {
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
	private static function number( float $value ): string {
		return rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
	}
}
