/**
 * Extras the customer can add to the rental, such as a helmet: one checkbox each.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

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
 * The extras fieldset. A required extra is always added: its checkbox is shown ticked and
 * cannot be changed, and a hidden field sends it. An extra that is not free for the chosen
 * period can not be ticked; when it is already ticked it stays enabled, so the customer can
 * untick it.
 *
 * @param {Object}                             props          Props.
 * @param {Object[]}                           props.extras   Extras from the config ({key, label, required, note}).
 * @param {string[]}                           props.selected Keys of the chosen extras, required ones included.
 * @param {Object}                             props.states   Availability by key from the quote ({available, free}).
 * @param {number}                             props.qty      Items rented.
 * @param {(key: string, on: boolean) => void} props.onToggle Called with a key and whether it is now chosen.
 * @param {string}                             props.idPrefix Prefix of element IDs.
 * @return {Element} Fieldset.
 */
export default function Extras( {
	extras,
	selected,
	states,
	qty,
	onToggle,
	idPrefix,
} ) {
	return (
		<fieldset className="rentpilot-extras">
			<legend className="rentpilot-extras__title">
				{ __( 'Extras', 'rentpilot' ) }
			</legend>
			{ qty > 1 && (
				<p className="rentpilot-extras__hint">
					{ sprintf(
						/* translators: %d: number of items rented. */
						__(
							'Each extra is added once per item: %d of each.',
							'rentpilot'
						),
						qty
					) }
				</p>
			) }
			<ul className="rentpilot-extras__list">
				{ extras.map( ( extra ) => {
					const id = `${ idPrefix }-extra-${ extra.key }`;
					const checked = selected.includes( extra.key );
					const note = unavailableNote( states[ extra.key ], qty );
					const disabled = extra.required || ( !! note && ! checked );
					return (
						<li
							key={ extra.key }
							className={
								'rentpilot-extras__item' +
								( note ? ' is-unavailable' : '' )
							}
						>
							<input
								id={ id }
								type="checkbox"
								name={
									extra.required
										? undefined
										: 'rentpilot_extras[]'
								}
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
							{ extra.required && (
								<input
									type="hidden"
									name="rentpilot_extras[]"
									value={ extra.key }
								/>
							) }
							<label htmlFor={ id }>
								<span className="rentpilot-extras__label">
									{ extra.label }
								</span>
								{ extra.note && (
									<span className="rentpilot-extras__price">
										{ extra.note }
									</span>
								) }
								{ extra.required && (
									<span className="rentpilot-extras__required">
										{ __( 'Required', 'rentpilot' ) }
									</span>
								) }
							</label>
							{ note && (
								<span
									id={ `${ id }-note` }
									className="rentpilot-extras__note"
								>
									{ note }
								</span>
							) }
						</li>
					);
				} ) }
			</ul>
		</fieldset>
	);
}
