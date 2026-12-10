<?php
/**
 * A rental line in the cart.
 *
 * @package RentPilot
 */

namespace RentPilot\Cart;

use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\Extras;
use RentPilot\Rental\PeriodFactory;
use RentPilot\Rental\RentalPeriod;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the rental data RentPilot stores on a cart item:
 *
 * - `rentpilot`: the period as the customer chose it (`start`, `end`). It is part of the cart
 *   item key, so the same product for another period is a separate line.
 * - `rentpilot_hold`: the booking that keeps the items (`id`): a hold, or the reservation of an
 *   order that is not paid yet. It is added after the line exists, so it never changes the
 *   line's key; its expiry is only kept in the bookings table.
 * - `rentpilot_extras` (since 1.1.0): keys of the extras chosen with the rental, only when there
 *   are any. Part of the item key, so the same period with other extras is a separate line.
 */
final class RentalLine {

	/**
	 * Cart item key of the period.
	 */
	const PERIOD_KEY = 'rentpilot';

	/**
	 * Cart item key of the hold.
	 */
	const HOLD_KEY = 'rentpilot_hold';

	/**
	 * Cart item key of the chosen extras.
	 */
	const EXTRAS_KEY = 'rentpilot_extras';

	/**
	 * Product.
	 *
	 * @var RentalProduct
	 */
	private $product;

	/**
	 * Rental settings.
	 *
	 * @var array<string, mixed>
	 */
	private $settings;

	/**
	 * Start input.
	 *
	 * @var string
	 */
	private $start;

	/**
	 * End input.
	 *
	 * @var string
	 */
	private $end;

	/**
	 * Quantity.
	 *
	 * @var int
	 */
	private $qty;

	/**
	 * Hold ID, 0 for none.
	 *
	 * @var int
	 */
	private $hold_id;

	/**
	 * Extras as stored on the cart item.
	 *
	 * @var list<string>
	 */
	private $extras;

	/**
	 * Create a line.
	 *
	 * @param RentalProduct $product Product.
	 * @param string        $start   Start input.
	 * @param string        $end     End input.
	 * @param int           $qty     Quantity.
	 * @param int           $hold_id Hold ID.
	 * @param string[]      $extras  Extra keys stored on the cart item.
	 */
	public function __construct( RentalProduct $product, string $start, string $end, int $qty, int $hold_id = 0, array $extras = array() ) {
		$this->product  = $product;
		$this->settings = RentalSettings::get( $product );
		$this->start    = $start;
		$this->end      = $end;
		$this->qty      = max( 1, $qty );
		$this->hold_id  = $hold_id;
		$this->extras   = Extras::keys( $extras );
	}

	/**
	 * The rental line of a cart item, null when the item is not a rental with a period.
	 *
	 * @param array<string, mixed> $item Cart item.
	 * @return self|null
	 */
	public static function from_cart_item( array $item ): ?self {
		$product = $item['data'] ?? null;
		$period  = $item[ self::PERIOD_KEY ] ?? null;
		if ( ! $product instanceof RentalProduct || ! is_array( $period ) || ! isset( $period['start'], $period['end'] ) ) {
			return null;
		}

		$hold = is_array( $item[ self::HOLD_KEY ] ?? null ) ? $item[ self::HOLD_KEY ] : array();
		return new self(
			$product,
			(string) $period['start'],
			(string) $period['end'],
			(int) ( $item['quantity'] ?? 1 ),
			(int) ( $hold['id'] ?? 0 ),
			Extras::keys( $item[ self::EXTRAS_KEY ] ?? array() )
		);
	}

	/**
	 * Cart item data of a period.
	 *
	 * @param string $start Start input.
	 * @param string $end   End input.
	 * @return array{start: string, end: string}
	 */
	public static function period_data( string $start, string $end ): array {
		return array(
			'start' => $start,
			'end'   => $end,
		);
	}

	/**
	 * Product.
	 *
	 * @return RentalProduct
	 */
	public function product(): RentalProduct {
		return $this->product;
	}

	/**
	 * Rental settings.
	 *
	 * @return array<string, mixed>
	 */
	public function settings(): array {
		return $this->settings;
	}

	/**
	 * Start input.
	 *
	 * @return string
	 */
	public function start(): string {
		return $this->start;
	}

	/**
	 * End input (the return date of date rentals).
	 *
	 * @return string
	 */
	public function end(): string {
		return $this->end;
	}

	/**
	 * Quantity.
	 *
	 * @return int
	 */
	public function qty(): int {
		return $this->qty;
	}

	/**
	 * Hold ID, 0 for none.
	 *
	 * @return int
	 */
	public function hold_id(): int {
		return $this->hold_id;
	}

	/**
	 * Extras of the line: the chosen ones the product still offers, plus any required ones.
	 *
	 * @since 1.1.0
	 *
	 * @return list<string>
	 */
	public function extras(): array {
		return Extras::selection( $this->settings, $this->extras );
	}

	/**
	 * Extra keys as stored on the cart item, part of its key.
	 *
	 * @since 1.1.0
	 *
	 * @return list<string>
	 */
	public function stored_extras(): array {
		return $this->extras;
	}

	/**
	 * Whether the rental is picked by time rather than by date.
	 *
	 * @return bool
	 */
	public function uses_time(): bool {
		return PeriodFactory::uses_time( $this->settings );
	}

	/**
	 * The period, null when the stored input is no longer valid.
	 *
	 * @return RentalPeriod|null
	 */
	public function period(): ?RentalPeriod {
		try {
			return PeriodFactory::for_store()->from_input( $this->settings, $this->start, $this->end );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}
}
