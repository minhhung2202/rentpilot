/**
 * Date helpers on `Y-m-d` strings.
 *
 * Every calculation runs in UTC on calendar dates, so the visitor's own timezone never
 * moves a day. The store timezone is applied on the server.
 */
import { gmdateI18n } from '@wordpress/date';

/**
 * Date object (UTC midnight) of a `Y-m-d` string.
 *
 * @param {string} ymd Date.
 * @return {Date} Date.
 */
export function parse( ymd ) {
	const [ year, month, day ] = ymd.split( '-' ).map( Number );
	return new Date( Date.UTC( year, month - 1, day ) );
}

/**
 * `Y-m-d` string of a UTC date.
 *
 * @param {Date} date Date.
 * @return {string} Date.
 */
export function format( date ) {
	return date.toISOString().slice( 0, 10 );
}

/**
 * A date some days later (or earlier).
 *
 * @param {string} ymd  Date.
 * @param {number} days Days to add.
 * @return {string} Date.
 */
export function addDays( ymd, days ) {
	const date = parse( ymd );
	date.setUTCDate( date.getUTCDate() + days );
	return format( date );
}

/**
 * First day of the month of a date.
 *
 * @param {string} ymd Date.
 * @return {string} Date.
 */
export function monthStart( ymd ) {
	return ymd.slice( 0, 8 ) + '01';
}

/**
 * First day of a month some months later (or earlier).
 *
 * @param {string} ymd    Date.
 * @param {number} months Months to add.
 * @return {string} Date.
 */
export function addMonths( ymd, months ) {
	const date = parse( monthStart( ymd ) );
	date.setUTCMonth( date.getUTCMonth() + months );
	return format( date );
}

/**
 * Last day of the month of a date.
 *
 * @param {string} ymd Date.
 * @return {string} Date.
 */
export function monthEnd( ymd ) {
	return addDays( addMonths( ymd, 1 ), -1 );
}

/**
 * The same day of the month some months later (or earlier), kept within that month.
 *
 * @param {string} ymd    Date.
 * @param {number} months Months to add.
 * @return {string} Date.
 */
export function shiftMonth( ymd, months ) {
	const first = addMonths( ymd, months );
	const last = Number( monthEnd( first ).slice( 8 ) );
	const day = Math.min( Number( ymd.slice( 8 ) ), last );
	return first.slice( 0, 8 ) + String( day ).padStart( 2, '0' );
}

/**
 * Days from one date to another (negative when the second is earlier).
 *
 * @param {string} from Date.
 * @param {string} to   Date.
 * @return {number} Days.
 */
export function daysBetween( from, to ) {
	return Math.round( ( parse( to ) - parse( from ) ) / 86400000 );
}

/**
 * Weekday of a date, 0 (Sunday) to 6.
 *
 * @param {string} ymd Date.
 * @return {number} Weekday.
 */
export function weekday( ymd ) {
	return parse( ymd ).getUTCDay();
}

/**
 * Every date from one date to another, both included.
 *
 * @param {string} from First date.
 * @param {string} to   Last date.
 * @return {string[]} Dates.
 */
export function eachDay( from, to ) {
	const days = [];
	for ( let day = from; day <= to; day = addDays( day, 1 ) ) {
		days.push( day );
	}
	return days;
}

/**
 * Minutes after midnight of an `H:i` time.
 *
 * @param {string} time Time.
 * @return {number} Minutes.
 */
export function toMinutes( time ) {
	const [ hours, minutes ] = time.split( ':' ).map( Number );
	return hours * 60 + minutes;
}

/**
 * `H:i` of minutes after midnight (1440 is `24:00`).
 *
 * @param {number} minutes Minutes.
 * @return {string} Time.
 */
export function fromMinutes( minutes ) {
	const pad = ( value ) => String( value ).padStart( 2, '0' );
	return pad( Math.floor( minutes / 60 ) ) + ':' + pad( minutes % 60 );
}

/**
 * Intl formatter for the store locale, falling back to the browser locale.
 *
 * @param {string} locale  Locale, such as `en-GB`.
 * @param {Object} options Intl.DateTimeFormat options.
 * @return {Intl.DateTimeFormat} Formatter.
 */
export function formatter( locale, options ) {
	const settings = { ...options, timeZone: 'UTC' };
	try {
		return new Intl.DateTimeFormat( locale, settings );
	} catch {
		return new Intl.DateTimeFormat( undefined, settings );
	}
}

/**
 * A date in a PHP date format (the site's date format), with the site's month and day names.
 *
 * @param {string} ymd        Date.
 * @param {string} dateFormat PHP date format, such as `d/m/Y`.
 * @return {string} Date text.
 */
export function formatDate( ymd, dateFormat ) {
	return gmdateI18n( dateFormat, `${ ymd }T00:00:00Z` );
}

/**
 * A time of day in a PHP time format (the site's time format). 1440 (`24:00`) is midnight.
 *
 * @param {number} minutes    Minutes after midnight.
 * @param {string} timeFormat PHP time format, such as `g:i A`.
 * @return {string} Time text.
 */
export function formatTime( minutes, timeFormat ) {
	return gmdateI18n(
		timeFormat,
		`2000-01-01T${ fromMinutes( minutes % 1440 ) }:00Z`
	);
}
