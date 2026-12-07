/**
 * Pickup time and rental length pickers of hourly rentals.
 *
 * Why custom (rule W15): no core component offers a grid of time slots that shows which are
 * taken, or a length stepper over the valid return times. Both are plain buttons.
 */
import { createInterpolateElement, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { daysBetween, fromMinutes, toMinutes } from './dates';

/**
 * Start times that can be picked on the pickup day.
 *
 * @param {Object} day Slots response of the pickup day.
 * @return {string[]} Times.
 */
export function startTimes( day ) {
	return day
		? day.slots
				.filter( ( slot ) => slot.can_start )
				.map( ( slot ) => slot.time )
		: [];
}

/**
 * Return times that can be picked, as minutes after midnight of the return day.
 *
 * On the pickup day only times up to the next taken slot are offered. On a later day every
 * time within opening hours is offered; the quote then checks the whole period.
 *
 * @param {Object} options            Options.
 * @param {Object} options.startDay   Slots response of the pickup day.
 * @param {Object} options.endDay     Slots response of the return day.
 * @param {string} options.start      Pickup date.
 * @param {string} options.end        Return date.
 * @param {string} options.startTime  Pickup time.
 * @param {number} options.qty        Quantity.
 * @param {number} options.minMinutes Shortest rental.
 * @param {number} options.maxMinutes Longest rental.
 * @return {number[]} Minutes.
 */
export function endTimes( {
	startDay,
	endDay,
	start,
	end,
	startTime,
	qty,
	minMinutes,
	maxMinutes,
} ) {
	if ( ! startDay || ! endDay || ! startTime ) {
		return [];
	}
	const from = toMinutes( startTime );
	const offset = daysBetween( start, end ) * 1440;
	const fits = ( minutes ) => {
		const length = offset + minutes - from;
		return (
			length > 0 &&
			length >= minMinutes &&
			( ! maxMinutes || length <= maxMinutes )
		);
	};

	if ( 0 === offset ) {
		const times = [];
		for ( const slot of startDay.slots ) {
			const slotStart = toMinutes( slot.time );
			if ( slotStart < from ) {
				continue;
			}
			if ( slot.free < qty ) {
				break;
			}
			times.push( slotStart + startDay.step );
		}
		return times.filter( fits );
	}

	const times = endDay.slots.map( ( slot ) => toMinutes( slot.time ) );
	times.push( toMinutes( endDay.closes ) );
	return [ ...new Set( times ) ].filter( fits );
}

/**
 * A rental length as text, such as "5 hours" or "1 hour 30 minutes".
 *
 * @param {number} minutes Length in minutes.
 * @return {string} Text.
 */
export function lengthText( minutes ) {
	const hours = Math.floor( minutes / 60 );
	const rest = minutes % 60;
	const parts = [];
	if ( hours ) {
		parts.push(
			/* translators: %d: number of hours. */
			sprintf( _n( '%d hour', '%d hours', hours, 'rentpilot' ), hours )
		);
	}
	if ( rest ) {
		parts.push(
			/* translators: %d: number of minutes. */
			sprintf( _n( '%d minute', '%d minutes', rest, 'rentpilot' ), rest )
		);
	}
	return parts.join( ' ' );
}

/**
 * One time button.
 *
 * @param {Object}     props         Props.
 * @param {string}     props.label   Text on the button, such as "04:30" or ":30".
 * @param {string}     props.time    Full time, such as "04:30".
 * @param {boolean}    props.free    Whether it can be picked.
 * @param {boolean}    props.pressed Whether it is the chosen one.
 * @param {() => void} props.onPick  Called when picked.
 * @return {Element} Button.
 */
function SlotButton( { label, time, free, pressed, onPick } ) {
	let name;
	if ( ! free ) {
		name = sprintf(
			/* translators: %s: time. */
			__( '%s, not available', 'rentpilot' ),
			time
		);
	} else if ( time !== label ) {
		name = time;
	}
	return (
		<button
			type="button"
			className="rentpilot-times__slot"
			aria-pressed={ pressed ? 'true' : 'false' }
			aria-disabled={ free ? undefined : 'true' }
			aria-label={ name }
			onClick={ () => free && onPick() }
		>
			{ label }
		</button>
	);
}

/**
 * Pickup time. Whole-hour slots are plain time buttons. Finer slots use an hour : minute
 * picker: a grid of hours and a minute row (":00 :15 :30 :45") that is always shown, so a whole
 * hour takes one click and "04:30" is ":30" then "04" (or "04", then "Change" and ":30").
 * Taken times stay visible but crossed out.
 *
 * @param {Object}                  props          Props.
 * @param {Object[]}                props.slots    Slots of the pickup day: { time, can_start }.
 * @param {string}                  props.value    Chosen time.
 * @param {(value: string) => void} props.onChange Called with a time.
 * @param {boolean}                 props.loading  Whether slots are loading.
 * @param {string}                  props.note     Note under the times, such as the minimum notice.
 * @param {string}                  props.idPrefix Prefix of element IDs, unique per form.
 * @return {Element} Picker.
 */
export function TimePicker( {
	slots,
	value,
	onChange,
	loading,
	note,
	idPrefix,
} ) {
	const [ chosenMinute, setChosenMinute ] = useState( '' );
	const noteId = `${ idPrefix }-time-note`;

	if ( loading && ! slots.length ) {
		return (
			<p className="rentpilot-times__loading">
				{ __( 'Loading times…', 'rentpilot' ) }
			</p>
		);
	}

	const free = {};
	slots.forEach( ( slot ) => {
		if ( slot.can_start ) {
			free[ slot.time ] = true;
		}
	} );
	const hours = [
		...new Set( slots.map( ( slot ) => slot.time.slice( 0, 2 ) ) ),
	];
	const minutes = [
		...new Set( slots.map( ( slot ) => slot.time.slice( 3 ) ) ),
	].sort();
	const split = minutes.length > 1;

	const valueHour = value ? value.slice( 0, 2 ) : '';
	const minute = value ? value.slice( 3 ) : chosenMinute || minutes[ 0 ];
	const hourFree = ( hour ) =>
		minutes.some( ( item ) => free[ `${ hour }:${ item }` ] );

	// An hour picks the chosen minute, or its first free minute when that one is taken.
	const pickHour = ( hour ) => {
		const time = free[ `${ hour }:${ minute }` ]
			? `${ hour }:${ minute }`
			: `${ hour }:${ minutes.find( ( item ) => free[ `${ hour }:${ item }` ] ) }`;
		setChosenMinute( time.slice( 3 ) );
		onChange( time );
	};
	const pickMinute = ( item ) => {
		setChosenMinute( item );
		if ( valueHour ) {
			onChange( `${ valueHour }:${ item }` );
		}
	};

	return (
		<div className="rentpilot-times">
			{ split && (
				<p className="rentpilot-times__label" aria-hidden="true">
					{ __( 'Hour', 'rentpilot' ) }
				</p>
			) }
			<div
				className="rentpilot-times__slots"
				role="group"
				aria-label={
					split
						? __( 'Pickup hour', 'rentpilot' )
						: __( 'Pickup time', 'rentpilot' )
				}
				aria-describedby={ note ? noteId : undefined }
			>
				{ split
					? hours.map( ( hour ) => (
							<SlotButton
								key={ hour }
								label={ hour }
								time={ `${ hour }:${ minute }` }
								free={ hourFree( hour ) }
								pressed={ hour === valueHour }
								onPick={ () => pickHour( hour ) }
							/>
						) )
					: slots.map( ( slot ) => (
							<SlotButton
								key={ slot.time }
								label={ slot.time }
								time={ slot.time }
								free={ slot.can_start }
								pressed={ slot.time === value }
								onPick={ () => onChange( slot.time ) }
							/>
						) ) }
			</div>
			{ split && (
				<>
					<p className="rentpilot-times__label" aria-hidden="true">
						{ __( 'Minute', 'rentpilot' ) }
					</p>
					<div
						className="rentpilot-times__minutes"
						role="group"
						aria-label={ __( 'Pickup minute', 'rentpilot' ) }
					>
						{ minutes.map( ( item ) => (
							<SlotButton
								key={ item }
								label={ `:${ item }` }
								time={
									valueHour
										? `${ valueHour }:${ item }`
										: `:${ item }`
								}
								free={
									valueHour
										? !! free[ `${ valueHour }:${ item }` ]
										: hours.some(
												( hour ) =>
													free[
														`${ hour }:${ item }`
													]
											)
								}
								pressed={ item === minute }
								onPick={ () => pickMinute( item ) }
							/>
						) ) }
					</div>
				</>
			) }
			{ value && (
				<p className="rentpilot-times__picked">
					{ createInterpolateElement(
						sprintf(
							/* translators: %s: pickup time, such as "06:30". */
							__( 'Pickup at <strong>%s</strong>', 'rentpilot' ),
							value
						),
						{ strong: <strong /> }
					) }
				</p>
			) }
			{ ! Object.keys( free ).length && ! note && (
				<p className="rentpilot-times__note">
					{ __(
						'No free time on this day. Please choose another day.',
						'rentpilot'
					) }
				</p>
			) }
			{ note && (
				<p className="rentpilot-times__note" id={ noteId }>
					{ note }
				</p>
			) }
		</div>
	);
}

/**
 * Rental length stepper over the valid return times, with shortcuts to the discount lengths.
 *
 * @param {Object}                  props            Props.
 * @param {number[]}                props.ends       Valid return times, minutes after midnight of the return day.
 * @param {string}                  props.endTime    Chosen return time (`H:i`, may be `24:00`).
 * @param {(value: string) => void} props.onEndTime  Called with a return time.
 * @param {number}                  props.offset     Minutes from pickup-day midnight to return-day midnight.
 * @param {string}                  props.startTime  Pickup time.
 * @param {Object[]}                props.discounts  Discounts: { minutes, percent }.
 * @param {string}                  props.returnDay  Return day as text.
 * @param {?(() => void)}           props.onLaterDay Lets the customer pick a later return day; null when not allowed.
 * @param {string}                  props.idPrefix   Prefix of element IDs, unique per form.
 * @return {Element} Picker.
 */
export function LengthPicker( {
	ends,
	endTime,
	onEndTime,
	offset,
	startTime,
	discounts,
	returnDay,
	onLaterDay,
	idPrefix,
} ) {
	const from = toMinutes( startTime );
	const lengthOf = ( end ) => offset + end - from;
	const index = endTime ? ends.indexOf( toMinutes( endTime ) ) : -1;

	if ( ! ends.length ) {
		return (
			<div className="rentpilot-length">
				<p className="rentpilot-times__note">
					{ __(
						'No rental length fits from this pickup time. Please choose another time.',
						'rentpilot'
					) }
				</p>
				{ onLaterDay && (
					<button
						type="button"
						className="rentpilot-length__later"
						onClick={ onLaterDay }
					>
						{ __( 'Return on a later day', 'rentpilot' ) }
					</button>
				) }
			</div>
		);
	}

	const length = index >= 0 ? lengthOf( ends[ index ] ) : 0;
	const pick = ( position ) => onEndTime( fromMinutes( ends[ position ] ) );

	// Shortcuts: the shortest length, then the first length of each discount.
	const shortcuts = [ { position: 0, percent: 0 } ];
	discounts.forEach( ( discount ) => {
		const position = ends.findIndex(
			( end ) => lengthOf( end ) >= discount.minutes
		);
		if (
			position > 0 &&
			! shortcuts.some( ( item ) => item.position === position )
		) {
			shortcuts.push( { position, percent: discount.percent } );
		}
	} );

	const next = discounts.find(
		( discount ) =>
			discount.minutes > length &&
			ends.some( ( end ) => lengthOf( end ) >= discount.minutes )
	);
	const current = discounts
		.filter( ( discount ) => discount.minutes <= length )
		.pop();
	const valueId = `${ idPrefix }-length`;

	return (
		<div className="rentpilot-length">
			<div className="rentpilot-length__stepper">
				<button
					type="button"
					className="rentpilot-length__step"
					aria-label={ __( 'Shorter', 'rentpilot' ) }
					aria-controls={ valueId }
					disabled={ index <= 0 }
					onClick={ () => pick( index - 1 ) }
				>
					<span aria-hidden="true">−</span>
				</button>
				<output
					className="rentpilot-length__value"
					id={ valueId }
					aria-live="polite"
				>
					{ index >= 0 ? lengthText( length ) : '–' }
					{ current && (
						<span className="rentpilot-length__badge">
							{ sprintf(
								/* translators: %s: discount percentage. */
								__( '%s%% off', 'rentpilot' ),
								current.percent
							) }
						</span>
					) }
				</output>
				<button
					type="button"
					className="rentpilot-length__step"
					aria-label={ __( 'Longer', 'rentpilot' ) }
					aria-controls={ valueId }
					disabled={ index < 0 || index >= ends.length - 1 }
					onClick={ () => pick( index + 1 ) }
				>
					<span aria-hidden="true">+</span>
				</button>
			</div>

			{ shortcuts.length > 1 && (
				<div
					className="rentpilot-length__shortcuts"
					role="group"
					aria-label={ __( 'Quick lengths', 'rentpilot' ) }
				>
					{ shortcuts.map( ( item ) => (
						<button
							key={ item.position }
							type="button"
							className="rentpilot-length__shortcut"
							aria-pressed={
								item.position === index ? 'true' : 'false'
							}
							onClick={ () => pick( item.position ) }
						>
							{ lengthText( lengthOf( ends[ item.position ] ) ) }
							{ item.percent > 0 && (
								<span className="rentpilot-length__tag">
									{ sprintf(
										/* translators: %s: discount percentage. */
										__( '−%s%%', 'rentpilot' ),
										item.percent
									) }
								</span>
							) }
						</button>
					) ) }
				</div>
			) }

			{ index >= 0 && (
				<p className="rentpilot-length__return">
					{ sprintf(
						/* translators: 1: return time, 2: return day. */
						__( 'Return by %1$s, %2$s', 'rentpilot' ),
						fromMinutes( ends[ index ] ),
						returnDay
					) }
				</p>
			) }
			{ next && index >= 0 && (
				<p className="rentpilot-length__nudge">
					{ sprintf(
						/* translators: 1: extra rental length, such as "1 hour", 2: discount percentage. */
						__(
							'Rent %1$s longer to get %2$s%% off.',
							'rentpilot'
						),
						lengthText( next.minutes - length ),
						next.percent
					) }
				</p>
			) }
			{ onLaterDay && (
				<button
					type="button"
					className="rentpilot-length__later"
					onClick={ onLaterDay }
				>
					{ __( 'Return on a later day', 'rentpilot' ) }
				</button>
			) }
		</div>
	);
}
