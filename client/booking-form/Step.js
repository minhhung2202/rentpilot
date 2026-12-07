/**
 * One step of the booking form: a heading, and either its fields (open) or a one-line summary
 * with a "Change" button (done).
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * A form step.
 *
 * @param {Object}     props          Props.
 * @param {string}     props.id       Step key, unique within the form.
 * @param {number}     props.number   Step number shown before the title; none for a single step.
 * @param {string}     props.title    Title.
 * @param {boolean}    props.open     Whether the fields are shown.
 * @param {string}     props.summary  What was chosen; empty while nothing is.
 * @param {() => void} props.onEdit   Opens the step again.
 * @param {string}     props.idPrefix Prefix of element IDs, unique per form.
 * @param {Element}    props.children Fields.
 * @return {Element} Step.
 */
export default function Step( {
	id,
	number,
	title,
	open,
	summary,
	onEdit,
	idPrefix,
	children,
} ) {
	const headingId = `${ idPrefix }-step-${ id }`;
	let state = 'is-pending';
	if ( open ) {
		state = 'is-open';
	} else if ( summary ) {
		state = 'is-done';
	}

	return (
		<section
			className={ `rentpilot-step ${ state }` }
			aria-labelledby={ headingId }
		>
			<div className="rentpilot-step__header">
				<h3 className="rentpilot-step__title" id={ headingId }>
					{ number ? (
						<span className="rentpilot-step__number">
							{ number }
						</span>
					) : null }
					{ title }
				</h3>
				{ ! open && summary ? (
					<>
						<span className="rentpilot-step__summary">
							{ summary }
						</span>
						<button
							type="button"
							className="rentpilot-step__edit"
							onClick={ onEdit }
							aria-label={ sprintf(
								/* translators: %s: step title, such as "Pickup date". */
								__( 'Change %s', 'rentpilot' ),
								title
							) }
						>
							{ __( 'Change', 'rentpilot' ) }
						</button>
					</>
				) : null }
			</div>
			{ open ? (
				<div className="rentpilot-step__body">{ children }</div>
			) : null }
		</section>
	);
}
