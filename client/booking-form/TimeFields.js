/**
 * Pickup and return time selects of hourly rentals.
 */
import { __ } from '@wordpress/i18n';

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
 * The two time selects.
 *
 * @param {Object}                  props             Props.
 * @param {string[]}                props.starts      Start times.
 * @param {number[]}                props.ends        End times in minutes.
 * @param {string}                  props.startTime   Chosen start.
 * @param {string}                  props.endTime     Chosen end (`H:i`, may be `24:00`).
 * @param {(value: string) => void} props.onStartTime Called with a start time.
 * @param {(value: string) => void} props.onEndTime   Called with an end time.
 * @param {boolean}                 props.loading     Whether slots are loading.
 * @param {string}                  props.idPrefix    Prefix of element IDs, unique per form.
 * @param {string}                  props.note        Note under the times, such as the minimum notice.
 * @return {Element} Selects.
 */
export default function TimeFields( {
	starts,
	ends,
	startTime,
	endTime,
	onStartTime,
	onEndTime,
	loading,
	idPrefix,
	note,
} ) {
	return (
		<div className="rentpilot-times">
			<p className="rentpilot-times__field">
				<label htmlFor={ `${ idPrefix }-start-time` }>
					{ __( 'Pickup time', 'rentpilot' ) }
				</label>
				<select
					id={ `${ idPrefix }-start-time` }
					aria-describedby={
						note ? `${ idPrefix }-time-note` : undefined
					}
					value={ startTime }
					disabled={ loading || ! starts.length }
					onChange={ ( event ) => onStartTime( event.target.value ) }
				>
					<option value="">
						{ starts.length || loading
							? __( 'Choose a time', 'rentpilot' )
							: __( 'No free time on this day', 'rentpilot' ) }
					</option>
					{ starts.map( ( time ) => (
						<option key={ time } value={ time }>
							{ time }
						</option>
					) ) }
				</select>
			</p>
			<p className="rentpilot-times__field">
				<label htmlFor={ `${ idPrefix }-end-time` }>
					{ __( 'Return time', 'rentpilot' ) }
				</label>
				<select
					id={ `${ idPrefix }-end-time` }
					value={ endTime }
					disabled={ loading || ! startTime || ! ends.length }
					onChange={ ( event ) => onEndTime( event.target.value ) }
				>
					<option value="">
						{ __( 'Choose a time', 'rentpilot' ) }
					</option>
					{ ends.map( ( minutes ) => (
						<option
							key={ minutes }
							value={ fromMinutes( minutes ) }
						>
							{ fromMinutes( minutes ) }
						</option>
					) ) }
				</select>
			</p>
			{ note && (
				<p
					className="rentpilot-times__note"
					id={ `${ idPrefix }-time-note` }
				>
					{ note }
				</p>
			) }
		</div>
	);
}
