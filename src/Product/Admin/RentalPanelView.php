<?php
/**
 * Markup of the Rental product data panel.
 *
 * @package RentPilot
 */

namespace RentPilot\Product\Admin;

use RentPilot\Ical\CalendarFeed;
use RentPilot\Product\RentalSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the Rental panel. Holds no logic beyond turning settings and errors into fields.
 */
final class RentalPanelView {

	/**
	 * HTML allowed in the output of wc_help_tip().
	 */
	const HELP_TIP_HTML = array(
		'span' => array(
			'class'      => true,
			'tabindex'   => true,
			'aria-label' => true,
			'data-tip'   => true,
		),
	);

	/**
	 * Field errors keyed by dotted path.
	 *
	 * @var array<string, string>
	 */
	private $errors = array();

	/**
	 * Print the panel.
	 *
	 * @param \WC_Product           $product  Product being edited.
	 * @param array<string, mixed>  $settings Settings to show.
	 * @param array<string, string> $errors   Field errors keyed by dotted path.
	 */
	public function render( \WC_Product $product, array $settings, array $errors ): void {
		$this->errors = $errors;

		echo '<div id="rentpilot-product-data" class="panel woocommerce_options_panel hidden rentpilot-panel">';

		$this->pricing_section( $settings['pricing'], ! is_array( $product->get_meta( RentalSettings::META_KEY ) ) );

		/**
		 * Fires after the pricing fields of the Rental product data panel. Add-ons print their
		 * groups with the view's field helpers.
		 *
		 * @since 1.0.0
		 *
		 * @param RentalPanelView      $view     Panel view.
		 * @param array<string, mixed> $settings Settings shown in the panel.
		 * @param \WC_Product          $product  Product being edited.
		 */
		do_action( 'rentpilot_product_panel_after_pricing', $this, $settings, $product );

		$this->rules_section( $settings['rules'], (int) $settings['units'] );

		/**
		 * Fires after the booking rules of the Rental product data panel.
		 *
		 * @since 1.0.0
		 *
		 * @param RentalPanelView      $view     Panel view.
		 * @param array<string, mixed> $settings Settings shown in the panel.
		 * @param \WC_Product          $product  Product being edited.
		 */
		do_action( 'rentpilot_product_panel_after_rules', $this, $settings, $product );

		$this->calendar_section( $product, $settings );

		/**
		 * Fires at the end of the Rental product data panel, to add fields.
		 *
		 * @since 1.0.0
		 *
		 * @param \WC_Product          $product  Product being edited.
		 * @param array<string, mixed> $settings Settings shown in the panel.
		 */
		do_action( 'rentpilot_product_panel_end', $product, $settings );

		echo '</div>';
	}

	/**
	 * Base unit, rates and the starting package for hourly rentals.
	 *
	 * @param array<string, mixed> $pricing Pricing settings.
	 * @param bool                 $is_new  Whether the product has no rental settings saved yet
	 *                                      (the minimum rental then follows the base unit).
	 */
	private function pricing_section( array $pricing, bool $is_new ): void {
		$this->open_group( __( 'Pricing', 'rentpilot' ) );

		$this->select(
			'pricing.base_unit',
			__( 'Rented by', 'rentpilot' ),
			$pricing['base_unit'],
			$this->unit_labels(),
			__( 'The usual rental unit. Its price is shown in the shop as the "from" price.', 'rentpilot' ),
			'',
			array(
				'data-optional-placeholder' => __( 'Optional', 'rentpilot' ),
				'data-rentpilot-new'        => $is_new ? '1' : '0',
			)
		);

		$currency = ' (' . get_woocommerce_currency_symbol() . ')';
		$rates    = array(
			'hour'  => array( __( 'Price per hour', 'rentpilot' ), __( 'Charged for the exact time: 2 hours 30 minutes costs 2.5 times this price.', 'rentpilot' ) ),
			'day'   => array( __( 'Price per day', 'rentpilot' ), __( 'Price for each full day. Optional unless you rent by the day: leave empty to charge by the hour.', 'rentpilot' ) ),
			'week'  => array( __( 'Price per week', 'rentpilot' ), __( 'Price for each full week. Optional unless you rent by the week.', 'rentpilot' ) ),
			'month' => array( __( 'Price per month', 'rentpilot' ), __( 'Price for each full month (30 days). Optional unless you rent by the month.', 'rentpilot' ) ),
		);
		// Every field is printed; the script shows only the base unit and longer units (see RentalSettings::priced_units()).
		foreach ( $rates as $unit => $field ) {
			$this->price( "pricing.rates.{$unit}", $field[0] . $currency, $pricing['rates'][ $unit ], $field[1], "rentpilot-rate rentpilot-rate-{$unit}" );
			if ( 'hour' !== $unit ) {
				$this->rate_note( $unit );
			}
		}

		$this->number( 'pricing.first_hours.hours', __( 'Starting package (hours)', 'rentpilot' ), $pricing['first_hours']['hours'], __( 'A fixed price covers the first hours; time after them is charged at the hourly price, to the minute. 0 turns this off.', 'rentpilot' ), 0, 'rentpilot-first-hours' );
		$this->price( 'pricing.first_hours.price', __( 'Starting package price', 'rentpilot' ) . $currency, $pricing['first_hours']['price'], '', 'rentpilot-first-hours' );
		printf(
			'<p class="rentpilot-help rentpilot-help--field rentpilot-first-hours">%s</p>',
			esc_html(
				sprintf(
					/* translators: %1$s: currency symbol. */
					__( 'Example: a 3-hour package for %1$s12 and %1$s5 per hour means 2 hours cost %1$s12, 3 hours %1$s12 and 5 hours %1$s22.', 'rentpilot' ),
					html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, get_bloginfo( 'charset' ) )
				)
			)
		);

		$this->close_group();
	}

	/**
	 * Hint under a longer-unit price that the maximum rental makes unusable. Hidden here; the script
	 * shows one of its two texts when the unit is longer than the "Maximum rental" field.
	 *
	 * @param string $unit Unit (day, week, month).
	 */
	private function rate_note( string $unit ): void {
		printf(
			'<p class="rentpilot-help rentpilot-help--field rentpilot-rate-note" data-unit="%1$s" data-minutes="%2$d" hidden><span class="rentpilot-rate-note__cap">%3$s</span><span class="rentpilot-rate-note__unused">%4$s</span></p>',
			esc_attr( $unit ),
			(int) RentalSettings::UNIT_MINUTES[ $unit ],
			esc_html__( 'Longer than the maximum rental: this price only works as a cap, so no rental costs more than it.', 'rentpilot' ),
			esc_html__( 'Not used: longer than the maximum rental.', 'rentpilot' )
		);
	}

	/**
	 * Booking rules and units.
	 *
	 * @param array<string, mixed> $rules Rules settings.
	 * @param int                  $units Units available for rent.
	 */
	private function rules_section( array $rules, int $units ): void {
		$this->open_group( __( 'Booking rules', 'rentpilot' ) );

		$this->number( 'units', __( 'Units available', 'rentpilot' ), $units, __( 'How many of this item can be rented out at the same time.', 'rentpilot' ), 1 );
		$this->duration( 'rules.min_duration', __( 'Minimum rental', 'rentpilot' ), $rules['min_duration'], $this->unit_labels(), 1 );
		$this->duration( 'rules.max_duration', __( 'Maximum rental', 'rentpilot' ), $rules['max_duration'], $this->unit_labels(), 0, __( '0 means no maximum.', 'rentpilot' ) );
		$this->duration( 'rules.buffer', __( 'Time between rentals', 'rentpilot' ), $rules['buffer'], $this->short_unit_labels(), 0, __( 'The item stays unavailable this long after each return, for cleaning or checks.', 'rentpilot' ) );
		$this->duration( 'rules.lead_time', __( 'Minimum notice', 'rentpilot' ), $rules['lead_time'], $this->short_unit_labels(), 0, __( 'How far ahead a rental must be booked.', 'rentpilot' ) );
		$this->select(
			'rules.pickup_step',
			__( 'Pickup times every', 'rentpilot' ),
			(string) $rules['pickup_step'],
			array(
				'15' => __( '15 minutes', 'rentpilot' ),
				'30' => __( '30 minutes', 'rentpilot' ),
				'60' => __( '1 hour', 'rentpilot' ),
			),
			__( 'Pickup and return times customers can choose, such as 9:00, 9:30, 10:00. Shorter steps let customers start sooner.', 'rentpilot' ),
			'',
			array(),
			'rentpilot-hourly-only'
		);

		$this->close_group();
	}

	/**
	 * Calendar sync: the address of the product's iCal feed.
	 *
	 * @param \WC_Product          $product  Product being edited.
	 * @param array<string, mixed> $settings Settings shown in the panel.
	 */
	private function calendar_section( \WC_Product $product, array $settings ): void {
		$this->open_group( __( 'Calendar sync', 'rentpilot' ) );

		// A field row like woocommerce_wp_textarea_input(), with buttons beside the field: ClipboardJS
		// (bundled with core) copies the address, as the media library's "Copy URL" button does, and
		// "Reset address" makes a new one through the REST API.
		$url = CalendarFeed::url( $product );
		?>
		<p class="form-field rentpilot_ical_url_field">
			<label for="rentpilot_ical_url"><?php esc_html_e( 'Calendar address (iCal)', 'rentpilot' ); ?></label>
			<span class="rentpilot-field-actions">
				<textarea class="code" id="rentpilot_ical_url" rows="3" readonly="readonly" spellcheck="false"><?php echo esc_textarea( $url ); ?></textarea>
				<span class="rentpilot-field-actions__buttons">
					<button type="button" class="button rentpilot-copy" data-clipboard-text="<?php echo esc_attr( $url ); ?>" data-clipboard-input="#rentpilot_ical_url"><?php esc_html_e( 'Copy address', 'rentpilot' ); ?></button>
					<button type="button" class="button rentpilot-reset-address" data-path="<?php echo esc_attr( CalendarFeed::token_path( $product->get_id() ) ); ?>"><?php esc_html_e( 'Reset address', 'rentpilot' ); ?></button>
					<?php echo wp_kses( wc_help_tip( __( 'Make a new address. The current one stops working, so update it in Google Calendar, Airbnb or wherever you added it.', 'rentpilot' ) ), self::HELP_TIP_HTML ); ?>
				</span>
				<span class="rentpilot-field-actions__message" id="rentpilot_ical_url_message"></span>
			</span>
			<span class="description"><?php esc_html_e( 'Add this address to Google Calendar ("From URL"), Outlook, Apple Calendar or another booking site to see when this item is booked. It shows dates only, no customer details. Keep it private: anyone with the address can see the dates. Calendar apps refresh it on their own schedule, often every few hours.', 'rentpilot' ); ?></span>
		</p>
		<div class="rentpilot-field-notices" id="rentpilot_ical_url_notices"></div>
		<?php

		/**
		 * Fires in the Calendar sync group of the Rental product data panel, to add fields.
		 *
		 * @since 1.1.0
		 *
		 * @param RentalPanelView      $view     Panel view.
		 * @param array<string, mixed> $settings Settings shown in the panel.
		 * @param \WC_Product          $product  Product being edited.
		 */
		do_action( 'rentpilot_product_panel_calendar', $this, $settings, $product );

		$this->close_group();
	}

	/**
	 * Open a titled group of fields.
	 *
	 * @param string $title Group title.
	 */
	public function open_group( string $title ): void {
		echo '<div class="options_group rentpilot-group"><h4 class="rentpilot-group__title">' . esc_html( $title ) . '</h4>';
	}

	/**
	 * Close a group of fields.
	 */
	public function close_group(): void {
		echo '</div>';
	}

	/**
	 * A price (or other decimal) field.
	 *
	 * @param string $path          Dotted field path.
	 * @param string $label         Label.
	 * @param mixed  $value         Value with a dot decimal separator.
	 * @param string $description   Help text.
	 * @param string $wrapper_class Extra wrapper class.
	 */
	public function price( string $path, string $label, $value, string $description = '', string $wrapper_class = '' ): void {
		woocommerce_wp_text_input(
			array(
				'id'                => $this->id( $path ),
				'name'              => $this->name( $path ),
				'label'             => $label,
				'value'             => (string) $value,
				'data_type'         => 'price',
				'description'       => $description,
				'desc_tip'          => '' !== $description,
				'wrapper_class'     => $wrapper_class,
				'custom_attributes' => $this->error_attributes( $path ),
			)
		);
		$this->error_message( $path );
	}

	/**
	 * A whole-number field.
	 *
	 * @param string $path          Dotted field path.
	 * @param string $label         Label.
	 * @param mixed  $value         Value.
	 * @param string $description   Help text.
	 * @param int    $min           Smallest allowed value.
	 * @param string $wrapper_class Extra wrapper class.
	 */
	public function number( string $path, string $label, $value, string $description = '', int $min = 0, string $wrapper_class = '' ): void {
		woocommerce_wp_text_input(
			array(
				'id'                => $this->id( $path ),
				'name'              => $this->name( $path ),
				'label'             => $label,
				'value'             => (string) $value,
				'type'              => 'number',
				'description'       => $description,
				'desc_tip'          => '' !== $description,
				'wrapper_class'     => $wrapper_class,
				'custom_attributes' => array(
					'min'  => (string) $min,
					'step' => '1',
				) + $this->error_attributes( $path ),
			)
		);
		$this->error_message( $path );
	}

	/**
	 * A select field.
	 *
	 * @param string                    $path          Dotted field path.
	 * @param string                    $label         Label.
	 * @param string                    $value         Selected value.
	 * @param array<int|string, string> $options    Options (numeric keys become integers).
	 * @param string                    $description   Help text.
	 * @param string                    $toggles       Class of the fields shown only when this select is not "none".
	 * @param array<string, string>     $attributes    Extra HTML attributes.
	 * @param string                    $wrapper_class Class of the field wrapper.
	 */
	public function select( string $path, string $label, string $value, array $options, string $description = '', string $toggles = '', array $attributes = array(), string $wrapper_class = '' ): void {
		$attributes = $this->error_attributes( $path ) + $attributes;
		if ( '' !== $toggles ) {
			$attributes['data-rentpilot-toggle'] = $toggles;
		}

		woocommerce_wp_select(
			array(
				'id'                => $this->id( $path ),
				'name'              => $this->name( $path ),
				'label'             => $label,
				'value'             => $value,
				'options'           => $options,
				'description'       => $description,
				'desc_tip'          => '' !== $description,
				'wrapper_class'     => $wrapper_class,
				'custom_attributes' => $attributes,
			)
		);
		$this->error_message( $path );
	}

	/**
	 * A duration: a number and a unit on one line.
	 *
	 * @param string                $path        Dotted field path of the duration.
	 * @param string                $label       Label.
	 * @param array<string, mixed>  $duration    Value and unit.
	 * @param array<string, string> $units       Unit options.
	 * @param int                   $min         Smallest allowed value.
	 * @param string                $description Help text.
	 */
	public function duration( string $path, string $label, array $duration, array $units, int $min, string $description = '' ): void {
		$value_path = "{$path}.value";
		$unit_path  = "{$path}.unit";

		echo '<p class="form-field rentpilot-duration">';
		printf( '<label for="%1$s">%2$s</label>', esc_attr( $this->id( $value_path ) ), esc_html( $label ) );
		printf(
			'<input type="number" min="%1$d" step="1" id="%2$s" name="%3$s" value="%4$s"',
			(int) $min,
			esc_attr( $this->id( $value_path ) ),
			esc_attr( $this->name( $value_path ) ),
			esc_attr( (string) $duration['value'] )
		);
		$this->print_error_attributes( $value_path );
		echo ' />';
		printf(
			'<label class="screen-reader-text" for="%1$s">%2$s</label><select id="%1$s" name="%3$s"',
			esc_attr( $this->id( $unit_path ) ),
			/* translators: %s: field label, such as "Minimum rental". */
			esc_html( sprintf( __( '%s unit', 'rentpilot' ), $label ) ),
			esc_attr( $this->name( $unit_path ) )
		);
		$this->print_error_attributes( $unit_path );
		echo '>';
		foreach ( $units as $unit => $unit_label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $unit ), selected( $duration['unit'], $unit, false ), esc_html( $unit_label ) );
		}
		echo '</select>';
		if ( '' !== $description ) {
			echo wp_kses( wc_help_tip( $description ), self::HELP_TIP_HTML );
		}
		echo '</p>';
		$this->error_message( $value_path );
		$this->error_message( $unit_path );
	}

	/**
	 * Print the error of a field, if any.
	 *
	 * @param string $path Dotted field path.
	 */
	public function error_message( string $path ): void {
		if ( ! isset( $this->errors[ $path ] ) ) {
			return;
		}
		printf(
			'<p class="rentpilot-field-error" id="%1$s-error">%2$s</p>',
			esc_attr( $this->id( $path ) ),
			esc_html( $this->errors[ $path ] )
		);
	}

	/**
	 * ARIA attributes linking a field to its error.
	 *
	 * @param string $path Dotted field path.
	 * @return array<string, string>
	 */
	private function error_attributes( string $path ): array {
		if ( ! isset( $this->errors[ $path ] ) ) {
			return array();
		}
		return array(
			'aria-invalid'     => 'true',
			'aria-describedby' => $this->id( $path ) . '-error',
		);
	}

	/**
	 * Print the ARIA attributes linking a field to its error, if any.
	 *
	 * @param string $path Dotted field path.
	 */
	public function print_error_attributes( string $path ): void {
		foreach ( $this->error_attributes( $path ) as $name => $value ) {
			echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
	}

	/**
	 * ARIA error attributes as an escaped HTML attribute string.
	 *
	 * @param string $path Dotted field path.
	 * @return string
	 */
	public function error_attributes_html( string $path ): string {
		$html = '';
		foreach ( $this->error_attributes( $path ) as $name => $value ) {
			$html .= ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		return $html;
	}

	/**
	 * HTML id of a field.
	 *
	 * @param string $path Dotted field path.
	 * @return string
	 */
	public function id( string $path ): string {
		return ProductPanel::FIELD . '_' . str_replace( '.', '_', $path );
	}

	/**
	 * Form name of a field, e.g. rentpilot[pricing][rates][day].
	 *
	 * @param string $path Dotted field path.
	 * @return string
	 */
	public function name( string $path ): string {
		return ProductPanel::FIELD . '[' . implode( '][', explode( '.', $path ) ) . ']';
	}

	/**
	 * Labels of all rental units.
	 *
	 * @return array<string, string>
	 */
	public function unit_labels(): array {
		return array(
			'hour'  => __( 'Hours', 'rentpilot' ),
			'day'   => __( 'Days', 'rentpilot' ),
			'week'  => __( 'Weeks', 'rentpilot' ),
			'month' => __( 'Months', 'rentpilot' ),
		);
	}

	/**
	 * Labels of units allowed for buffers and notice periods.
	 *
	 * @return array<string, string>
	 */
	public function short_unit_labels(): array {
		return array_intersect_key( $this->unit_labels(), array_flip( RentalSettings::SHORT_UNITS ) );
	}
}
