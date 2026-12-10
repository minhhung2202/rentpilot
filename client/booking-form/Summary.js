/**
 * Price summary of the chosen rental.
 */
import { __, _x, sprintf } from '@wordpress/i18n';

/**
 * Shown amount of a price line; a surcharge for the dates rented reads "+£6", like in the cart.
 *
 * @param {Object} line Price line from the quote.
 * @return {string} Amount.
 */
function lineAmount( line ) {
	if ( 'adjustment' !== line.type || line.amount.amount <= 0 ) {
		return line.amount.formatted;
	}
	return sprintf(
		/* translators: %s: amount added to the price, such as "£6". */
		_x( '+%s', 'price surcharge', 'rentpilot' ),
		line.amount.formatted
	);
}

/**
 * Rental price (with how it is made up when it changes with the dates), extras, deposit,
 * estimated total and any problems.
 *
 * @param {Object}   props                Props.
 * @param {Object}   props.quote          Quote response, or null.
 * @param {boolean}  props.loading        Whether a quote is on its way.
 * @param {string}   props.error          Request error.
 * @param {string}   props.pickup         Pickup day (and time); empty while not chosen.
 * @param {string}   props.returnBy       Return day (and time); empty while not chosen.
 * @param {string[]} props.requiredExtras Keys of required extras shown here only (no Extras
 *                                        step): their lines get a "Required" tag.
 * @return {Element|null} Summary.
 */
export default function Summary( {
	quote,
	loading,
	error,
	pickup,
	returnBy,
	requiredExtras = [],
} ) {
	if ( error ) {
		return (
			<div className="rentpilot-summary" aria-live="polite">
				<ul className="woocommerce-error" role="alert">
					<li>{ error }</li>
				</ul>
			</div>
		);
	}
	if ( ! quote ) {
		return loading ? (
			<div className="rentpilot-summary is-loading" aria-live="polite">
				<p>{ __( 'Calculating price…', 'rentpilot' ) }</p>
			</div>
		) : null;
	}

	const hasDeposit = quote.deposit && quote.deposit.amount > 0;
	// How the price is made up, shown when a price changes with the dates rented (such as a
	// weekend surcharge); otherwise the rental price alone says it all. Extras are listed after
	// the rental price.
	const lines = Array.isArray( quote.lines ) ? quote.lines : [];
	const rentalLines = lines.filter( ( line ) => 'extra' !== line.type );
	const extraLines = lines.filter( ( line ) => 'extra' === line.type );
	const breakdown = rentalLines.some( ( line ) => 'adjustment' === line.type )
		? rentalLines
		: [];

	return (
		<div
			className={ 'rentpilot-summary' + ( loading ? ' is-loading' : '' ) }
			aria-live="polite"
			aria-busy={ loading ? 'true' : 'false' }
		>
			{ quote.errors && quote.errors.length > 0 && (
				<ul className="woocommerce-error" role="alert">
					{ quote.errors.map( ( item ) => (
						<li key={ item.code }>{ item.message }</li>
					) ) }
				</ul>
			) }
			{ quote.rental && (
				<dl className="rentpilot-summary__lines">
					{ pickup && (
						<div className="rentpilot-summary__pickup">
							<dt>{ __( 'Pickup', 'rentpilot' ) }</dt>
							<dd>{ pickup }</dd>
						</div>
					) }
					{ returnBy && (
						<div className="rentpilot-summary__return">
							<dt>{ __( 'Return by', 'rentpilot' ) }</dt>
							<dd>{ returnBy }</dd>
						</div>
					) }
					{ breakdown.map( ( line, index ) => (
						<div
							key={ index }
							className={
								'rentpilot-summary__part rentpilot-summary__part--' +
								line.type
							}
						>
							<dt>{ line.label }</dt>
							<dd>{ lineAmount( line ) }</dd>
						</div>
					) ) }
					<div className="rentpilot-summary__subtotal">
						<dt>{ __( 'Rental price', 'rentpilot' ) }</dt>
						<dd>{ quote.rental.formatted }</dd>
					</div>
					{ extraLines.map( ( line, index ) => (
						<div
							key={ `extra-${ index }` }
							className="rentpilot-summary__part rentpilot-summary__part--extra"
						>
							<dt>
								{ line.label }
								{ requiredExtras.includes( line.key ) && (
									<>
										{ ' ' }
										<span className="rentpilot-extra__tag">
											{ __( 'Required', 'rentpilot' ) }
										</span>
									</>
								) }
							</dt>
							<dd>{ line.amount.formatted }</dd>
						</div>
					) ) }
					{ hasDeposit && (
						<div className="rentpilot-summary__deposit">
							<dt>
								{ __(
									'Refundable deposit, paid back after return',
									'rentpilot'
								) }
							</dt>
							<dd>{ quote.deposit.formatted }</dd>
						</div>
					) }
					<div className="rentpilot-summary__total">
						<dt>{ __( 'Estimated total', 'rentpilot' ) }</dt>
						<dd>{ quote.total.formatted }</dd>
					</div>
				</dl>
			) }
		</div>
	);
}
