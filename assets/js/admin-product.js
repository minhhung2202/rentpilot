/**
 * Rental tab on the product edit screen.
 *
 * - Shows the tax fields of the General tab for rental products.
 * - Adds and removes rows of the duration discount table.
 * - Shows the amount fields of a select only when it is not set to "none".
 */
/* global jQuery */

/**
 * @param {Function} $ jQuery.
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
