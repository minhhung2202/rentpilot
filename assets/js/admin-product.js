/**
 * Rental tab on the product edit screen.
 *
 * - Shows the tax fields of the General tab for rental products.
 * - Shows only the prices that fit the "Rented by" unit: that unit and longer ones,
 *   plus "first hours" pricing for hourly rentals.
 * - Shows the amount fields of a select only when it is not set to "none".
 * - Notes under longer-unit prices that the maximum rental makes them a cap only, or unused.
 * - On a new product, keeps the default minimum rental in the "Rented by" unit (hour or day).
 * - Copies the calendar address, and makes a new one with "Reset address".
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

	// On a new product, the default minimum rental (1 day) follows "Rented by": 1 hour for
	// hourly rentals, 1 day otherwise. A minimum the merchant changed is left alone.
	const $minValue = $panel.find( '#rentpilot_rules_min_duration_value' );
	const $minUnit = $panel.find( '#rentpilot_rules_min_duration_unit' );

	function followMinimumToBaseUnit() {
		if ( '1' !== String( $baseUnit.data( 'rentpilot-new' ) ) ) {
			return;
		}
		const isHourly = 'hour' === $baseUnit.val();
		const from = isHourly ? 'day' : 'hour';
		if ( '1' === $minValue.val() && from === $minUnit.val() ) {
			$minUnit.val( isHourly ? 'hour' : 'day' ).trigger( 'change' );
		}
	}

	showPricesForBaseUnit();
	showRateNotes();
	$baseUnit.on( 'change', function () {
		showPricesForBaseUnit();
		followMinimumToBaseUnit();
		showRateNotes();
	} );
	$maxValue.add( $maxUnit ).on( 'input change', showRateNotes );

	// Calendar address buttons. Custom code because no core component copies a field or calls a
	// REST route from the product form; it uses core's ClipboardJS (like the media library's
	// "Copy URL" button), wp.apiFetch and wp.a11y.
	const $address = $panel.find( '#rentpilot_ical_url' );
	const $copy = $panel.find( '.rentpilot-copy' );
	const $reset = $panel.find( '.rentpilot-reset-address' );
	const $message = $panel.find( '#rentpilot_ical_url_message' );
	const messages = ( window.rentpilotProductPanel || {} ).messages || {};
	let hideTimer;

	/**
	 * Show and announce a message next to the address buttons.
	 *
	 * @param {string}  text  Message.
	 * @param {string}  type  "success" or "error".
	 * @param {boolean} brief Hide it after a few seconds.
	 */
	function showAddressMessage( text, type, brief ) {
		clearTimeout( hideTimer );
		$message
			.text( text )
			.toggleClass( 'is-success', 'success' === type )
			.toggleClass( 'is-error', 'error' === type );
		if ( brief ) {
			hideTimer = setTimeout( function () {
				$message.text( '' );
			}, 3000 );
		}
		if ( window.wp && window.wp.a11y ) {
			window.wp.a11y.speak(
				text,
				'error' === type ? 'assertive' : 'polite'
			);
		}
	}

	// "Copy address": shows and announces "Copied!"; when copying fails, selects the address so
	// it can be copied by hand.
	if ( $copy.length ) {
		const selectAddress = function () {
			$address.trigger( 'focus' ).trigger( 'select' );
		};

		if ( 'function' !== typeof window.ClipboardJS ) {
			$copy.on( 'click', selectAddress );
		} else {
			const clipboard = new window.ClipboardJS( $copy.get( 0 ) );
			clipboard.on( 'success', function ( event ) {
				event.clearSelection();
				$copy.trigger( 'focus' );
				showAddressMessage( messages.copied, 'success', true );
			} );
			clipboard.on( 'error', selectAddress );
		}
	}

	// "Reset address": after a confirmation, stores a new address right away, shows it and reports
	// the result in a core inline notice under the field.
	const $notices = $panel.find( '#rentpilot_ical_url_notices' );

	/**
	 * Replace the notice under the calendar address, and announce it.
	 *
	 * @param {string} text Message.
	 * @param {string} type "success" or "error".
	 */
	function showAddressNotice( text, type ) {
		const $notice = $(
			'<div class="notice inline"><p></p></div>'
		).addClass( 'notice-' + type );
		$notice.find( 'p' ).text( text );
		$notices.empty().append( $notice );
		if ( window.wp && window.wp.a11y ) {
			window.wp.a11y.speak(
				text,
				'error' === type ? 'assertive' : 'polite'
			);
		}
	}

	if ( $reset.length && window.wp && window.wp.apiFetch ) {
		let resetting = false;
		$reset.on( 'click', function () {
			// eslint-disable-next-line no-alert -- A native confirmation before an action that cannot be undone.
			if ( resetting || ! window.confirm( messages.resetConfirm ) ) {
				return;
			}
			resetting = true;
			$reset.attr( 'aria-disabled', 'true' );
			window.wp
				.apiFetch( { path: $reset.data( 'path' ), method: 'POST' } )
				.then( function ( response ) {
					$address.val( response.url );
					$copy.attr( 'data-clipboard-text', response.url );
					showAddressNotice( messages.resetDone, 'success' );
				} )
				.catch( function ( error ) {
					showAddressNotice(
						error && error.message
							? error.message
							: messages.failed,
						'error'
					);
				} )
				.then( function () {
					resetting = false;
					$reset.attr( 'aria-disabled', 'false' );
				} );
		} );
	}
} )( jQuery );
