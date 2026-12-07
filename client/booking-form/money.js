/**
 * Amounts in the store currency, formatted like WooCommerce's wc_price() (plain text).
 */

/**
 * No-break space between symbol and number.
 */
const NBSP = '\u00a0';

/**
 * Format an amount.
 *
 * @param {number}  amount   Amount.
 * @param {Object}  currency Store currency: symbol, position, decimals, decimal, thousand.
 * @param {boolean} precise  Show at least two decimals for a fraction, such as a price per hour.
 * @return {string} Text, such as "£12" or "12,50 €".
 */
export default function formatMoney( amount, currency, precise = false ) {
	const settings = {
		symbol: '',
		position: 'left',
		decimals: 2,
		decimal: '.',
		thousand: ',',
		...( currency || {} ),
	};
	const decimals =
		precise && ! Number.isInteger( amount )
			? Math.max( 2, settings.decimals )
			: settings.decimals;
	const fixed = Math.abs( amount ).toFixed( decimals );
	const [ whole, fraction ] = fixed.split( '.' );
	const number =
		whole.replace( /\B(?=(\d{3})+(?!\d))/g, settings.thousand ) +
		( fraction ? settings.decimal + fraction : '' );
	const patterns = {
		left: `${ settings.symbol }${ number }`,
		right: `${ number }${ settings.symbol }`,
		left_space: `${ settings.symbol }${ NBSP }${ number }`,
		right_space: `${ number }${ NBSP }${ settings.symbol }`,
	};
	const text = patterns[ settings.position ] || patterns.left;
	return amount < 0 ? `-${ text }` : text;
}
