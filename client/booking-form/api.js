/**
 * Calls to the RentPilot REST routes.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/**
 * Route base of a product.
 *
 * @param {number} productId Product ID.
 * @return {string} Path.
 */
const base = ( productId ) => `/rentpilot/v1/products/${ productId }`;

/**
 * Status and free items of each day in a range.
 *
 * @param {number} productId Product ID.
 * @param {string} from      First day.
 * @param {string} to        Last day.
 * @return {Promise<Object>} Response.
 */
export function fetchAvailability( productId, from, to ) {
	return apiFetch( {
		path: addQueryArgs( `${ base( productId ) }/availability`, {
			from,
			to,
		} ),
	} );
}

/**
 * Time slots of a day (hourly rentals).
 *
 * @param {number} productId Product ID.
 * @param {string} date      Day.
 * @return {Promise<Object>} Response.
 */
export function fetchSlots( productId, date ) {
	return apiFetch( {
		path: addQueryArgs( `${ base( productId ) }/slots`, { date } ),
	} );
}

/**
 * Checked price of a rental.
 *
 * @param {number}      productId Product ID.
 * @param {Object}      args      Start, end and qty.
 * @param {AbortSignal} signal    Cancels the request.
 * @return {Promise<Object>} Response.
 */
export function fetchQuote( productId, args, signal ) {
	return apiFetch( {
		path: addQueryArgs( `${ base( productId ) }/quote`, args ),
		signal,
	} );
}

/**
 * Rental prices of a few return times from one start.
 *
 * @param {number}      productId Product ID.
 * @param {Object}      args      Start, ends (list) and qty.
 * @param {AbortSignal} signal    Cancels the request.
 * @return {Promise<Object>} Response.
 */
export function fetchPrices( productId, args, signal ) {
	return apiFetch( {
		path: addQueryArgs( `${ base( productId ) }/prices`, args ),
		signal,
	} );
}
