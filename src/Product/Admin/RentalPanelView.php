<?php
/**
 * Markup of the Rental product data panel.
 *
 * @package RentPilot
 */

namespace RentPilot\Product\Admin;

use RentPilot\Product\RentalSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the Rental panel. Holds no logic beyond turning settings and errors into fields.
 */
final class RentalPanelView {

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

		$this->pricing_section( $settings['pricing'] );
		$this->tiers_section( $settings['pricing'] );
		$this->rules_section( $settings['rules'], (int) $settings['units'] );
		$this->deposit_section( $settings['deposit'] );
		$this->late_fee_section( $settings['late_fee'] );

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
	 */
	private function pricing_section( array $pricing ): void {
		$this->open_group( __( 'Pricing', 'rentpilot' ) );

		$this->select(
			'pricing.base_unit',
			__( 'Rented by', 'rentpilot' ),
			$pricing['base_unit'],
			$this->unit_labels(),
			__( 'The usual rental unit. Its price is shown in the shop as the "from" price.', 'rentpilot' ),
			'',
			array( 'data-optional-placeholder' => __( 'Optional', 'rentpilot' ) )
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
	 * Duration discount table.
	 *
	 * @param array<string, mixed> $pricing Pricing settings.
	 */
	private function tiers_section( array $pricing ): void {
		$this->open_group( __( 'Discounts for longer rentals', 'rentpilot' ) );

		echo '<div class="form-field rentpilot-tiers">';
		echo '<p class="rentpilot-help">' . esc_html__( 'Give a percentage off when the rental lasts at least this long, counted in the "Rented by" unit. For example 10% off from 7 days.', 'rentpilot' ) . '</p>';
		echo '<table class="widefat striped rentpilot-tiers__table"><thead><tr>';
		$from_labels = $this->tier_from_labels();
		printf(
			'<th scope="col" class="rentpilot-tiers__from" data-label-hour="%1$s" data-label-day="%2$s" data-label-week="%3$s" data-label-month="%4$s">%5$s</th>',
			esc_attr( $from_labels['hour'] ),
			esc_attr( $from_labels['day'] ),
			esc_attr( $from_labels['week'] ),
			esc_attr( $from_labels['month'] ),
			esc_html( $from_labels[ $pricing['base_unit'] ] ?? $from_labels['day'] )
		);
		echo '<th scope="col">' . esc_html__( 'Discount (%)', 'rentpilot' ) . '</th>';
		echo '<td></td></tr></thead><tbody class="rentpilot-tiers__rows">';

		foreach ( array_values( (array) $pricing['tiers'] ) as $index => $tier ) {
			$this->tier_row( (string) $index, (string) ( $tier['min'] ?? '' ), (string) ( $tier['discount'] ?? '' ) );
		}

		echo '</tbody></table>';
		echo '<button type="button" class="button rentpilot-tiers__add">' . esc_html__( 'Add discount', 'rentpilot' ) . '</button>';

		echo '<template id="rentpilot-tier-template">';
		$this->tier_row( '__INDEX__', '', '' );
		echo '</template>';
		echo '</div>';

		$this->close_group();
	}

	/**
	 * One row of the discount table.
	 *
	 * @param string $index    Row index, or a placeholder in the template.
	 * @param string $min      Minimum length.
	 * @param string $discount Discount percentage.
	 */
	private function tier_row( string $index, string $min, string $discount ): void {
		$min_path      = "pricing.tiers.{$index}.min";
		$discount_path = "pricing.tiers.{$index}.discount";

		echo '<tr>';
		echo '<td>';
		printf(
			'<label class="screen-reader-text" for="%1$s">%2$s</label><input type="number" min="2" step="1" id="%1$s" name="%3$s" value="%4$s"%5$s />',
			esc_attr( $this->id( $min_path ) ),
			esc_html__( 'Minimum rental length', 'rentpilot' ),
			esc_attr( $this->name( $min_path ) ),
			esc_attr( $min ),
			$this->error_attributes_html( $min_path ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in error_attributes_html().
		);
		$this->error_message( $min_path );
		echo '</td><td>';
		printf(
			'<label class="screen-reader-text" for="%1$s">%2$s</label><input type="text" inputmode="decimal" class="wc_input_decimal" id="%1$s" name="%3$s" value="%4$s"%5$s />',
			esc_attr( $this->id( $discount_path ) ),
			esc_html__( 'Discount (%)', 'rentpilot' ),
			esc_attr( $this->name( $discount_path ) ),
			esc_attr( '' === $discount ? '' : wc_format_localized_decimal( $discount ) ),
			$this->error_attributes_html( $discount_path ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in error_attributes_html().
		);
		$this->error_message( $discount_path );
		echo '</td><td>';
		echo '<button type="button" class="button-link button-link-delete rentpilot-tiers__remove">' . esc_html__( 'Remove', 'rentpilot' ) . '</button>';
		echo '</td></tr>';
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
	 * Security deposit.
	 *
	 * @param array<string, mixed> $deposit Deposit settings.
	 */
	private function deposit_section( array $deposit ): void {
		$this->open_group( __( 'Security deposit', 'rentpilot' ) );

		$this->select(
			'deposit.type',
			__( 'Deposit', 'rentpilot' ),
			$deposit['type'],
			array(
				'none'    => __( 'No deposit', 'rentpilot' ),
				'fixed'   => __( 'Fixed amount', 'rentpilot' ),
				'percent' => __( 'Percentage of the rental price', 'rentpilot' ),
			),
			'',
			'rentpilot-deposit-amount'
		);
		$this->price( 'deposit.amount', __( 'Deposit amount', 'rentpilot' ), $deposit['amount'], __( 'An amount in your store currency, or a percentage.', 'rentpilot' ), 'rentpilot-deposit-amount' );

		$this->close_group();
	}

	/**
	 * Late fee.
	 *
	 * @param array<string, mixed> $late_fee Late fee settings.
	 */
	private function late_fee_section( array $late_fee ): void {
		$this->open_group( __( 'Late returns', 'rentpilot' ) );

		$this->select(
			'late_fee.type',
			__( 'Late fee', 'rentpilot' ),
			$late_fee['type'],
			array(
				'none' => __( 'No late fee', 'rentpilot' ),
				'hour' => __( 'Per started hour late', 'rentpilot' ),
				'day'  => __( 'Per started day late', 'rentpilot' ),
			),
			__( 'Calculated from the actual return time when the item is marked as returned.', 'rentpilot' ),
			'rentpilot-late-fee-fields'
		);
		$this->price( 'late_fee.amount', __( 'Late fee amount', 'rentpilot' ) . ' (' . get_woocommerce_currency_symbol() . ')', $late_fee['amount'], '', 'rentpilot-late-fee-fields' );
		$this->number( 'late_fee.grace_minutes', __( 'Grace period (minutes)', 'rentpilot' ), $late_fee['grace_minutes'], __( 'No fee is charged for returns this many minutes late.', 'rentpilot' ), 0, 'rentpilot-late-fee-fields' );

		$this->close_group();
	}

	/**
	 * Open a titled group of fields.
	 *
	 * @param string $title Group title.
	 */
	private function open_group( string $title ): void {
		echo '<div class="options_group rentpilot-group"><h4 class="rentpilot-group__title">' . esc_html( $title ) . '</h4>';
	}

	/**
	 * Close a group of fields.
	 */
	private function close_group(): void {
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
	private function price( string $path, string $label, $value, string $description = '', string $wrapper_class = '' ): void {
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
	private function number( string $path, string $label, $value, string $description = '', int $min = 0, string $wrapper_class = '' ): void {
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
	private function select( string $path, string $label, string $value, array $options, string $description = '', string $toggles = '', array $attributes = array(), string $wrapper_class = '' ): void {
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
	private function duration( string $path, string $label, array $duration, array $units, int $min, string $description = '' ): void {
		$value_path = "{$path}.value";
		$unit_path  = "{$path}.unit";

		echo '<p class="form-field rentpilot-duration">';
		printf( '<label for="%1$s">%2$s</label>', esc_attr( $this->id( $value_path ) ), esc_html( $label ) );
		printf(
			'<input type="number" min="%1$d" step="1" id="%2$s" name="%3$s" value="%4$s"%5$s />',
			(int) $min,
			esc_attr( $this->id( $value_path ) ),
			esc_attr( $this->name( $value_path ) ),
			esc_attr( (string) $duration['value'] ),
			$this->error_attributes_html( $value_path ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in error_attributes_html().
		);
		printf(
			'<label class="screen-reader-text" for="%1$s">%2$s</label><select id="%1$s" name="%3$s"%4$s>',
			esc_attr( $this->id( $unit_path ) ),
			/* translators: %s: field label, such as "Minimum rental". */
			esc_html( sprintf( __( '%s unit', 'rentpilot' ), $label ) ),
			esc_attr( $this->name( $unit_path ) ),
			$this->error_attributes_html( $unit_path ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in error_attributes_html().
		);
		foreach ( $units as $unit => $unit_label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $unit ), selected( $duration['unit'], $unit, false ), esc_html( $unit_label ) );
		}
		echo '</select>';
		if ( '' !== $description ) {
			echo wc_help_tip( $description ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes its output.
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
	private function error_message( string $path ): void {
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
	 * ARIA error attributes as an escaped HTML attribute string.
	 *
	 * @param string $path Dotted field path.
	 * @return string
	 */
	private function error_attributes_html( string $path ): string {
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
	private function id( string $path ): string {
		return ProductPanel::FIELD . '_' . str_replace( '.', '_', $path );
	}

	/**
	 * Form name of a field, e.g. rentpilot[pricing][rates][day].
	 *
	 * @param string $path Dotted field path.
	 * @return string
	 */
	private function name( string $path ): string {
		return ProductPanel::FIELD . '[' . implode( '][', explode( '.', $path ) ) . ']';
	}

	/**
	 * Labels of all rental units.
	 *
	 * @return array<string, string>
	 */
	private function unit_labels(): array {
		return array(
			'hour'  => __( 'Hours', 'rentpilot' ),
			'day'   => __( 'Days', 'rentpilot' ),
			'week'  => __( 'Weeks', 'rentpilot' ),
			'month' => __( 'Months', 'rentpilot' ),
		);
	}

	/**
	 * Header of the discount table's first column, per base unit.
	 *
	 * @return array<string, string>
	 */
	private function tier_from_labels(): array {
		return array(
			'hour'  => __( 'From (hours)', 'rentpilot' ),
			'day'   => __( 'From (days)', 'rentpilot' ),
			'week'  => __( 'From (weeks)', 'rentpilot' ),
			'month' => __( 'From (months)', 'rentpilot' ),
		);
	}

	/**
	 * Labels of units allowed for buffers and notice periods.
	 *
	 * @return array<string, string>
	 */
	private function short_unit_labels(): array {
		return array_intersect_key( $this->unit_labels(), array_flip( RentalSettings::SHORT_UNITS ) );
	}
}
