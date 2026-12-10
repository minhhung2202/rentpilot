/**
 * Extras the customer can add to the rental, such as a helmet: one row each, laid out like the
 * rental length options (the whole row is the label, the price on the right).
 */
import { createInterpolateElement } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

/**
 * A name or price with the number of items added when there is more than one, such as
 * "Helmet × 2".
 *
 * @param {string} text Text for one item.
 * @param {number} qty  Items rented.
 * @return {string} Text.
 */
export function timesQty( text, qty ) {
	return qty > 1
		? sprintf(
				/* translators: 1: extra name or price, such as "Helmet" or "£2 / day", 2: number of items rented. */
				_x( '%1$s × %2$d', 'extra and number of items', 'rentpilot' ),
				text,
				qty
			)
		: text;
}

/**
 * Why an extra cannot be added for the chosen period, or an empty string.
 *
 * @param {Object|undefined} state Availability from the quote, or undefined.
 * @param {number}           qty   Items rented (one extra per item).
 * @return {string} Note.
 */
function unavailableNote( state, qty ) {
	if ( ! state || false !== state.available ) {
		return '';
	}
	if ( state.free > 0 ) {
		return sprintf(
			/* translators: 1: number still free, 2: number of items rented. */
			_n(
				'Only %1$d is left for the chosen period, you are renting %2$d.',
				'Only %1$d are left for the chosen period, you are renting %2$d.',
				state.free,
				'rentpilot'
			),
			state.free,
			qty
		);
	}
	return __( 'Not available for the chosen period.', 'rentpilot' );
}

/**
 * Why an extra cannot be added, under its name.
 *
 * @param {Object} props      Props.
 * @param {string} props.id   Element ID, for aria-describedby.
 * @param {string} props.note Reason (see unavailableNote()).
 * @return {Element} Note.
 */
function UnavailableNote( { id, note } ) {
	return (
		<span id={ id } className="rentpilot-extra__sub rentpilot-extra__note">
			{ createInterpolateElement(
				sprintf(
					/* translators: %s: why the extra cannot be added, such as "Not available for the chosen period." */
					__( '<strong>Unavailable:</strong> %s', 'rentpilot' ),
					note
				),
				{ strong: <strong /> }
			) }
		</span>
	);
}

/**
 * Price column of an extra: the amount for this rental (all items) on top, how it is charged
 * below, such as "£2 / day × 2".
 *
 * @param {Object}           props         Props.
 * @param {Object}           props.extra   Extra from the config ({note}).
 * @param {Object|undefined} props.state   State from the quote ({amount}).
 * @param {number}           props.qty     Items rented.
 * @param {boolean}          props.loading Whether a quote is on its way.
 * @return {Element} Price.
 */
function Price( { extra, state, qty, loading } ) {
	const amount = state && state.amount ? state.amount.formatted : '';
	return (
		<span className="rentpilot-extra__price">
			{ amount ? <strong>{ amount }</strong> : null }
			{ ! amount && loading ? <strong>…</strong> : null }
			{ extra.note ? (
				<span className="rentpilot-extra__unit">
					{ timesQty( extra.note, qty ) }
				</span>
			) : null }
		</span>
	);
}

/**
 * The extras of the Extras step. A required extra is always added: it shows a fixed tick in
 * place of a checkbox. An extra that is not free for the chosen period can not be ticked; when
 * it is already ticked it stays enabled, so the customer can untick it. The chosen extras are
 * sent by hidden fields of the booking form, so they are kept while this step is closed.
 *
 * @param {Object}                             props          Props.
 * @param {Object[]}                           props.extras   Extras from the config ({key, label, required, note}).
 * @param {string[]}                           props.selected Keys of the chosen extras, required ones included.
 * @param {Object}                             props.states   State by key from the quote ({available, free, amount, detail}).
 * @param {number}                             props.qty      Items rented.
 * @param {boolean}                            props.loading  Whether a quote is on its way.
 * @param {(key: string, on: boolean) => void} props.onToggle Called with a key and whether it is now chosen.
 * @param {string}                             props.idPrefix Prefix of element IDs.
 * @return {Element} Extras.
 */
export default function Extras( {
	extras,
	selected,
	states,
	qty,
	loading,
	onToggle,
	idPrefix,
} ) {
	return (
		<>
			<p className="rentpilot-step__hint">
				{ qty > 1
					? sprintf(
							/* translators: %d: number of items rented. */
							__(
								'One of each extra per item you rent (%d).',
								'rentpilot'
							),
							qty
						)
					: __( 'Add what you need for this rental.', 'rentpilot' ) }
			</p>
			<fieldset className="rentpilot-extras">
				<legend className="screen-reader-text">
					{ __( 'Extras', 'rentpilot' ) }
				</legend>
				{ extras.map( ( extra ) => {
					const id = `${ idPrefix }-extra-${ extra.key }`;
					const state = states[ extra.key ];
					const name = (
						<strong className="rentpilot-extra__name">
							{ timesQty( extra.label, qty ) }
						</strong>
					);
					const price = (
						<Price
							extra={ extra }
							state={ state }
							qty={ qty }
							loading={ loading }
						/>
					);

					if ( extra.required ) {
						const requiredNote = unavailableNote( state, qty );
						return (
							<div
								key={ extra.key }
								className={
									'rentpilot-extra is-required' +
									( requiredNote ? ' is-unavailable' : '' )
								}
							>
								<span
									className="rentpilot-extra__box rentpilot-extra__tick"
									aria-hidden="true"
								/>
								<span className="rentpilot-extra__what">
									<span className="rentpilot-extra__head">
										{ name }
										<span className="rentpilot-extra__tag">
											{ __( 'Required', 'rentpilot' ) }
										</span>
									</span>
									{ requiredNote ? (
										<UnavailableNote
											note={ requiredNote }
										/>
									) : (
										<span className="rentpilot-extra__sub">
											{ __(
												'Always included',
												'rentpilot'
											) }
										</span>
									) }
								</span>
								{ price }
							</div>
						);
					}

					const checked = selected.includes( extra.key );
					const note = unavailableNote( state, qty );
					const disabled = !! note && ! checked;
					let sub = null;
					if ( note ) {
						sub = (
							<UnavailableNote
								id={ `${ id }-note` }
								note={ note }
							/>
						);
					} else if ( state && state.detail ) {
						sub = (
							<span className="rentpilot-extra__sub">
								{ state.detail }
							</span>
						);
					}
					return (
						<label
							key={ extra.key }
							htmlFor={ id }
							className={
								'rentpilot-extra' +
								( checked ? ' is-checked' : '' ) +
								( note ? ' is-unavailable' : '' ) +
								( disabled ? ' is-disabled' : '' )
							}
						>
							<input
								id={ id }
								className="rentpilot-extra__box rentpilot-extra__check"
								type="checkbox"
								value={ extra.key }
								checked={ checked }
								disabled={ disabled }
								aria-describedby={
									note ? `${ id }-note` : undefined
								}
								onChange={ ( event ) =>
									onToggle( extra.key, event.target.checked )
								}
							/>
							<span className="rentpilot-extra__what">
								<span className="rentpilot-extra__head">
									{ name }
								</span>
								{ sub }
							</span>
							{ price }
						</label>
					);
				} ) }
			</fieldset>
		</>
	);
}
