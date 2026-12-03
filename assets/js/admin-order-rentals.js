/**
 * Rentals box on the order screen.
 *
 * Custom code because no core component fits per-item rental actions inside the order form:
 * - sends each action (pickup, return, settlement…) with AJAX, like WooCommerce's refund
 *   button, so the order form itself is never submitted, then reloads to show the new state;
 * - shows the deposit refund while the merchant types the late and damage fees;
 * - stops Enter in the box's fields from submitting the order form.
 */

( function () {
	'use strict';

	const config = window.rentpilotOrderRentals;
	if ( ! config ) {
		return;
	}

	/**
	 * Format an amount like WooCommerce prices.
	 *
	 * @param {number} value  Amount.
	 * @param {string} symbol Currency symbol.
	 * @return {string} Formatted amount.
	 */
	function money( value, symbol ) {
		const fixed = Math.abs( value ).toFixed( config.money.decimals );
		const parts = fixed.split( '.' );
		parts[ 0 ] = parts[ 0 ].replace(
			/\B(?=(\d{3})+(?!\d))/g,
			config.money.thousand
		);
		const number = parts.join( config.money.decimal );
		return config.money.format
			.replace( '%1$s', symbol )
			.replace( '%2$s', number );
	}

	/**
	 * Number in a field of a rental block.
	 *
	 * @param {Element} block Rental block.
	 * @param {string}  field Field key.
	 * @return {number} Value, 0 when empty or negative.
	 */
	function amount( block, field ) {
		const input = block.querySelector( '[data-field="' + field + '"]' );
		const value = input ? parseFloat( input.value ) : 0;
		return isNaN( value ) || value < 0 ? 0 : value;
	}

	/**
	 * Refund to the customer for the current fees.
	 *
	 * @param {Element} block Rental block.
	 * @return {Object|null} Output element and refund, or null without a settlement form.
	 */
	function refund( block ) {
		const output = block.querySelector( '[data-refund]' );
		if ( ! output ) {
			return null;
		}
		const deposit = parseFloat( output.dataset.deposit ) || 0;
		const charges =
			amount( block, 'late_fee' ) + amount( block, 'damage_fee' );
		return { output, value: Math.max( 0, deposit - charges ) };
	}

	/**
	 * Show an error in a rental block.
	 *
	 * @param {Element} block   Rental block.
	 * @param {string}  message Message.
	 */
	function showError( block, message ) {
		const box = block.querySelector( '.rentpilot-rental__error' );
		box.innerHTML = '';
		const notice = document.createElement( 'div' );
		notice.className = 'notice notice-error inline';
		const text = document.createElement( 'p' );
		text.textContent = message;
		notice.appendChild( text );
		box.appendChild( notice );
		if ( wp && wp.a11y ) {
			wp.a11y.speak( message, 'assertive' );
		}
	}

	/**
	 * Send an action.
	 *
	 * @param {Element}           block  Rental block.
	 * @param {HTMLButtonElement} button Button clicked.
	 */
	function send( block, button ) {
		const op = button.dataset.op;

		// Same confirmation WooCommerce uses before a refund.
		// eslint-disable-next-line no-alert
		if ( 'cancel' === op && ! window.confirm( config.messages.cancel ) ) {
			return;
		}
		if ( 'settle' === op ) {
			const current = refund( block );
			const symbol = current ? current.output.dataset.symbol : '';
			if (
				// eslint-disable-next-line no-alert
				! window.confirm(
					config.messages.settle.replace(
						'%s',
						money( current ? current.value : 0, symbol )
					)
				)
			) {
				return;
			}
		}

		const data = new window.FormData();
		data.append( 'action', config.action );
		data.append( 'nonce', config.nonce );
		data.append( 'op', op );
		data.append( 'order_id', block.dataset.orderId );
		data.append( 'item_id', block.dataset.itemId );
		block.querySelectorAll( '[data-field]' ).forEach( function ( input ) {
			if ( 'checkbox' === input.type ) {
				data.append(
					input.dataset.field,
					input.checked ? 'yes' : 'no'
				);
			} else {
				data.append( input.dataset.field, input.value );
			}
		} );

		const buttons = block.querySelectorAll( 'button[data-op]' );
		buttons.forEach( function ( item ) {
			item.disabled = true;
		} );
		button.setAttribute( 'aria-busy', 'true' );
		if ( wp && wp.a11y ) {
			wp.a11y.speak( config.messages.working );
		}

		window
			.fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: data,
			} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( result ) {
				if ( result && result.success ) {
					window.location.reload();
					return;
				}
				throw new Error(
					result && result.data && result.data.message
						? result.data.message
						: config.messages.failed
				);
			} )
			.catch( function ( error ) {
				buttons.forEach( function ( item ) {
					item.disabled = false;
				} );
				button.removeAttribute( 'aria-busy' );
				showError(
					block,
					error && error.message
						? error.message
						: config.messages.failed
				);
			} );
	}

	document
		.querySelectorAll( '.rentpilot-rental' )
		.forEach( function ( block ) {
			block.addEventListener( 'click', function ( event ) {
				const button = event.target.closest( 'button[data-op]' );
				if ( button && ! button.disabled ) {
					event.preventDefault();
					send( block, button );
				}
			} );

			block.addEventListener( 'keydown', function ( event ) {
				if (
					'Enter' === event.key &&
					'INPUT' === event.target.tagName
				) {
					event.preventDefault();
				}
			} );

			block.addEventListener( 'input', function () {
				const current = refund( block );
				if ( current ) {
					current.output.textContent = money(
						current.value,
						current.output.dataset.symbol
					);
				}
			} );
		} );
} )();
