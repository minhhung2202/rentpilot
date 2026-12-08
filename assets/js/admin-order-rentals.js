/**
 * Rental status and actions in the order items table.
 *
 * Custom code because no core component fits per-item rental actions inside the order form:
 * - sends each action (pickup, return, settlement…) with AJAX, like WooCommerce's refund
 *   button, so the order form itself is never submitted, then reloads to show the new state;
 * - opens and closes the settlement form, like WooCommerce's refund form in the same table;
 * - shows the deposit refund while the merchant types the late and damage fees;
 * - stops Enter in the rental fields from submitting the order form.
 * Events are delegated from the document because WooCommerce re-renders the items table with
 * AJAX (after editing items, adding fees…).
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
	 * First time field of a block that cannot be sent for an action: half filled in (the
	 * browser then reports an empty value), required and empty, before its minimum, or after a
	 * maximum that is a rule (the rental end). A maximum of "now at page load" is left to the
	 * server, so a page left open can still record a recent time.
	 *
	 * @param {Element} block Rental block.
	 * @param {string}  op    Action.
	 * @return {HTMLInputElement|null} Invalid field.
	 */
	function invalidTime( block, op ) {
		const fields = block.querySelectorAll(
			'input[type="datetime-local"][data-field]'
		);
		for ( let i = 0; i < fields.length; i++ ) {
			const input = fields[ i ];
			const validity = input.validity;
			if ( input.dataset.opOnly && input.dataset.opOnly !== op ) {
				continue;
			}
			if (
				validity.badInput ||
				validity.valueMissing ||
				validity.rangeUnderflow ||
				( validity.rangeOverflow &&
					undefined !== input.dataset.strictMax )
			) {
				return input;
			}
		}
		return null;
	}

	/**
	 * Send an action.
	 *
	 * @param {Element}           block  Rental block.
	 * @param {HTMLButtonElement} button Button clicked.
	 */
	function send( block, button ) {
		const op = button.dataset.op;

		// The page reloads after an action: never drop item edits that are not saved yet.
		const editing = Array.prototype.some.call(
			document.querySelectorAll( '#woocommerce-order-items .edit' ),
			function ( field ) {
				return null !== field.offsetParent;
			}
		);
		if ( editing ) {
			showError( block, config.messages.editing );
			return;
		}

		block.querySelectorAll( '[aria-invalid]' ).forEach( function ( field ) {
			field.removeAttribute( 'aria-invalid' );
		} );
		if ( 'pick_up' === op || 'pick_up_return' === op || 'return' === op ) {
			const invalid = invalidTime( block, op );
			if ( invalid ) {
				invalid.setAttribute( 'aria-invalid', 'true' );
				showError(
					block,
					( invalid.labels && invalid.labels[ 0 ]
						? invalid.labels[ 0 ].textContent + ': '
						: '' ) +
						( invalid.validity.badInput
							? config.messages.time
							: invalid.validationMessage ||
								config.messages.time )
				);
				invalid.focus();
				return;
			}
		}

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

		// Buttons disabled by the page (such as a pickup before the rental starts) stay disabled.
		const buttons = Array.prototype.filter.call(
			block.querySelectorAll( 'button[data-op]' ),
			function ( item ) {
				return ! item.disabled;
			}
		);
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

	/**
	 * Rental block of an event target.
	 *
	 * @param {EventTarget} target Target.
	 * @return {Element|null} Rental block.
	 */
	function blockOf( target ) {
		return target instanceof window.Element
			? target.closest( '.rentpilot-rental' )
			: null;
	}

	/**
	 * Open or close a settlement panel.
	 *
	 * @param {Element}           block  Rental block.
	 * @param {HTMLButtonElement} button Toggle button.
	 */
	function toggle( block, button ) {
		const panel = document.getElementById( button.dataset.toggle );
		if ( ! panel ) {
			return;
		}
		const open = panel.hidden;
		panel.hidden = ! open;
		block
			.querySelectorAll(
				'[aria-expanded][data-toggle="' + button.dataset.toggle + '"]'
			)
			.forEach( function ( opener ) {
				opener.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				if ( ! open ) {
					opener.focus();
				}
			} );
		if ( open ) {
			const field = panel.querySelector( 'input, textarea' );
			if ( field ) {
				field.focus();
			}
		}
	}

	/**
	 * Hide or show the rental actions, so WooCommerce's refund mode and a settlement never
	 * offer two refunds at once.
	 *
	 * @param {boolean} hidden Hide them.
	 */
	function setActionsHidden( hidden ) {
		document
			.querySelectorAll( '.rentpilot-rental__actions' )
			.forEach( function ( actions ) {
				actions.hidden = hidden;
			} );
	}

	// Capture phase: WooCommerce's refund and cancel handlers return false, which stops the
	// click before it bubbles to the document.
	document.addEventListener(
		'click',
		function ( event ) {
			if ( ! ( event.target instanceof window.Element ) ) {
				return;
			}
			if (
				event.target.closest( '#woocommerce-order-items .refund-items' )
			) {
				setActionsHidden( true );
			} else if (
				event.target.closest(
					'#woocommerce-order-items .cancel-action'
				)
			) {
				setActionsHidden( false );
			}
		},
		true
	);

	document.addEventListener( 'click', function ( event ) {
		const block = blockOf( event.target );
		if ( ! block ) {
			return;
		}
		const opener = event.target.closest( 'button[data-toggle]' );
		if ( opener ) {
			event.preventDefault();
			toggle( block, opener );
			return;
		}
		const button = event.target.closest( 'button[data-op]' );
		if ( button && ! button.disabled ) {
			event.preventDefault();
			send( block, button );
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if (
			'Enter' === event.key &&
			'INPUT' === event.target.tagName &&
			blockOf( event.target )
		) {
			event.preventDefault();
		}
	} );

	document.addEventListener( 'input', function ( event ) {
		const block = blockOf( event.target );
		const current = block ? refund( block ) : null;
		if ( current ) {
			current.output.textContent = money(
				current.value,
				current.output.dataset.symbol
			);
		}
	} );
} )();
