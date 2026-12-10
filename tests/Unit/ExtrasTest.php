<?php
/**
 * Tests for rental extras: the list, the chosen ones, their price lines and their stock.
 *
 * @package RentPilot
 */

namespace RentPilot\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RentPilot\Frontend\QuoteSummary;
use RentPilot\Order\OrderBookings;
use RentPilot\Product\RentalSettings;
use RentPilot\Rental\AvailabilityService;
use RentPilot\Rental\Booking;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\Calendar;
use RentPilot\Rental\Extras;
use RentPilot\Rental\HoldService;
use RentPilot\Rental\PeriodFactory;
use RentPilot\Rental\PriceCalculator;
use RentPilot\Rental\QuoteService;
use RentPilot\Rental\RentalPeriod;
use RentPilot\Rental\StoreSchedule;
use RentPilot\Tests\Support\InMemoryBookingRepository;

require_once dirname( __DIR__ ) . '/Support/wc-stubs.php';

/**
 * The `rentpilot_rental_extras` and `rentpilot_extra_lines` filters, and extras in quotes,
 * holds and reservations.
 */
final class ExtrasTest extends TestCase {

	const TIMEZONE = 'Asia/Ho_Chi_Minh';

	const PRODUCT = 91;

	/**
	 * In-memory bookings.
	 *
	 * @var InMemoryBookingRepository
	 */
	private $repository;

	/**
	 * Set up an empty bookings table and a helmet (stock 3), a battery (no stock) and a
	 * required waiver, each priced at a flat amount per item.
	 */
	protected function setUp(): void {
		$this->repository = new InMemoryBookingRepository();
		$this->offer(
			array(
				array(
					'key'   => 'helmet',
					'label' => 'Helmet',
					'stock' => 3,
					'price' => 2.0,
				),
				array(
					'key'   => 'battery',
					'label' => 'Battery',
					'price' => 5.0,
				),
				array(
					'key'      => 'waiver',
					'label'    => 'Damage waiver',
					'required' => true,
					'price'    => 1.5,
				),
			)
		);
		add_filter(
			'rentpilot_extra_lines',
			static function ( $lines, $chosen ) {
				foreach ( $chosen as $key => $extra ) {
					$lines[] = array(
						'key'    => $key,
						'label'  => $extra['label'],
						'amount' => $extra['price'],
					);
				}
				return $lines;
			},
			10,
			2
		);
	}

	/**
	 * Remove test filters.
	 */
	protected function tearDown(): void {
		remove_all_filters( 'rentpilot_rental_extras' );
		remove_all_filters( 'rentpilot_extra_lines' );
		remove_all_filters( 'rentpilot_deposit' );
		remove_all_filters( 'rentpilot_length_discount' );
		parent::tearDown();
	}

	/**
	 * Offer some extras.
	 *
	 * @param array<int, mixed> $extras Extras.
	 */
	private function offer( array $extras ): void {
		remove_all_filters( 'rentpilot_rental_extras' );
		add_filter(
			'rentpilot_rental_extras',
			static function () use ( $extras ) {
				return $extras;
			}
		);
	}

	/**
	 * Daily settings at 30 a day, some items.
	 *
	 * @param int $units Items.
	 * @return array<string, mixed>
	 */
	private function settings( int $units = 5 ): array {
		$settings                            = RentalSettings::defaults();
		$settings['units']                   = $units;
		$settings['pricing']['rates']['day'] = '30';
		return $settings;
	}

	/**
	 * A period of some days.
	 *
	 * @param int $days Days.
	 * @return RentalPeriod
	 */
	private function period( int $days ): RentalPeriod {
		$start = new \DateTimeImmutable( '2026-12-10 00:00', new \DateTimeZone( 'UTC' ) );
		return new RentalPeriod( $start, $start->modify( '+' . $days . ' days' ), $days * 1440 );
	}

	/**
	 * Hold service on the in-memory table.
	 *
	 * @return HoldService
	 */
	private function holds(): HoldService {
		return new HoldService(
			$this->repository,
			$this->quotes(),
			static function (): bool {
				return false;
			}
		);
	}

	/**
	 * Quote service on the in-memory table.
	 *
	 * @return QuoteService
	 */
	private function quotes(): QuoteService {
		return new QuoteService( new AvailabilityService( $this->repository ), new PriceCalculator( 2 ), new PeriodFactory( new \DateTimeZone( self::TIMEZONE ) ) );
	}

	/**
	 * Rules with no closed days.
	 *
	 * @return BookingRules
	 */
	private function rules(): BookingRules {
		return new BookingRules( new StoreSchedule(), new \DateTimeZone( self::TIMEZONE ), 365 );
	}

	/**
	 * A fixed "now".
	 *
	 * @return \DateTimeImmutable
	 */
	private function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( '2026-12-01 10:00', new \DateTimeZone( self::TIMEZONE ) );
	}

	/**
	 * A reserved booking of some items with some extras, for days of December.
	 *
	 * @param string   $first  First day.
	 * @param string   $last   Last day.
	 * @param int      $qty    Items.
	 * @param string[] $extras Extras.
	 * @param int      $buffer Buffer minutes.
	 * @return Booking
	 */
	private function booked( string $first, string $last, int $qty, array $extras, int $buffer = 0 ): Booking {
		$period          = ( new PeriodFactory( new \DateTimeZone( self::TIMEZONE ) ) )->from_dates( $first, $last );
		$booking         = Booking::create( self::PRODUCT, $period, $buffer, $qty );
		$booking->extras = $extras;
		$this->repository->insert( $booking );
		return $booking;
	}

	/**
	 * Only extras with a valid, unique key and a label are offered; stock is a whole number.
	 */
	public function test_definitions_are_cleaned(): void {
		$this->offer(
			array(
				array(
					'key'   => 'ok',
					'label' => ' Helmet ',
					'stock' => '2',
				),
				array(
					'key'   => 'Bad Key',
					'label' => 'Bad',
				),
				array(
					'key'   => 'nolabel',
					'label' => '',
				),
				array(
					'key'   => 'ok',
					'label' => 'Duplicate',
				),
				array(
					'key'   => 'free',
					'label' => 'Unlimited',
					'stock' => '',
				),
				'not an array',
			)
		);

		$definitions = Extras::definitions( $this->settings() );
		$this->assertSame( array( 'ok', 'free' ), array_keys( $definitions ) );
		$this->assertSame( 'Helmet', $definitions['ok']['label'] );
		$this->assertSame( 2, $definitions['ok']['stock'] );
		$this->assertFalse( $definitions['ok']['required'] );
		$this->assertNull( $definitions['free']['stock'] );
	}

	/**
	 * Required extras are always chosen; unknown and invalid keys are dropped; the product's
	 * order is kept.
	 */
	public function test_selection_adds_required_and_drops_unknown(): void {
		$this->assertSame( array( 'waiver' ), Extras::selection( $this->settings(), array() ) );
		$this->assertSame( array( 'helmet', 'battery', 'waiver' ), Extras::selection( $this->settings(), array( 'battery', 'gone', 'helmet', '<b>', 'helmet' ) ) );
		$this->assertSame( array( 'helmet', 'waiver' ), Extras::selection( $this->settings(), 'helmet' ) );
	}

	/**
	 * Without extras the quote is as before: no lines, the price is the rental price.
	 */
	public function test_quote_without_extras(): void {
		$quote = ( new PriceCalculator( 2 ) )->quote( $this->settings(), 3 * 1440, 2, $this->period( 3 ) );

		$this->assertNotNull( $quote );
		$this->assertSame( array(), $quote->extras() );
		$this->assertSame( 180.0, $quote->rental() );
		$this->assertSame( 0.0, $quote->extras_total() );
		$this->assertSame( 180.0, $quote->price() );
	}

	/**
	 * Extras are charged once per item, on top of the rental price, in the product's order.
	 */
	public function test_extras_are_added_per_item(): void {
		$quote = ( new PriceCalculator( 2 ) )->quote( $this->settings(), 3 * 1440, 2, $this->period( 3 ), array( 'waiver', 'helmet' ) );

		$this->assertNotNull( $quote );
		$this->assertSame( array( 'helmet', 'waiver' ), array_column( $quote->extras(), 'key' ) );
		$this->assertSame( 180.0, $quote->rental() );
		$this->assertSame( 7.0, $quote->extras_total() );
		$this->assertSame( 187.0, $quote->price() );
		$this->assertSame( 187.0, $quote->total() );
	}

	/**
	 * The long rental discount never applies to extras.
	 */
	public function test_discount_does_not_touch_extras(): void {
		add_filter(
			'rentpilot_length_discount',
			static function () {
				return 50.0;
			}
		);
		$quote = ( new PriceCalculator( 2 ) )->quote( $this->settings(), 2 * 1440, 1, $this->period( 2 ), array( 'battery' ) );

		$this->assertNotNull( $quote );
		$this->assertSame( 30.0, $quote->rental() );
		$this->assertSame( 5.0, $quote->extras_total() );
	}

	/**
	 * The deposit is worked out on the rental price; the extras are passed so an add-on may
	 * include them.
	 */
	public function test_deposit_gets_extras_in_context(): void {
		$seen = null;
		add_filter(
			'rentpilot_deposit',
			static function ( $deposit, $settings, $per_item, $context ) use ( &$seen ) {
				$seen = $context;
				return $deposit + $per_item * 0.1;
			},
			10,
			4
		);
		$quote = ( new PriceCalculator( 2 ) )->quote( $this->settings(), 1440, 2, $this->period( 1 ), array( 'helmet', 'battery' ) );

		$this->assertNotNull( $quote );
		$this->assertSame( array( 'extras' => 7.0 ), $seen );
		$this->assertSame( 6.0, $quote->deposit() );
	}

	/**
	 * Lines for extras that were not chosen, duplicates and negative amounts are left out;
	 * amounts are rounded to the price decimals; an empty label falls back to the extra's name.
	 */
	public function test_bad_lines_are_dropped(): void {
		remove_all_filters( 'rentpilot_extra_lines' );
		add_filter(
			'rentpilot_extra_lines',
			static function () {
				return array(
					array(
						'key'    => 'battery',
						'label'  => '',
						'amount' => 1.005,
						'meta'   => array(
							'price' => 1.005,
							'list'  => array( 1 ),
						),
					),
					array(
						'key'    => 'battery',
						'amount' => 9,
					),
					array(
						'key'    => 'helmet',
						'amount' => 3,
					),
					array(
						'key'    => 'waiver',
						'amount' => -1,
					),
				);
			}
		);
		$quote = ( new PriceCalculator( 2 ) )->quote( $this->settings(), 1440, 1, $this->period( 1 ), array( 'battery', 'waiver' ) );

		$this->assertNotNull( $quote );
		$this->assertSame(
			array(
				array(
					'key'    => 'battery',
					'label'  => 'Battery',
					'amount' => 1.01,
					'meta'   => array( 'price' => 1.005 ),
				),
			),
			$quote->extras()
		);
	}

	/**
	 * Extra lines read like the price lines: the rate filled in, the item count added; they
	 * come after the rental lines and are not part of the rental price.
	 */
	public function test_summary_lines(): void {
		remove_all_filters( 'rentpilot_extra_lines' );
		add_filter(
			'rentpilot_extra_lines',
			static function () {
				return array(
					array(
						'key'    => 'helmet',
						'label'  => 'Helmet ({rate} / day × 3 days)',
						'amount' => 6,
						'rate'   => 2,
					),
				);
			}
		);
		$quote   = ( new PriceCalculator( 2 ) )->quote( $this->settings(), 3 * 1440, 2, $this->period( 3 ), array( 'helmet' ) );
		$summary = new QuoteSummary(
			static function ( float $price ): float {
				return $price;
			},
			static function ( float $amount ): string {
				return '£' . rtrim( rtrim( number_format( $amount, 2, '.', '' ), '0' ), '.' );
			},
			2
		);

		$this->assertNotNull( $quote );
		$lines = $summary->lines( $quote, 'day', 2 );
		$this->assertSame( array( 'unit', 'extra' ), array_column( $lines, 'type' ) );
		$this->assertSame( 'Helmet (£2 / day × 3 days) × 2 items', $lines[1]['label'] );
		$this->assertSame( 12.0, $lines[1]['amount']['amount'] );
		$this->assertSame( 180.0, $lines[0]['amount']['amount'] );
		$this->assertSame( 12.0, $summary->extras_amount( $quote, 2 ) );
	}

	/**
	 * Stock is counted over time like items: the most booked at the same moment, buffer
	 * included; bookings without the extra do not count.
	 */
	public function test_stock_overlap(): void {
		$this->booked( '2026-12-10', '2026-12-11', 2, array( 'helmet' ) );
		$this->booked( '2026-12-12', '2026-12-13', 1, array( 'helmet', 'battery' ) );
		$this->booked( '2026-12-10', '2026-12-13', 2, array( 'battery' ) );

		$availability = new AvailabilityService( $this->repository );
		$factory      = new PeriodFactory( new \DateTimeZone( self::TIMEZONE ) );
		$now          = $this->now();

		// Both helmet bookings fall in the 10th–13th, but never at the same time: 2 are used at most.
		$this->assertSame( array( 'helmet' => 1 ), $availability->free_extras( self::PRODUCT, $this->settings(), $factory->from_dates( '2026-12-10', '2026-12-13' ), array( 'helmet' => 3 ), $now ) );
		$this->assertSame( array( 'helmet' => 2 ), $availability->free_extras( self::PRODUCT, $this->settings(), $factory->from_dates( '2026-12-12', '2026-12-14' ), array( 'helmet' => 3 ), $now ) );
		$this->assertSame( array( 'helmet' => 3 ), $availability->free_extras( self::PRODUCT, $this->settings(), $factory->from_dates( '2026-12-14', '2026-12-15' ), array( 'helmet' => 3 ), $now ) );

		// A one-day buffer keeps the helmets of the 12th–13th booking until the end of the 14th.
		$settings                    = $this->settings();
		$settings['rules']['buffer'] = array(
			'value' => 1,
			'unit'  => 'day',
		);
		$this->booked( '2026-12-14', '2026-12-14', 2, array( 'helmet' ), 1440 );
		$this->assertSame( array( 'helmet' => 1 ), $availability->free_extras( self::PRODUCT, $settings, $factory->from_dates( '2026-12-15', '2026-12-15' ), array( 'helmet' => 3 ), $now ) );
	}

	/**
	 * A quote reports an extra that is not free enough, and how many of each are free.
	 */
	public function test_quote_reports_unavailable_extra(): void {
		$this->booked( '2026-12-10', '2026-12-11', 2, array( 'helmet' ) );

		$two = $this->quotes()->quote( self::PRODUCT, $this->settings(), $this->rules(), '2026-12-10', '2026-12-10', 2, $this->now(), 0, array( 'helmet' ) );
		$one = $this->quotes()->quote( self::PRODUCT, $this->settings(), $this->rules(), '2026-12-10', '2026-12-10', 1, $this->now(), 0, array( 'helmet' ) );

		$this->assertSame( array( 'extra_unavailable:helmet' => 'Helmet: only 1 is left for the chosen period.' ), $two->errors() );
		$this->assertSame( array( 'helmet' => 1 ), $two->free_extras() );
		$this->assertSame( array( 'helmet', 'waiver' ), $two->extras() );
		$this->assertTrue( $one->is_bookable() );
	}

	/**
	 * The booking form shows a price next to every extra, chosen or not: every offered extra is
	 * priced for the rental, while the quote and its totals keep the chosen extras only.
	 */
	public function test_offered_extras_are_priced_without_changing_the_quote(): void {
		$result = $this->quotes()->quote( self::PRODUCT, $this->settings(), $this->rules(), '2026-12-10', '2026-12-12', 2, $this->now(), 0, array( 'helmet' ) );
		$quote  = $result->quote();

		$this->assertNotNull( $quote );
		$offered = $this->quotes()->offered_extra_lines( $this->settings(), $result, 2 );
		$this->assertSame( array( 'helmet', 'battery', 'waiver' ), array_column( $offered, 'key' ) );
		$this->assertSame( array( 2.0, 5.0, 1.5 ), array_column( $offered, 'amount' ) );
		$this->assertSame( array( 'helmet', 'waiver' ), array_column( $quote->extras(), 'key' ) );
		$this->assertSame( 7.0, $quote->extras_total() );
		$this->assertSame( 187.0, $quote->price() );

		$summary = new QuoteSummary(
			static function ( float $price ): float {
				return $price * 1.1;
			},
			static function ( float $amount ): string {
				return '£' . number_format( $amount, 2, '.', '' );
			},
			2
		);
		$amounts = $summary->extra_amounts( $offered, 2 );
		$this->assertSame( array( 'helmet', 'battery', 'waiver' ), array_keys( $amounts ) );
		$this->assertSame(
			array(
				'amount'    => 11.0,
				'formatted' => '£11.00',
			),
			$amounts['battery']
		);
		// A chosen extra shows the same amount as its price line, which carries its key.
		$lines = $summary->extra_lines( $quote, 2 );
		$this->assertSame( array( 'helmet', 'waiver' ), array_column( $lines, 'key' ) );
		$this->assertSame( $lines[0]['amount'], $amounts['helmet'] );
		$this->assertSame( $lines[1]['amount'], $amounts['waiver'] );
	}

	/**
	 * Without a price (an invalid period) no extra is priced.
	 */
	public function test_offered_extras_need_a_priced_rental(): void {
		$result = $this->quotes()->quote( self::PRODUCT, $this->settings(), $this->rules(), 'nope', '2026-12-12', 1, $this->now() );

		$this->assertSame( array(), $this->quotes()->offered_extra_lines( $this->settings(), $result, 1 ) );
	}

	/**
	 * A hold keeps its extras, required ones included, and a second cart cannot take helmets
	 * that are held.
	 */
	public function test_hold_keeps_extras_and_blocks_stock(): void {
		$first = $this->holds()->hold( self::PRODUCT, $this->settings(), $this->rules(), '2026-12-10', '2026-12-11', 2, 0, $this->now(), array( 'helmet' ) );
		$this->assertNotNull( $first->booking() );
		$this->assertSame( array( 'helmet', 'waiver' ), $first->booking()->extras );

		$second = $this->holds()->hold( self::PRODUCT, $this->settings(), $this->rules(), '2026-12-11', '2026-12-12', 2, 0, $this->now(), array( 'helmet' ) );
		$this->assertNull( $second->booking() );
		$this->assertSame( array( 'extra_unavailable:helmet' ), array_keys( $second->errors() ) );

		// The same line renewed is not counted against itself.
		$renewed = $this->holds()->hold( self::PRODUCT, $this->settings(), $this->rules(), '2026-12-10', '2026-12-11', 3, $first->booking()->id, $this->now(), array( 'helmet' ) );
		$this->assertNotNull( $renewed->booking() );
	}

	/**
	 * A reservation at checkout checks the extras of the order item.
	 */
	public function test_reserve_checks_extras(): void {
		$this->booked( '2026-12-10', '2026-12-11', 3, array( 'helmet' ) );
		$period = ( new PeriodFactory( new \DateTimeZone( self::TIMEZONE ) ) )->from_dates( '2026-12-10', '2026-12-11' );

		$with    = $this->holds()->reserve( self::PRODUCT, $this->settings(), $this->rules(), $period, 1, 0, 50, 7, $this->now(), $origin, true, array( 'helmet' ) );
		$without = $this->holds()->reserve( self::PRODUCT, $this->settings(), $this->rules(), $period, 1, 0, 51, 8, $this->now(), $origin, true, array( 'battery' ) );

		$this->assertNull( $with );
		$this->assertNotNull( $without );
		$this->assertSame( array( 'battery' ), $without->extras );
	}

	/**
	 * The names of an order item's extras, for the My Account Rentals tab, the admin Rentals list
	 * and the emails: saved labels, in order, without unnamed or invalid rows.
	 */
	public function test_extra_names_of_order_item(): void {
		$item = new \WC_Order_Item_Product();

		$this->assertSame( array(), OrderBookings::extra_names( $item ) );

		$item->meta[ OrderBookings::META_EXTRAS ] = array(
			array(
				'key'   => 'helmet',
				'label' => 'Helmet',
			),
			array(
				'key'   => 'Bad key',
				'label' => 'Ignored',
			),
			array(
				'key'   => 'lock',
				'label' => '',
			),
			'junk',
			array(
				'key'   => 'gps',
				'label' => 'GPS <b>',
			),
		);
		$this->assertSame( array( 'Helmet', 'GPS <b>' ), OrderBookings::extra_names( $item ) );
	}

	/**
	 * When a rental can not be reserved again, short_extras() names the extras that are taken,
	 * and nothing when the items themselves are taken (the product is the reason).
	 */
	public function test_short_extras_names_taken_extras_only(): void {
		$period = ( new PeriodFactory( new \DateTimeZone( self::TIMEZONE ) ) )->from_dates( '2026-12-10', '2026-12-11' );

		// All 3 helmets are out, 2 of the 5 items too: the helmet is the reason.
		$this->booked( '2026-12-10', '2026-12-11', 2, array( 'helmet' ) );
		$this->booked( '2026-12-11', '2026-12-11', 1, array( 'helmet' ) );
		$this->assertSame( array( 'helmet' ), $this->holds()->short_extras( self::PRODUCT, $this->settings(), $period, array( 'helmet', 'battery', 'waiver' ), 1, $this->now() ) );
		$this->assertSame( array(), $this->holds()->short_extras( self::PRODUCT, $this->settings(), $period, array( 'battery' ), 1, $this->now() ) );

		// Only 3 items: none is free, so the product is the reason, not the helmet.
		$this->assertSame( array(), $this->holds()->short_extras( self::PRODUCT, $this->settings( 3 ), $period, array( 'helmet' ), 1, $this->now() ) );
	}

	/**
	 * A required extra with a stock limits the items free in the calendar: nothing can be rented
	 * without it. Its bookings are read with the others, so no query is added.
	 */
	public function test_calendar_counts_required_extra_stock(): void {
		$this->offer(
			array(
				array(
					'key'      => 'insurance',
					'label'    => 'Insurance',
					'required' => true,
					'stock'    => 1,
				),
				array(
					'key'   => 'helmet',
					'label' => 'Helmet',
					'stock' => 1,
				),
			)
		);
		$this->booked( '2026-12-10', '2026-12-10', 1, array( 'insurance' ) );
		$this->booked( '2026-12-12', '2026-12-12', 1, array( 'helmet' ) );

		$zone      = new \DateTimeZone( self::TIMEZONE );
		$intervals = ( new AvailabilityService( $this->repository ) )->intervals( self::PRODUCT, new \DateTimeImmutable( '2026-12-09', $zone ), new \DateTimeImmutable( '2026-12-14', $zone ), $this->now() );
		$calendar  = new Calendar( $this->rules() );
		$days      = $calendar->days( $this->settings( 3 ), '2026-12-10', '2026-12-12', $intervals, $this->now() );

		// 2 of 3 items are free on the 10th, but the only insurance is out.
		$this->assertSame( Calendar::BOOKED, $days['2026-12-10']['status'] );
		$this->assertSame( 0, $days['2026-12-10']['free'] );
		// One insurance for 3 items: a free day is fully available with 1 item, not partly booked.
		$this->assertSame( Calendar::AVAILABLE, $days['2026-12-11']['status'] );
		$this->assertSame( 1, $days['2026-12-11']['free'] );
		// An optional extra does not limit the items.
		$this->assertSame( Calendar::AVAILABLE, $days['2026-12-12']['status'] );

		$this->assertSame( 2, AvailabilityService::free_in( 3, array(), $intervals, ( new \DateTimeImmutable( '2026-12-10', $zone ) )->getTimestamp(), ( new \DateTimeImmutable( '2026-12-11', $zone ) )->getTimestamp() ) );
		$this->assertSame( 1, AvailabilityService::capacity( 3, array( 'insurance' => 1 ) ) );
		$this->assertSame( 3, AvailabilityService::capacity( 3, array() ) );
	}

	/**
	 * Every item is rented with one of each required extra, so the most items that can be
	 * rented for a period (the booking form and Cart block quantity maximum) is no more than the
	 * free stock of a required extra. An optional extra does not lower it.
	 */
	public function test_required_extra_stock_limits_free_capacity(): void {
		$this->offer(
			array(
				array(
					'key'      => 'insurance',
					'label'    => 'Insurance',
					'required' => true,
					'stock'    => 2,
					'price'    => 1.0,
				),
				array(
					'key'   => 'helmet',
					'label' => 'Helmet',
					'stock' => 1,
					'price' => 2.0,
				),
			)
		);
		$booking  = $this->booked( '2026-12-10', '2026-12-10', 1, array( 'insurance' ) );
		$factory  = new PeriodFactory( new \DateTimeZone( self::TIMEZONE ) );
		$settings = $this->settings( 5 );
		$quotes   = $this->quotes();

		// 4 of 5 items are free on the 10th, but only 1 insurance.
		$this->assertSame( 1, $quotes->free_capacity( self::PRODUCT, $settings, $factory->from_dates( '2026-12-10', '2026-12-10' ), $this->now() ) );
		// A free day: 2 insurances for 5 items; the single helmet is optional and does not count.
		$this->assertSame( 2, $quotes->free_capacity( self::PRODUCT, $settings, $factory->from_dates( '2026-12-11', '2026-12-11' ), $this->now() ) );
		// The cart line's own booking is left out.
		$this->assertSame( 2, $quotes->free_capacity( self::PRODUCT, $settings, $factory->from_dates( '2026-12-10', '2026-12-10' ), $this->now(), $booking->id ) );
		// Fewer items than insurances: the items are the limit.
		$this->assertSame( 1, $quotes->free_capacity( self::PRODUCT, $this->settings( 2 ), $factory->from_dates( '2026-12-10', '2026-12-10' ), $this->now() ) );

		// The quote sends the same number to the booking form, whatever quantity was asked for.
		$one = $quotes->quote( self::PRODUCT, $settings, $this->rules(), '2026-12-10', '2026-12-10', 1, $this->now() );
		$two = $quotes->quote( self::PRODUCT, $settings, $this->rules(), '2026-12-10', '2026-12-10', 2, $this->now() );
		$this->assertTrue( $one->is_bookable() );
		$this->assertSame( 1, $one->free_units() );
		$this->assertSame( 1, $two->free_units() );
		$this->assertArrayHasKey( 'extra_unavailable:insurance', $two->errors() );
		$this->assertSame( 2, $quotes->quote( self::PRODUCT, $settings, $this->rules(), '2026-12-11', '2026-12-11', 1, $this->now(), 0, array( 'helmet' ) )->free_units() );
		// Not checked: no number.
		$this->assertNull( $quotes->quote( self::PRODUCT, $settings, $this->rules(), 'bad', '2026-12-11', 1, $this->now() )->free_units() );
	}

	/**
	 * With tax added to shown prices and no decimals in the store, the rate of an extra charged
	 * per day keeps its decimals, so it times the days is the amount of the line: £2 + 20% tax is
	 * "£2.40 / day × 3 days" = £7, not "£2 / day × 3 days" = £7.
	 */
	public function test_summary_rate_keeps_decimals_the_store_would_round(): void {
		remove_all_filters( 'rentpilot_extra_lines' );
		add_filter(
			'rentpilot_extra_lines',
			static function () {
				return array(
					array(
						'key'    => 'helmet',
						'label'  => 'Helmet ({rate} / day × 3 days)',
						'amount' => 6,
						'rate'   => 2,
					),
				);
			}
		);
		$quote   = ( new PriceCalculator( 0 ) )->quote( $this->settings(), 3 * 1440, 1, $this->period( 3 ), array( 'helmet' ) );
		$format  = static function ( float $amount, int $decimals = -1 ): string {
			return '£' . number_format( $amount, $decimals >= 0 ? $decimals : 0, '.', '' );
		};
		$taxed   = new QuoteSummary(
			static function ( float $price ): float {
				return $price * 1.2;
			},
			$format,
			0
		);
		$untaxed = new QuoteSummary(
			static function ( float $price ): float {
				return $price;
			},
			$format,
			0
		);

		$this->assertNotNull( $quote );
		$line = $taxed->extra_lines( $quote, 1 )[0];
		$this->assertSame( 'Helmet (£2.40 / day × 3 days)', $line['label'] );
		$this->assertSame( 7.0, $line['amount']['amount'] );
		// A rate the store shows exactly keeps the store's decimals.
		$this->assertSame( 'Helmet (£2 / day × 3 days)', $untaxed->extra_lines( $quote, 1 )[0]['label'] );
	}
}
