<?php
/**
 * Rental booking form on the storefront.
 *
 * @package RentPilot
 */

namespace RentPilot\Frontend;

use RentPilot\Product\RentalProduct;
use RentPilot\Product\RentalSettings;
use RentPilot\Product\UnitLabels;
use RentPilot\Rental\BookingRules;
use RentPilot\Rental\Extras;
use RentPilot\Rental\PeriodFactory;
use RentPilot\Rental\AvailabilityService;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the booking form of a rental product. The same renderer serves the product page
 * (classic and block themes), the "Rental booking form" block and the shortcode.
 */
final class BookingForm {

	/**
	 * Shortcode tag.
	 */
	const SHORTCODE = 'rentpilot_booking_form';

	/**
	 * Template of the form, overridable in `yourtheme/woocommerce/rentpilot/`.
	 */
	const TEMPLATE = 'single-product/add-to-cart/rental.php';

	/**
	 * Products whose form is already on the page.
	 *
	 * @var array<int, true>
	 */
	private $rendered = array();

	/**
	 * Hook into WordPress and WooCommerce.
	 */
	public function register(): void {
		add_action( 'woocommerce_rental_add_to_cart', array( $this, 'output_add_to_cart' ), 30 );
		add_action( 'init', array( $this, 'register_block_and_shortcode' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'require_dates' ), 10, 2 );
	}

	/**
	 * Register the block and the shortcode.
	 */
	public function register_block_and_shortcode(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		register_block_type( RENTPILOT_PATH . 'blocks/booking-form', array( 'render_callback' => array( $this, 'render_block' ) ) );
	}

	/**
	 * Print the form in place of the add-to-cart form of a rental product.
	 */
	public function output_add_to_cart(): void {
		global $product;
		if ( ! $product instanceof RentalProduct ) {
			return;
		}
		$args = $this->template_args( $product, true );
		if ( null !== $args ) {
			// Printed by the template, which escapes every value; WooCommerce's add-to-cart form hooks fire inside it.
			wc_get_template( self::TEMPLATE, $args, WC()->template_path() . 'rentpilot/', RENTPILOT_PATH . 'templates/' );
		}
	}

	/**
	 * `[rentpilot_booking_form id="123"]`: the form of a product, or of the current product without an ID.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'id' => 0 ), (array) $atts, self::SHORTCODE );
		$id   = absint( $atts['id'] );

		$product = RentalProduct::find_public( $id > 0 ? $id : (int) get_the_ID() );
		return null === $product ? '' : $this->render( $product );
	}

	/**
	 * Server render of the "Rental booking form" block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $content    Inner content (none).
	 * @param \WP_Block|null       $block      Block instance.
	 * @return string
	 */
	public function render_block( $attributes, $content = '', $block = null ): string {
		unset( $content );
		$id = absint( $attributes['productId'] ?? 0 );
		if ( 0 === $id && $block instanceof \WP_Block ) {
			$id = absint( $block->context['postId'] ?? 0 );
		}

		$product = RentalProduct::find_public( $id > 0 ? $id : (int) get_the_ID() );
		if ( null === $product ) {
			return '';
		}

		$html = $this->render( $product );
		return '' === $html ? '' : '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
	}

	/**
	 * HTML of the form of a product; empty when it is already on the page.
	 *
	 * @param RentalProduct $product   Product.
	 * @param bool          $woo_hooks Whether to fire WooCommerce's add-to-cart form hooks (product page only).
	 * @return string
	 */
	public function render( RentalProduct $product, bool $woo_hooks = false ): string {
		$args = $this->template_args( $product, $woo_hooks );
		if ( null === $args ) {
			return '';
		}
		return wc_get_template_html( self::TEMPLATE, $args, WC()->template_path() . 'rentpilot/', RENTPILOT_PATH . 'templates/' );
	}

	/**
	 * Template arguments of the form of a product, and its script enqueued; null when the form is
	 * already on the page.
	 *
	 * @param RentalProduct $product   Product.
	 * @param bool          $woo_hooks Whether to fire WooCommerce's add-to-cart form hooks (product page only).
	 * @return array<string, mixed>|null
	 */
	private function template_args( RentalProduct $product, bool $woo_hooks ): ?array {
		if ( isset( $this->rendered[ $product->get_id() ] ) ) {
			return null;
		}
		$this->rendered[ $product->get_id() ] = true;

		Assets::enqueue_form();
		$settings = RentalSettings::get( $product );

		return array(
			'product'   => $product,
			'config'    => $this->config( $product, $settings ),
			'notes'     => $woo_hooks ? array() : $this->notes( $product, $settings ),
			'woo_hooks' => $woo_hooks,
		);
	}

	/**
	 * Without a rental period a rental product cannot go into the cart.
	 *
	 * Rental periods in the cart come with the cart integration; until then this keeps
	 * `?add-to-cart=` links and other forms from adding a rental without dates.
	 *
	 * @param bool $passed     Whether the item passed validation so far.
	 * @param int  $product_id Product ID.
	 * @return bool
	 */
	public function require_dates( $passed, $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $passed || ! $product instanceof RentalProduct ) {
			return $passed;
		}

		/**
		 * Filters whether a rental product may be added to the cart. The cart integration adds the period check here.
		 *
		 * @since 1.0.0
		 *
		 * @param bool          $allowed Whether the product may be added. Default false.
		 * @param RentalProduct $product Product.
		 */
		if ( apply_filters( 'rentpilot_can_add_to_cart', false, $product ) ) {
			return $passed;
		}

		wc_add_notice( __( 'Please choose your rental dates on the product page.', 'rentpilot' ), 'error' );
		return false;
	}

	/**
	 * Settings the booking form script needs.
	 *
	 * @param RentalProduct        $product  Product.
	 * @param array<string, mixed> $settings Rental settings.
	 * @return array<string, mixed>
	 */
	private function config( RentalProduct $product, array $settings ): array {
		$rules  = BookingRules::for_product( $product );
		$limits = RentalLimits::for_product( $product, $settings );

		$config = array(
			'productId'     => $product->get_id(),
			'mode'          => PeriodFactory::uses_time( $settings ) ? 'time' : 'day',
			'unit'          => $this->price_unit( $settings ),
			'units'         => AvailabilityService::units( $settings ),
			// Most items rented at once: fewer when a required extra has a smaller stock (since 1.1.0).
			'capacity'      => AvailabilityService::capacity( AvailabilityService::units( $settings ), Extras::required_stocks( $settings ) ),
			'minMinutes'    => $rules->min_minutes( $settings ),
			'maxMinutes'    => $rules->max_minutes( $settings ),
			'setMaxMinutes' => $rules->set_max_minutes( $settings ),
			// Kept free after each rental; same-day return times must leave it before the next booking.
			'bufferMinutes' => AvailabilityService::buffer_minutes( $settings ),
			'minLabel'      => $limits->min_label(),
			'maxLabel'      => $limits->max_label(),
			'minDays'       => $limits->min_days(),
			'maxDays'       => $limits->max_days(),
			'notice'        => $this->notice_label( $settings ),
			// Long-rental discounts ({minutes, percent}), added by add-ons; the picker lists those lengths.
			'discounts'     => array(),
			'package'       => $this->package_minutes( $settings ),
			// Extras the customer can add ({key, label, required, note}); add-ons fill in the note,
			// such as the price, through `rentpilot_booking_form_config`.
			'extras'        => $this->extras( $settings ),
			'currency'      => array(
				'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'position' => (string) get_option( 'woocommerce_currency_pos', 'left' ),
				'decimals' => wc_get_price_decimals(),
				'decimal'  => wc_get_price_decimal_separator(),
				'thousand' => wc_get_price_thousand_separator(),
			),
			'startOfWeek'   => (int) get_option( 'start_of_week', 1 ),
			'locale'        => str_replace( '_', '-', determine_locale() ),
			// The site's formats, so the form shows dates and times like the cart and emails.
			'dateFormat'    => (string) get_option( 'date_format', 'F j, Y' ),
			'timeFormat'    => (string) get_option( 'time_format', 'g:i a' ),
			'today'         => current_datetime()->format( 'Y-m-d' ),
			/**
			 * Filters whether the booking form can send the chosen rental to the cart.
			 *
			 * @since 1.0.0
			 *
			 * @param bool          $can_submit Whether the add-to-cart button can be used. Default false.
			 * @param RentalProduct $product    Product.
			 */
			'canSubmit'     => (bool) apply_filters( 'rentpilot_booking_form_can_submit', false, $product ),
		);

		/**
		 * Filters the settings passed to the booking form script.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $config  Settings.
		 * @param RentalProduct        $product Product.
		 */
		return (array) apply_filters( 'rentpilot_booking_form_config', $config, $product );
	}

	/**
	 * Extras of the product for the form, in the order offered.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return list<array{key: string, label: string, required: bool, note: string}>
	 */
	private function extras( array $settings ): array {
		$extras = array();
		foreach ( Extras::definitions( $settings ) as $key => $extra ) {
			$extras[] = array(
				'key'      => (string) $key,
				'label'    => (string) $extra['label'],
				'required' => (bool) $extra['required'],
				'note'     => '',
			);
		}
		return $extras;
	}

	/**
	 * Unit the rental is priced in: hour, day, week or month. The length picker shows lengths
	 * and prices in it.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return string
	 */
	private function price_unit( array $settings ): string {
		$unit = (string) ( $settings['pricing']['base_unit'] ?? 'day' );
		return isset( RentalSettings::UNIT_MINUTES[ $unit ] ) ? $unit : 'day';
	}

	/**
	 * Length of the starting package of hourly rentals in minutes ("first 3 hours for £12"); 0 without one.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return int
	 */
	private function package_minutes( array $settings ): int {
		$first = (array) ( $settings['pricing']['first_hours'] ?? array() );
		$hours = (int) ( $first['hours'] ?? 0 );
		return PeriodFactory::uses_time( $settings ) && $hours > 0 && is_numeric( $first['price'] ?? '' ) ? $hours * 60 : 0;
	}

	/**
	 * Minimum notice as text, such as "2 hours"; empty when there is none.
	 *
	 * @param array<string, mixed> $settings Rental settings.
	 * @return string
	 */
	private function notice_label( array $settings ): string {
		$lead  = (array) ( $settings['rules']['lead_time'] ?? array() );
		$value = (int) ( $lead['value'] ?? 0 );
		return $value > 0 ? UnitLabels::count( (string) ( $lead['unit'] ?? 'hour' ), $value ) : '';
	}

	/**
	 * Notes under a booking form outside the product page (where they are listed under the
	 * price), such as a security deposit.
	 *
	 * @param RentalProduct        $product  Product.
	 * @param array<string, mixed> $settings Rental settings.
	 * @return string[]
	 */
	private function notes( RentalProduct $product, array $settings ): array {
		/**
		 * Filters the plain-text notes under a booking form placed outside the product page.
		 *
		 * @since 1.0.0
		 *
		 * @param string[]             $notes    Notes.
		 * @param RentalProduct        $product  Product.
		 * @param array<string, mixed> $settings Rental settings.
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'rentpilot_booking_form_notes', array(), $product, $settings ) ) ) );
	}
}
