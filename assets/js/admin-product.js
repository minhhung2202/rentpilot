/**
 * Rental tab on the product edit screen.
 *
 * - Shows the tax fields of the General tab for rental products.
 * - Shows only the prices that fit the "Rented by" unit: that unit and longer ones,
 *   plus "first hours" pricing for hourly rentals.
 * - Adds and removes rows of the duration discount table.
 * - Shows the amount fields of a select only when it is not set to "none".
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

	showPricesForBaseUnit();
	$baseUnit.on( 'change', showPricesForBaseUnit );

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
