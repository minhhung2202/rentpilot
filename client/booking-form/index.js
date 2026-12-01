/**
 * Mounts a booking form on every `.rentpilot-booking-form__app` element of the page.
 */
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';

import BookingForm from './BookingForm';
import './style.scss';

domReady( () => {
	document
		.querySelectorAll( '.rentpilot-booking-form__app' )
		.forEach( ( element ) => {
			let config;
			try {
				config = JSON.parse( element.dataset.config || '{}' );
			} catch {
				return;
			}
			if ( ! config.productId ) {
				return;
			}
			createRoot( element ).render(
				<BookingForm
					config={ config }
					form={ element.closest( 'form' ) }
				/>
			);
		} );
} );
