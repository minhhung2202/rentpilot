/**
 * Price summary of the chosen rental.
 */
import { __ } from '@wordpress/i18n';

/**
 * Rental price, deposit, estimated total and any problems.
 *
 * @param {Object}  props          Props.
 * @param {Object}  props.quote    Quote response, or null.
 * @param {boolean} props.loading  Whether a quote is on its way.
 * @param {string}  props.error    Request error.
 * @param {string}  props.pickup   Pickup day (and time); empty while not chosen.
 * @param {string}  props.returnBy Return day (and time); empty while not chosen.
 * @return {Element|null} Summary.
 */
export default function Summary( { quote, loading, error, pickup, returnBy } ) {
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
					<div className="rentpilot-summary__subtotal">
						<dt>{ __( 'Rental price', 'rentpilot' ) }</dt>
						<dd>{ quote.rental.formatted }</dd>
					</div>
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
