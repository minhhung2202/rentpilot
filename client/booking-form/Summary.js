/**
 * Price summary of the chosen rental.
 */
import { __, sprintf } from '@wordpress/i18n';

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
				<p className="rentpilot-summary__error">{ error }</p>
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
				<ul className="rentpilot-summary__errors">
					{ quote.errors.map( ( item ) => (
						<li key={ item.code }>{ item.message }</li>
					) ) }
				</ul>
			) }
			{ quote.rental && (
				<dl className="rentpilot-summary__lines">
					<div>
						<dt>
							{ sprintf(
								/* translators: %s: rental length, such as "3 days". */
								__( 'Rental (%s)', 'rentpilot' ),
								quote.duration
							) }
						</dt>
						<dd>{ quote.rental.formatted }</dd>
					</div>
					{ quote.discount > 0 && (
						<div className="rentpilot-summary__discount">
							<dt>
								{ __( 'Long rental discount', 'rentpilot' ) }
							</dt>
							<dd>
								{ sprintf(
									/* translators: %s: discount percentage. */
									__( '%s%% included', 'rentpilot' ),
									quote.discount
								) }
							</dd>
						</div>
					) }
					{ hasDeposit && (
						<div>
							<dt>{ __( 'Refundable deposit', 'rentpilot' ) }</dt>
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
