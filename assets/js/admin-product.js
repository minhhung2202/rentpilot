/**
 * Rental tab on the product edit screen.
 *
 * - Shows the tax fields of the General tab for rental products.
 * - Shows only the prices that fit the "Rented by" unit: that unit and longer ones,
 *   plus "first hours" pricing for hourly rentals.
 * - Adds and removes rows of the duration discount table.
 * - Shows the amount fields of a select only when it is not set to "none".
 * - Notes under longer-unit prices that the maximum rental makes them a cap only, or unused.
 */
/* global jQuery */

/**
 * @param {Object} $ jQuery.
 */
( function ( $ ) {
	'use strict';

	const $panel = $( '#rentpilot-product-data' );
	if ( ! $panel.length ) {
		return;
	}

	// Rentals are taxed like other products: show the General tab's tax fields for them too.
	$( '#general_product_data ._tax_status_field' )
		.closest( '.options_group' )
		.addClass( 'show_if_rental' );
	$( 'select#product-type' ).trigger( 'change' );

	// Fields that only matter when a select is not "none".
	function toggleDependentFields( select ) {
		const $select = $( select );
		$panel
			.find( '.' + $select.data( 'rentpilot-toggle' ) )
			.toggle( 'none' !== $select.val() );
	}

	$panel.find( '[data-rentpilot-toggle]' ).each( function () {
		toggleDependentFields( this );
	} );
	$panel.on( 'change', '[data-rentpilot-toggle]', function () {
		toggleDependentFields( this );
	} );

	// Prices that fit the base unit. Same rule as RentalSettings::priced_units() on the server.
	const units = [ 'hour', 'day', 'week', 'month' ];
	const $baseUnit = $panel.find( '#rentpilot_pricing_base_unit' );
	const $tierFrom = $panel.find( '.rentpilot-tiers__from' );

	function showPricesForBaseUnit() {
		const base = $baseUnit.val();
		const start = Math.max( units.indexOf( base ), 0 );

		units.forEach( function ( unit, index ) {
			$panel.find( '.rentpilot-rate-' + unit ).toggle( index >= start );
			$panel
				.find( '#rentpilot_pricing_rates_' + unit )
				.attr(
					'placeholder',
					index > start
						? $baseUnit.data( 'optional-placeholder' )
						: ''
				);
		} );
		$panel.find( '.rentpilot-first-hours' ).toggle( 'hour' === base );
		$panel.find( '.rentpilot-hourly-only' ).toggle( 'hour' === base );
		$tierFrom.text( $tierFrom.data( 'label-' + base ) || $tierFrom.text() );
	}

	// Longer-unit prices against the maximum rental. Same rule as Frontend\PriceDetails on the
	// server: the shortest unit longer than the maximum can still cap a price, longer ones are unused.
	const unitMinutes = { hour: 60, day: 1440, week: 10080, month: 43200 };
	const $maxValue = $panel.find( '#rentpilot_rules_max_duration_value' );
	const $maxUnit = $panel.find( '#rentpilot_rules_max_duration_unit' );

	function showRateNotes() {
		const start = Math.max( units.indexOf( $baseUnit.val() ), 0 );
		const max =
			( parseInt( $maxValue.val(), 10 ) || 0 ) *
			( unitMinutes[ $maxUnit.val() ] || 0 );
		let capShown = false;

		$panel.find( '.rentpilot-rate-note' ).each( function () {
			const $note = $( this );
			const unit = $note.data( 'unit' );
			const tooLong =
				max > 0 &&
				units.indexOf( unit ) > start &&
				Number( $note.data( 'minutes' ) ) > max;
			const isCap = tooLong && ! capShown;

			capShown = capShown || isCap;
			$note.prop( 'hidden', ! tooLong );
			$note.find( '.rentpilot-rate-note__cap' ).prop( 'hidden', ! isCap );
			$note
				.find( '.rentpilot-rate-note__unused' )
				.prop( 'hidden', ! tooLong || isCap );
		} );
	}

	showPricesForBaseUnit();
	showRateNotes();
	$baseUnit.on( 'change', function () {
		showPricesForBaseUnit();
		showRateNotes();
	} );
	$maxValue.add( $maxUnit ).on( 'input change', showRateNotes );

	// Duration discount rows.
	const $rows = $panel.find( '.rentpilot-tiers__rows' );
	const $add = $panel.find( '.rentpilot-tiers__add' );
	const template = $( '#rentpilot-tier-template' ).html();
	let nextIndex = $rows.children( 'tr' ).length;

	$add.on( 'click', function () {
		const $row = $( template.replace( /__INDEX__/g, String( nextIndex ) ) );
		nextIndex++;
		$rows.append( $row );
		$row.find( 'input' ).first().trigger( 'focus' );
	} );

	$rows.on( 'click', '.rentpilot-tiers__remove', function () {
		$( this ).closest( 'tr' ).remove();
		$add.trigger( 'focus' );
	} );
} )( jQuery );
