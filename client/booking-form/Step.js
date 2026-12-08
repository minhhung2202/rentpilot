/**
 * One step of the booking form: a heading, and either its fields (open) or a one-line summary
 * with a "Change" button (done).
 */
import { useEffect, useRef } from '@wordpress/element';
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
 * @param {number}     props.focus    Changes when the customer's action opened this step, so the
 *                                    keyboard focus moves to its heading; 0 never moves it.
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
	focus = 0,
	children,
} ) {
	const headingId = `${ idPrefix }-step-${ id }`;
	const heading = useRef( null );
	const focused = useRef( 0 );

	// The control the customer used is gone once a step closes, so the focus would fall back to
	// the page. Move it to the heading of the step their action opened instead.
	useEffect( () => {
		if ( open && focus && focus !== focused.current && heading.current ) {
			focused.current = focus;
			heading.current.focus();
		}
	}, [ open, focus ] );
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
				<h3
					className="rentpilot-step__title"
					id={ headingId }
					ref={ heading }
					tabIndex={ -1 }
				>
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
