/**
 * Pickup time and rental length pickers of hourly rentals.
 *
 * Why custom (rule W15): no core component offers a grid of time slots that shows which are
 * taken, or a length stepper over the valid return times. Both are plain buttons.
 */
import { createInterpolateElement, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { daysBetween, toMinutes } from './dates';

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
 * Start of the first slot on the pickup day, from the pickup time on, with fewer free items
 * than wanted: when the next booking takes them. Null when none is taken that day.
 *
 * @param {Object} day       Slots response of the pickup day.
 * @param {string} startTime Pickup time.
 * @param {number} qty       Quantity.
 * @return {?number} Minutes after midnight, or null.
 */
export function nextTaken( day, startTime, qty ) {
	if ( ! day || ! startTime ) {
		return null;
	}
	const from = toMinutes( startTime );
	const taken = day.slots.find(
		( slot ) => toMinutes( slot.time ) >= from && slot.free < qty
	);
	return taken ? toMinutes( taken.time ) : null;
}

/**
 * Return times that can be picked, as minutes after midnight of the return day.
 *
 * On the pickup day only times that leave the product's buffer free before the next taken
 * slot are offered, as the server checks the period up to its end plus the buffer. On a
 * later day every time within opening hours is offered; the quote then checks the whole
 * period.
 *
 * @param {Object} options               Options.
 * @param {Object} options.startDay      Slots response of the pickup day.
 * @param {Object} options.endDay        Slots response of the return day.
 * @param {string} options.start         Pickup date.
 * @param {string} options.end           Return date.
 * @param {string} options.startTime     Pickup time.
 * @param {number} options.qty           Quantity.
 * @param {number} options.minMinutes    Shortest rental.
 * @param {number} options.maxMinutes    Longest rental.
 * @param {number} options.bufferMinutes Preparation time after each rental.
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
	bufferMinutes = 0,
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
		const taken = nextTaken( startDay, startTime, qty );
		return startDay.slots
			.map( ( slot ) => toMinutes( slot.time ) )
			.filter( ( slotStart ) => slotStart >= from )
			.map( ( slotStart ) => slotStart + startDay.step )
			.filter(
				( minutes ) =>
					null === taken || minutes + bufferMinutes <= taken
			)
			.filter( fits );
	}

	const times = endDay.slots.map( ( slot ) => toMinutes( slot.time ) );
	times.push( toMinutes( endDay.closes ) );
	return [ ...new Set( times ) ].filter( fits );
}

/**
 * Minutes in one price unit; a month counts 30 days, as the price engine does.
 */
export const UNIT_MINUTES = { hour: 60, day: 1440, week: 10080, month: 43200 };

/**
 * A rental length as text, such as "5 hours", "1 hour 30 minutes", "3 days" or "2 months".
 *
 * @param {number} minutes Length in minutes.
 * @param {string} unit    Price unit: "hour" counts hours and minutes, "day" whole days,
 *                         "week" and "month" whole weeks or months, else days.
 * @return {string} Text.
 */
export function lengthText( minutes, unit = 'hour' ) {
	if ( 'week' === unit && 0 === minutes % UNIT_MINUTES.week ) {
		const count = minutes / UNIT_MINUTES.week;
		return sprintf(
			/* translators: %d: number of weeks. */
			_n( '%d week', '%d weeks', count, 'rentpilot' ),
			count
		);
	}
	if ( 'month' === unit && 0 === minutes % UNIT_MINUTES.month ) {
		const count = minutes / UNIT_MINUTES.month;
		return sprintf(
			/* translators: %d: number of months. */
			_n( '%d month', '%d months', count, 'rentpilot' ),
			count
		);
	}
	if ( 'hour' !== unit ) {
		const count = Math.round( minutes / 1440 );
		/* translators: %d: number of days. */
		return sprintf( _n( '%d day', '%d days', count, 'rentpilot' ), count );
	}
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
 * What was picked in a step and a "Confirm" button that moves on to the next step, such as
 * "Pickup at 06:30" in the pickup time step.
 *
 * @param {Object}     props           Props.
 * @param {() => void} props.onConfirm Moves on to the next step.
 * @param {Element}    props.children  What was picked.
 * @return {Element} Bar.
 */
export function ConfirmBar( { onConfirm, children } ) {
	return (
		<div className="rentpilot-picked">
			<span>{ children }</span>
			<button
				type="button"
				className="button rentpilot-confirm"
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
	);
}

/**
 * Pickup time. Whole-hour slots are plain time buttons. Finer slots use an hour : minute
 * picker: a grid of hours and a minute row (":00 :15 :30 :45") that is always shown, so a whole
 * hour takes one click and "04:30" is ":30" then "04" (or "04", then "Change" and ":30").
 * Taken times stay visible but crossed out.
 *
 * @param {Object}                      props           Props.
 * @param {Object[]}                    props.slots     Slots of the pickup day: { time, can_start }.
 * @param {string}                      props.value     Chosen time.
 * @param {(value: string) => void}     props.onChange  Called with a time.
 * @param {boolean}                     props.loading   Whether slots are loading.
 * @param {string}                      props.note      Note under the times, such as the minimum notice.
 * @param {string}                      props.idPrefix  Prefix of element IDs, unique per form.
 * @param {() => void}                  props.onConfirm Moves on to the rental length.
 * @param {(minutes: number) => string} props.timeText  Formats a time in the site's time format.
 * @param {(minutes: number) => string} props.hourText  Formats a whole hour on the site's clock.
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
	timeText = ( minutes ) => String( minutes ),
	hourText = ( minutes ) => String( minutes / 60 ).padStart( 2, '0' ),
} ) {
	const show = ( time ) => timeText( toMinutes( time ) );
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
								label={ hourText( Number( hour ) * 60 ) }
								time={
									minute
										? show( `${ hour }:${ minute }` )
										: hourText( Number( hour ) * 60 )
								}
								free={ hourFree( hour ) }
								pressed={ hour === valueHour }
								onPick={ () => pickHour( hour ) }
							/>
						) )
					: slots.map( ( slot ) => (
							<SlotButton
								key={ slot.time }
								label={ show( slot.time ) }
								time={ show( slot.time ) }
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
										? show( `${ valueHour }:${ item }` )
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
				<ConfirmBar onConfirm={ onConfirm }>
					{ createInterpolateElement(
						sprintf(
							/* translators: %s: pickup time, such as "06:30". */
							__( 'Pickup at <strong>%s</strong>', 'rentpilot' ),
							show( value )
						),
						{ strong: <strong /> }
					) }
				</ConfirmBar>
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
 * @param {boolean}                 options.longest   Whether to list the longest length; false when it is only where the list was cut.
 * @return {number[]} Positions, shortest first.
 */
export function keyPositions( {
	ends,
	lengthOf,
	discounts,
	package: pack,
	longest = true,
} ) {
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
	if ( longest ) {
		positions.push( ends.length - 1 );
	}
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
 * Rental length: the key lengths with their real price, plus a select with every other length.
 * Used by hourly rentals (return times) and daily rentals (return days) alike: the caller turns
 * its return points into lengths and texts.
 *
 * @param {Object}                                        props                 Props.
 * @param {number[]}                                      props.lengths         Length in minutes of each return point, ascending.
 * @param {number}                                        props.index           Chosen return point; -1 when none.
 * @param {(position: number) => void}                    props.onPick          Called with a return point.
 * @param {(position: number) => string}                  props.until           Return text of a point, such as "until 16:30".
 * @param {(position: number) => string}                  props.optionText      Text of a point in the select.
 * @param {string}                                        props.unit            Price unit: "hour", "day", "week" or "month".
 * @param {?Object}                                       props.cut             Why the longest rental does not fit: { length, reason, free }; null when it does.
 * @param {string}                                        props.selectLabel     Label of the select, such as "Or return at".
 * @param {string}                                        props.emptyText       Shown when no length fits.
 * @param {Object[]}                                      props.discounts       Discounts: { minutes, percent }; only where they start counts.
 * @param {number[]}                                      props.positions       Key return points.
 * @param {(Object|null)[]}                               props.priced          Price of each key point: { amount, bookable, discount, billed }, or null.
 * @param {boolean}                                       props.loading         Whether prices are loading.
 * @param {number}                                        props.best            Smart default point.
 * @param {?number}                                       props.current         Price of the chosen length from the quote, or null.
 * @param {?number}                                       props.currentDiscount Discount of the chosen length from the quote, or null.
 * @param {(value: number) => string}                     props.percent         Formats a percentage number for the store's locale.
 * @param {(amount: number, precise?: boolean) => string} props.money           Formats an amount; `precise` keeps decimals.
 * @param {?(() => void)}                                 props.onLaterDay      Lets the customer pick a later return day; null when not allowed.
 * @param {string}                                        props.error           Why more return points could not be loaded; empty when none.
 * @param {?(() => void)}                                 props.onRetry         Loads them again.
 * @param {boolean}                                       props.loadingMore     Whether more return points are loading.
 * @param {string}                                        props.notice          Why the chosen length was cleared; empty when it was not.
 * @param {string}                                        props.idPrefix        Prefix of element IDs, unique per form.
 * @return {Element} Picker.
 */
export function LengthPicker( {
	lengths,
	index,
	onPick,
	until,
	optionText,
	unit,
	cut,
	selectLabel,
	emptyText,
	discounts,
	positions,
	priced,
	loading,
	best,
	current,
	currentDiscount,
	percent,
	money,
	onLaterDay,
	error = '',
	onRetry = null,
	loadingMore = false,
	notice = '',
	idPrefix,
} ) {
	const text = ( minutes ) => lengthText( minutes, unit );
	const laterDay = onLaterDay && (
		<button
			type="button"
			className="rentpilot-length__later"
			onClick={ onLaterDay }
		>
			{ __( 'Return on a later day', 'rentpilot' ) }
		</button>
	);

	const loadError = error && (
		<div className="woocommerce-error rentpilot-length__error" role="alert">
			{ error }{ ' ' }
			{ onRetry && (
				<button
					type="button"
					className="rentpilot-length__retry"
					onClick={ onRetry }
				>
					{ __( 'Try again', 'rentpilot' ) }
				</button>
			) }
		</div>
	);

	if ( ! lengths.length ) {
		return (
			<div className="rentpilot-length">
				{ loadError || (
					<p className="rentpilot-times__note">
						{ notice || emptyText }
					</p>
				) }
				{ laterDay }
			</div>
		);
	}

	const rows = positions.map( ( position, row ) => {
		const price = priced[ row ];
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
					text( lengths[ same ] )
				);
			}
		} else if ( price && price.discount > 0 ) {
			// The discount the server applied to this length; none when a weekly or monthly
			// price was cheaper.
			badge = sprintf(
				/* translators: %s: discount percentage. */
				__( '−%s%%', 'rentpilot' ),
				percent( price.discount )
			);
		}
		return { position, price, badge, note, isBest };
	} );

	// Nudge to the next discount, only when the server's price for that length really has a
	// bigger discount than the chosen one.
	const length = index >= 0 ? lengths[ index ] : 0;
	const nowRow = rows.find( ( item ) => item.position === index );
	// A length picked in the select has no key price: use the quote's.
	const nowAmount = nowRow && nowRow.price ? nowRow.price.amount : current;
	const nowDiscount =
		nowRow && nowRow.price ? nowRow.price.discount : currentDiscount;
	const rowAt = ( position ) =>
		rows.find( ( item ) => item.position === position );
	let nudge = null;
	const target =
		index >= 0 && null !== nowDiscount && undefined !== nowDiscount
			? discounts
					.filter( ( item ) => item.minutes > length )
					.map( ( item ) =>
						lengths.findIndex(
							( minutes ) => minutes >= item.minutes
						)
					)
					.find( ( position ) => {
						const row = rowAt( position );
						return (
							position > index &&
							!! row &&
							!! row.price &&
							row.price.discount > nowDiscount
						);
					} )
			: undefined;
	if ( undefined !== target ) {
		const thenRow = rowAt( target );
		const extra = text( lengths[ target ] - length );
		const off = percent( thenRow.price.discount );
		const diff =
			null !== nowAmount && undefined !== nowAmount
				? thenRow.price.amount - nowAmount
				: null;
		let message;
		if ( null === diff ) {
			message = sprintf(
				/* translators: 1: extra rental length, such as "1 hour", 2: discount percentage. */
				__( 'Rent %1$s longer to get %2$s%% off.', 'rentpilot' ),
				extra,
				off
			);
		} else if ( diff > 0 ) {
			message = sprintf(
				/* translators: 1: extra rental length, such as "2 hours", 2: extra price, 3: discount percentage. */
				__(
					'+%1$s for <strong>%2$s more</strong>, %3$s%% off.',
					'rentpilot'
				),
				extra,
				money( diff ),
				off
			);
		} else if ( diff < 0 ) {
			message = sprintf(
				/* translators: 1: extra rental length, such as "1 hour", 2: saved amount, 3: discount percentage. */
				__(
					'+%1$s for <strong>%2$s less</strong>, %3$s%% off.',
					'rentpilot'
				),
				extra,
				money( -diff ),
				off
			);
		} else {
			message = sprintf(
				/* translators: 1: extra rental length, such as "1 hour", 2: discount percentage. */
				__(
					'+%1$s at <strong>no extra cost</strong>, %2$s%% off.',
					'rentpilot'
				),
				extra,
				off
			);
		}
		nudge = {
			text: createInterpolateElement( message, { strong: <strong /> } ),
			target,
			action: sprintf(
				/* translators: %s: rental length, such as "5 hours". */
				__( 'Choose %s', 'rentpilot' ),
				text( lengths[ target ] )
			),
		};
	}

	// Price per price unit; weeks and months add the price per day, to compare at a glance. When
	// the server charges other units than the length suggests (a month instead of 4 weeks and 2
	// days), say what it is billed as.
	const perUnit = ( price, minutes ) => {
		const amount = price.amount;
		if ( 'hour' === unit ) {
			return sprintf(
				/* translators: %s: price of one hour. */
				__( '%s / hour', 'rentpilot' ),
				money( amount / ( minutes / 60 ), true )
			);
		}
		const perDay = money( amount / ( minutes / 1440 ), true );
		const billed =
			price.billed && price.billed.units ? price.billed.units : [];
		const size = UNIT_MINUTES[ unit ];
		const exact =
			1 === billed.length &&
			billed[ 0 ].unit === unit &&
			billed[ 0 ].count * size === minutes;
		if ( billed.length && ! exact && price.billed.label ) {
			return sprintf(
				/* translators: 1: billed length, such as "1 month and 1 week", 2: price of one day. */
				__( 'billed as %1$s · %2$s / day', 'rentpilot' ),
				price.billed.label,
				perDay
			);
		}
		if ( ! exact || ( 'week' !== unit && 'month' !== unit ) ) {
			/* translators: %s: price of one day. */
			return sprintf( __( '%s / day', 'rentpilot' ), perDay );
		}
		const each = money( amount / billed[ 0 ].count, true );
		return 'week' === unit
			? sprintf(
					/* translators: 1: price of one week, 2: price of one day. */
					__( '%1$s / week · %2$s / day', 'rentpilot' ),
					each,
					perDay
				)
			: sprintf(
					/* translators: 1: price of one month, 2: price of one day. */
					__( '%1$s / month · %2$s / day', 'rentpilot' ),
					each,
					perDay
				);
	};

	const selectId = `${ idPrefix }-return-time`;

	return (
		<div className="rentpilot-length">
			<p className="rentpilot-step__hint">
				{ __( 'Choose how long you need it.', 'rentpilot' ) }
			</p>
			{ cut && cut.free && (
				<p className="rentpilot-length__free">{ cut.free }</p>
			) }
			{ loadError }
			{ notice && <p className="rentpilot-times__note">{ notice }</p> }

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
							onChange={ () => onPick( row.position ) }
						/>
						<span className="rentpilot-length__what">
							<strong>{ text( lengths[ row.position ] ) }</strong>
							<span className="rentpilot-length__until">
								{ until( row.position ) }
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
										{ perUnit(
											row.price,
											lengths[ row.position ]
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
				{ cut && cut.length > 0 && (
					<div className="rentpilot-length__option is-disabled">
						<span className="rentpilot-length__what">
							<strong>{ text( cut.length ) }</strong>
							<span className="rentpilot-length__until">
								{ cut.reason }
							</span>
						</span>
					</div>
				) }
			</fieldset>

			<p className="rentpilot-length__other">
				<label htmlFor={ selectId }>{ selectLabel }</label>
				<select
					id={ selectId }
					value={ index >= 0 ? String( index ) : '' }
					onChange={ ( event ) =>
						'' !== event.target.value &&
						onPick( Number( event.target.value ) )
					}
				>
					{ index < 0 && (
						<option value="">
							{ __( 'Choose a rental length', 'rentpilot' ) }
						</option>
					) }
					{ lengths.map( ( item, position ) => (
						<option key={ position } value={ String( position ) }>
							{ sprintf(
								/* translators: 1: return time or day, such as "10:45" or "Tue, Dec 29", 2: rental length. */
								__( '%1$s · %2$s', 'rentpilot' ),
								optionText( position ),
								text( item )
							) }
						</option>
					) ) }
					{ loadingMore && (
						<option value="" disabled>
							{ __( 'Loading later return days…', 'rentpilot' ) }
						</option>
					) }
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
						onClick={ () => onPick( nudge.target ) }
					>
						{ nudge.action }
					</button>
				</div>
			) }
			{ laterDay }
		</div>
	);
}
