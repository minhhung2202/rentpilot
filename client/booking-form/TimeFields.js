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
 * @param {Object}                  props           Props.
 * @param {Object[]}                props.slots     Slots of the pickup day: { time, can_start }.
 * @param {string}                  props.value     Chosen time.
 * @param {(value: string) => void} props.onChange  Called with a time.
 * @param {boolean}                 props.loading   Whether slots are loading.
 * @param {string}                  props.note      Note under the times, such as the minimum notice.
 * @param {string}                  props.idPrefix  Prefix of element IDs, unique per form.
 * @param {() => void}              props.onConfirm Moves on to the rental length.
 * @return {Element} Picker.
 */
export function TimePicker( {
	slots,
	value,
	onChange,
	loading,
	note,
	idPrefix,
	onConfirm,
} ) {
	const [ chosenHour, setChosenHour ] = useState( '' );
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

	// Nothing is preselected: the time is set once both an hour and a minute are chosen.
	const valueHour = value ? value.slice( 0, 2 ) : chosenHour;
	const minute = value ? value.slice( 3 ) : chosenMinute;
	const hourFree = ( hour ) =>
		minutes.some( ( item ) => free[ `${ hour }:${ item }` ] );

	// An hour keeps the chosen minute, or takes its first free minute when that one is taken.
	const pickHour = ( hour ) => {
		setChosenHour( hour );
		if ( ! minute ) {
			return;
		}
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
			<p className="rentpilot-step__hint">
				{ split
					? __( 'Choose an hour, then a minute.', 'rentpilot' )
					: __( 'Choose your pickup time.', 'rentpilot' ) }
			</p>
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
								time={ minute ? `${ hour }:${ minute }` : hour }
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
				<div className="rentpilot-times__picked">
					<span>
						{ createInterpolateElement(
							sprintf(
								/* translators: %s: pickup time, such as "06:30". */
								__(
									'Pickup at <strong>%s</strong>',
									'rentpilot'
								),
								value
							),
							{ strong: <strong /> }
						) }
					</span>
					<button
						type="button"
						className="button rentpilot-times__confirm"
						onClick={ onConfirm }
					>
						{ __( 'Confirm', 'rentpilot' ) }
						<svg
							width="14"
							height="14"
							viewBox="0 0 24 24"
							fill="none"
							stroke="currentColor"
							strokeWidth="2.5"
							strokeLinecap="round"
							strokeLinejoin="round"
							aria-hidden="true"
							focusable="false"
						>
							<path d="M5 12h14M13 6l6 6-6 6" />
						</svg>
					</button>
				</div>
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
 * Positions in `ends` worth listing with their price: the shortest length, the end of the
 * starting package, the first length of each discount and the longest length. Six at most.
 *
 * @param {Object}                  options           Options.
 * @param {number[]}                options.ends      Valid return times, minutes after midnight of the return day.
 * @param {(end: number) => number} options.lengthOf  Rental length in minutes of a return time.
 * @param {Object[]}                options.discounts Discounts: { minutes, percent }.
 * @param {number}                  options.package   Starting package length in minutes; 0 without one.
 * @return {number[]} Positions, shortest first.
 */
export function keyPositions( { ends, lengthOf, discounts, package: pack } ) {
	if ( ! ends.length ) {
		return [];
	}
	const positions = [ 0 ];
	if ( pack ) {
		const within = ends.filter( ( end ) => lengthOf( end ) <= pack );
		if ( within.length ) {
			positions.push( within.length - 1 );
		}
	}
	discounts.forEach( ( discount ) => {
		const position = ends.findIndex(
			( end ) => lengthOf( end ) >= discount.minutes
		);
		if ( position >= 0 ) {
			positions.push( position );
		}
	} );
	positions.push( ends.length - 1 );
	return [ ...new Set( positions ) ].sort( ( a, b ) => a - b ).slice( 0, 6 );
}

/**
 * The smart default among priced positions: the longest one that costs no more than the
 * shortest, so a starting package or a discount is used in full.
 *
 * @param {number[]}        positions Key positions.
 * @param {(Object|null)[]} priced    Price of each key position: { amount, bookable }, or null.
 * @return {number} Position.
 */
export function bestPosition( positions, priced ) {
	const first = priced[ 0 ];
	if ( ! first ) {
		return positions[ 0 ];
	}
	let best = positions[ 0 ];
	positions.forEach( ( position, index ) => {
		const price = priced[ index ];
		if ( price && price.bookable && price.amount <= first.amount ) {
			best = position;
		}
	} );
	return best;
}

/**
 * Rental length: the key lengths with their real price, plus a stepper for any other length.
 *
 * @param {Object}                                        props            Props.
 * @param {number[]}                                      props.ends       Valid return times, minutes after midnight of the return day.
 * @param {string}                                        props.endTime    Chosen return time (`H:i`, may be `24:00`).
 * @param {(value: string) => void}                       props.onEndTime  Called with a return time.
 * @param {number}                                        props.offset     Minutes from pickup-day midnight to return-day midnight.
 * @param {string}                                        props.startTime  Pickup time.
 * @param {Object[]}                                      props.discounts  Discounts: { minutes, percent }.
 * @param {number[]}                                      props.positions  Key positions in `ends`.
 * @param {(Object|null)[]}                               props.priced     Price of each key position: { amount, bookable }, or null.
 * @param {boolean}                                       props.loading    Whether prices are loading.
 * @param {number}                                        props.best       Smart default position.
 * @param {number}                                        props.maxMinutes Longest rental; 0 when none.
 * @param {number|null}                                   props.closes     Closing time of the return day in minutes, or null.
 * @param {string}                                        props.returnDay  Return day as text.
 * @param {(amount: number, precise?: boolean) => string} props.money      Formats an amount; `precise` keeps decimals.
 * @param {?(() => void)}                                 props.onLaterDay Lets the customer pick a later return day; null when not allowed.
 * @param {string}                                        props.idPrefix   Prefix of element IDs, unique per form.
 * @return {Element} Picker.
 */
export function LengthPicker( {
	ends,
	endTime,
	onEndTime,
	offset,
	startTime,
	discounts,
	positions,
	priced,
	loading,
	best,
	maxMinutes,
	closes,
	returnDay,
	money,
	onLaterDay,
	idPrefix,
} ) {
	const from = toMinutes( startTime );
	const lengthOf = ( end ) => offset + end - from;
	const index = endTime ? ends.indexOf( toMinutes( endTime ) ) : -1;
	const laterDay = onLaterDay && (
		<button
			type="button"
			className="rentpilot-length__later"
			onClick={ onLaterDay }
		>
			{ __( 'Return on a later day', 'rentpilot' ) }
		</button>
	);

	if ( ! ends.length ) {
		return (
			<div className="rentpilot-length">
				<p className="rentpilot-times__note">
					{ __(
						'No rental length fits from this pickup time. Please choose another time.',
						'rentpilot'
					) }
				</p>
				{ laterDay }
			</div>
		);
	}

	const pick = ( position ) => onEndTime( fromMinutes( ends[ position ] ) );
	const until = ( end ) =>
		offset
			? sprintf(
					/* translators: 1: return time, 2: return day. */
					__( 'until %1$s, %2$s', 'rentpilot' ),
					fromMinutes( end ),
					returnDay
				)
			: sprintf(
					/* translators: %s: return time. */
					__( 'until %s', 'rentpilot' ),
					fromMinutes( end )
				);

	// The longest rental allowed does not fit on this day: say why.
	const last = ends[ ends.length - 1 ];
	const cut =
		! offset && maxMinutes > 0 && lengthOf( last ) < maxMinutes
			? { closing: null !== closes && last >= closes }
			: null;

	const rows = positions.map( ( position, row ) => {
		const end = ends[ position ];
		const price = priced[ row ];
		const discount = discounts
			.filter( ( item ) => item.minutes <= lengthOf( end ) )
			.pop();
		let badge = '';
		let note = '';
		const isBest = position === best && row > 0;
		if ( isBest ) {
			badge = __( 'Best value', 'rentpilot' );
			const same = positions
				.slice( 0, row )
				.filter(
					( other, at ) =>
						priced[ at ] &&
						price &&
						priced[ at ].amount === price.amount
				)
				.pop();
			if ( undefined !== same ) {
				note = sprintf(
					/* translators: %s: rental length, such as "2 hours". */
					__( 'same price as %s', 'rentpilot' ),
					lengthText( lengthOf( ends[ same ] ) )
				);
			}
		} else if ( discount && discount.minutes > lengthOf( ends[ 0 ] ) ) {
			badge = sprintf(
				/* translators: %s: discount percentage. */
				__( '−%s%%', 'rentpilot' ),
				discount.percent
			);
		}
		return { position, end, price, badge, note, isBest };
	} );

	// Nudge to the next discount, in money when both prices are known.
	const length = index >= 0 ? lengthOf( ends[ index ] ) : 0;
	const nextDiscount = discounts.find(
		( item ) =>
			item.minutes > length &&
			ends.some( ( end ) => lengthOf( end ) >= item.minutes )
	);
	let nudge = null;
	if ( nextDiscount && index >= 0 ) {
		const target = ends.findIndex(
			( end ) => lengthOf( end ) >= nextDiscount.minutes
		);
		const extra = lengthText( lengthOf( ends[ target ] ) - length );
		const nowRow = rows.find( ( item ) => item.position === index );
		const thenRow = rows.find( ( item ) => item.position === target );
		const diff =
			nowRow && thenRow && nowRow.price && thenRow.price
				? thenRow.price.amount - nowRow.price.amount
				: null;
		let text;
		if ( null === diff ) {
			text = sprintf(
				/* translators: 1: extra rental length, such as "1 hour", 2: discount percentage. */
				__( 'Rent %1$s longer to get %2$s%% off.', 'rentpilot' ),
				extra,
				nextDiscount.percent
			);
		} else if ( diff > 0 ) {
			text = sprintf(
				/* translators: 1: extra rental length, such as "2 hours", 2: extra price, 3: discount percentage. */
				__(
					'+%1$s for <strong>%2$s more</strong>, %3$s%% off.',
					'rentpilot'
				),
				extra,
				money( diff ),
				nextDiscount.percent
			);
		} else if ( diff < 0 ) {
			text = sprintf(
				/* translators: 1: extra rental length, such as "1 hour", 2: saved amount, 3: discount percentage. */
				__(
					'+%1$s for <strong>%2$s less</strong>, %3$s%% off.',
					'rentpilot'
				),
				extra,
				money( -diff ),
				nextDiscount.percent
			);
		} else {
			text = sprintf(
				/* translators: 1: extra rental length, such as "1 hour", 2: discount percentage. */
				__(
					'+%1$s at <strong>no extra cost</strong>, %2$s%% off.',
					'rentpilot'
				),
				extra,
				nextDiscount.percent
			);
		}
		nudge = {
			text: createInterpolateElement( text, { strong: <strong /> } ),
			target,
			action: sprintf(
				/* translators: %s: rental length, such as "5 hours". */
				__( 'Choose %s', 'rentpilot' ),
				lengthText( lengthOf( ends[ target ] ) )
			),
		};
	}

	const selectId = `${ idPrefix }-return-time`;

	return (
		<div className="rentpilot-length">
			<p className="rentpilot-step__hint">
				{ __( 'Choose how long you need it.', 'rentpilot' ) }
			</p>
			{ cut && ! cut.closing && (
				<p className="rentpilot-length__free">
					{ sprintf(
						/* translators: %s: time the next booking starts. */
						__(
							'Free until %s, the next booking starts then.',
							'rentpilot'
						),
						fromMinutes( last )
					) }
				</p>
			) }

			<fieldset
				className="rentpilot-length__options"
				aria-busy={ loading ? 'true' : 'false' }
			>
				<legend className="screen-reader-text">
					{ __( 'Rental length', 'rentpilot' ) }
				</legend>
				{ rows.map( ( row ) => (
					<label
						key={ row.position }
						htmlFor={ `${ idPrefix }-length-${ row.position }` }
						className={
							'rentpilot-length__option' +
							( row.position === index ? ' is-checked' : '' ) +
							( row.isBest ? ' is-best' : '' )
						}
					>
						<input
							type="radio"
							id={ `${ idPrefix }-length-${ row.position }` }
							name={ `${ idPrefix }-length-choice` }
							checked={ row.position === index }
							onChange={ () => pick( row.position ) }
						/>
						<span className="rentpilot-length__what">
							<strong>
								{ lengthText( lengthOf( row.end ) ) }
							</strong>
							<span className="rentpilot-length__until">
								{ until( row.end ) }
								{ row.note ? ` · ${ row.note }` : '' }
							</span>
						</span>
						{ row.badge && (
							<span
								className={
									'rentpilot-length__badge' +
									( row.isBest ? ' is-best' : '' )
								}
							>
								{ row.badge }
							</span>
						) }
						<span className="rentpilot-length__price">
							{ row.price ? (
								<>
									<strong>
										{ money( row.price.amount ) }
									</strong>
									<span className="rentpilot-length__per">
										{ sprintf(
											/* translators: %s: price of one hour. */
											__( '%s / hour', 'rentpilot' ),
											money(
												row.price.amount /
													( lengthOf( row.end ) /
														60 ),
												true
											)
										) }
									</span>
								</>
							) : (
								<span className="rentpilot-length__per">
									{ loading ? '…' : '' }
								</span>
							) }
						</span>
					</label>
				) ) }
				{ cut && (
					<div className="rentpilot-length__option is-disabled">
						<span className="rentpilot-length__what">
							<strong>{ lengthText( maxMinutes ) }</strong>
							<span className="rentpilot-length__until">
								{ cut.closing
									? sprintf(
											/* translators: %s: closing time. */
											__(
												'past closing time (%s)',
												'rentpilot'
											),
											fromMinutes( closes )
										)
									: sprintf(
											/* translators: %s: time the next booking starts. */
											__( 'booked from %s', 'rentpilot' ),
											fromMinutes( last )
										) }
							</span>
						</span>
					</div>
				) }
			</fieldset>

			<p className="rentpilot-length__other">
				<label htmlFor={ selectId }>
					{ __( 'Or return at', 'rentpilot' ) }
				</label>
				<select
					id={ selectId }
					value={ index >= 0 ? String( index ) : '' }
					onChange={ ( event ) =>
						'' !== event.target.value &&
						pick( Number( event.target.value ) )
					}
				>
					{ index < 0 && (
						<option value="">
							{ __( 'Choose a return time', 'rentpilot' ) }
						</option>
					) }
					{ ends.map( ( end, position ) => (
						<option key={ end } value={ String( position ) }>
							{ sprintf(
								/* translators: 1: return time, such as "10:45" or "10:45, Wed, Dec 9", 2: rental length. */
								__( '%1$s · %2$s', 'rentpilot' ),
								offset
									? `${ fromMinutes( end ) }, ${ returnDay }`
									: fromMinutes( end ),
								lengthText( lengthOf( end ) )
							) }
						</option>
					) ) }
				</select>
			</p>

			{ nudge && (
				<div className="rentpilot-length__nudge">
					<svg
						className="rentpilot-length__nudge-icon"
						width="18"
						height="18"
						viewBox="0 0 24 24"
						fill="none"
						stroke="currentColor"
						strokeWidth="2"
						strokeLinecap="round"
						strokeLinejoin="round"
						aria-hidden="true"
						focusable="false"
					>
						<path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z" />
						<circle cx="7.5" cy="7.5" r="1.5" />
					</svg>
					<span className="rentpilot-length__nudge-text">
						{ nudge.text }
					</span>
					<button
						type="button"
						className="rentpilot-length__nudge-action"
						onClick={ () => pick( nudge.target ) }
					>
						{ nudge.action }
					</button>
				</div>
			) }
			{ laterDay }
		</div>
	);
}
