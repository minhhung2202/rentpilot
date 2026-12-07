/**
 * Price summary of the chosen rental.
 */
import { __ } from '@wordpress/i18n';

/**
 * Rental price, deposit, estimated total and any problems.
 *
 * @param {Object}  props         Props.
 * @param {Object}  props.quote   Quote response, or null.
 * @param {boolean} props.loading Whether a quote is on its way.
 * @param {string}  props.error   Request error.
 * @return {Element|null} Summary.
 */
export default function Summary( { quote, loading, error } ) {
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
					{ quote.rental_time && (
						<div className="rentpilot-summary__time">
							<dt>{ __( 'Rental time', 'rentpilot' ) }</dt>
							<dd>{ quote.rental_time }</dd>
						</div>
					) }
					{ ( quote.lines || [] ).map( ( line ) => (
						<div
							key={ line.label }
							className={
								line.amount.amount < 0
									? 'rentpilot-summary__discount'
									: undefined
							}
						>
							<dt>{ line.label }</dt>
							<dd>{ line.amount.formatted }</dd>
						</div>
					) ) }
					{ hasDeposit && (
						<div className="rentpilot-summary__subtotal">
							<dt>{ __( 'Rental price', 'rentpilot' ) }</dt>
							<dd>{ quote.rental.formatted }</dd>
						</div>
					) }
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
