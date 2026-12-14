/**
 * Return point of an hourly rental. No WordPress imports, so it also runs in plain Node tests
 * (`npm run test:js`).
 */

/**
 * The real return point of a return time listed on a day: a time of 1440 (`24:00`) or more
 * falls on a later day, so "24:00 on the 13th" is midnight starting the 14th, as in the cart.
 *
 * @param {string} ymd     Day the return time is listed on, `Y-m-d`.
 * @param {number} minutes Minutes after that day's midnight.
 * @return {{day: string, minutes: number, stamp: string}} Return day, minutes after its
 *                                                       midnight, and `Y-m-d H:i`.
 */
export function returnPoint( ymd, minutes ) {
	const days = Math.floor( minutes / 1440 );
	const rest = minutes - days * 1440;
	let day = ymd;
	if ( days ) {
		const date = new Date( `${ ymd }T00:00:00Z` );
		date.setUTCDate( date.getUTCDate() + days );
		day = date.toISOString().slice( 0, 10 );
	}
	const pad = ( value ) => String( value ).padStart( 2, '0' );
	return {
		day,
		minutes: rest,
		stamp: `${ day } ${ pad( Math.floor( rest / 60 ) ) }:${ pad( rest % 60 ) }`,
	};
}
