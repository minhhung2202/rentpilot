/**
 * Month calendar following the WAI-ARIA date grid pattern.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import {
	addDays,
	addMonths,
	eachDay,
	formatter,
	monthEnd,
	monthStart,
	parse,
	shiftMonth,
	weekday,
} from './dates';

/**
 * Text read out for each day status.
 *
 * @return {Object<string, string>} Labels.
 */
const statusLabels = () => ( {
	available: __( 'available', 'rentpilot' ),
	partial: __( 'partly booked', 'rentpilot' ),
	booked: __( 'fully booked', 'rentpilot' ),
	closed: __( 'closed', 'rentpilot' ),
	past: __( 'not available', 'rentpilot' ),
	beyond: __( 'return only', 'rentpilot' ),
} );

/**
 * Calendar of one month.
 *
 * @param {Object}                    props               Props.
 * @param {string}                    props.month         First day of the month shown.
 * @param {string}                    props.minMonth      Earliest month that can be shown.
 * @param {string}                    props.today         Today in the store timezone.
 * @param {Object}                    props.days          Day data keyed by date: { status, free }.
 * @param {string}                    props.locale        Locale for names.
 * @param {number}                    props.startOfWeek   First weekday, 0 (Sunday) to 6.
 * @param {string}                    props.start         Pickup date.
 * @param {string}                    props.end           Return date.
 * @param {(date: string) => boolean} props.isSelectable  Whether a date can be clicked now.
 * @param {(date: string) => boolean} props.canReturn     Whether a date can be the return date now.
 * @param {(date: string) => string}  props.noteFor       Why a free date cannot be the return date, or ''.
 * @param {(value: string) => void}   props.onSelect      Called with the clicked date.
 * @param {(value: string) => void}   props.onMonthChange Called with the first day of another month.
 * @param {boolean}                   props.loading       Whether the month is loading.
 * @param {string}                    props.idPrefix      Prefix of element IDs, unique per form.
 * @return {Element} Calendar.
 */
export default function Calendar( {
	month,
	minMonth,
	today,
	days,
	locale,
	startOfWeek,
	start,
	end,
	isSelectable,
	canReturn,
	noteFor,
	onSelect,
	onMonthChange,
	loading,
	idPrefix,
} ) {
	const [ focused, setFocused ] = useState( start || null );
	const [ hovered, setHovered ] = useState( null );
	const gridRef = useRef();
	const keyboard = useRef( false );
	const labels = statusLabels();

	const names = useMemo(
		() => ( {
			month: formatter( locale, { month: 'long', year: 'numeric' } ),
			weekday: formatter( locale, { weekday: 'short' } ),
			weekdayLong: formatter( locale, { weekday: 'long' } ),
			full: formatter( locale, {
				weekday: 'long',
				day: 'numeric',
				month: 'long',
				year: 'numeric',
			} ),
		} ),
		[ locale ]
	);

	// Keep the focusable day inside the month shown. With none picked there yet, the grid is
	// entered on the selected day, else today, else the first day that can be picked, so
	// keyboard users never start on a past or disabled day.
	const inMonth = ( date ) =>
		!! date && date.slice( 0, 7 ) === month.slice( 0, 7 );
	const entryDay = () => {
		if ( inMonth( start ) ) {
			return start;
		}
		if ( inMonth( today ) && isSelectable( today ) ) {
			return today;
		}
		const first = eachDay( month, monthEnd( month ) ).find( isSelectable );
		if ( first ) {
			return first;
		}
		return inMonth( today ) ? today : month;
	};
	const activeDay = inMonth( focused ) ? focused : entryDay();

	useEffect( () => {
		if ( keyboard.current && gridRef.current ) {
			const button = gridRef.current.querySelector(
				`[data-date="${ activeDay }"]`
			);
			if ( button ) {
				button.focus();
			}
		}
	}, [ activeDay, month ] );

	const first = month;
	const last = monthEnd( month );
	const offset = ( weekday( first ) - startOfWeek + 7 ) % 7;
	const cells = [
		...Array( offset ).fill( null ),
		...eachDay( first, last ),
	];
	while ( cells.length % 7 ) {
		cells.push( null );
	}
	const weeks = [];
	for ( let i = 0; i < cells.length; i += 7 ) {
		weeks.push( cells.slice( i, i + 7 ) );
	}

	const weekdays = Array.from( { length: 7 }, ( unused, index ) => {
		// 2023-01-01 was a Sunday.
		const date = parse(
			addDays( '2023-01-01', ( startOfWeek + index ) % 7 )
		);
		return {
			short: names.weekday.format( date ),
			long: names.weekdayLong.format( date ),
		};
	} );

	// Preview the range only up to a day that can really be the return day.
	const rangeEnd =
		end ||
		( start && hovered && hovered > start && canReturn( hovered )
			? hovered
			: null );

	const moveFocus = ( date ) => {
		keyboard.current = true;
		setFocused( date );
		if ( date.slice( 0, 7 ) !== month.slice( 0, 7 ) ) {
			const target = monthStart( date );
			if ( target >= minMonth ) {
				onMonthChange( target );
			} else {
				setFocused( activeDay );
			}
		}
	};

	const onKeyDown = ( event ) => {
		const moves = {
			ArrowLeft: () => addDays( activeDay, -1 ),
			ArrowRight: () => addDays( activeDay, 1 ),
			ArrowUp: () => addDays( activeDay, -7 ),
			ArrowDown: () => addDays( activeDay, 7 ),
			Home: () =>
				addDays(
					activeDay,
					-( ( weekday( activeDay ) - startOfWeek + 7 ) % 7 )
				),
			End: () =>
				addDays(
					activeDay,
					6 - ( ( weekday( activeDay ) - startOfWeek + 7 ) % 7 )
				),
			PageUp: () => shiftMonth( activeDay, -1 ),
			PageDown: () => shiftMonth( activeDay, 1 ),
		};
		if ( moves[ event.key ] ) {
			event.preventDefault();
			moveFocus( moves[ event.key ]() );
		}
	};

	const dayClasses = ( date, info, selectable ) => {
		const classes = [
			'rentpilot-calendar__day',
			`is-${ info.status || 'loading' }`,
		];
		if ( ! selectable ) {
			classes.push( 'is-disabled' );
		}
		if ( date === today ) {
			classes.push( 'is-today' );
		}
		if ( date === start ) {
			classes.push( 'is-start' );
		}
		if ( date === end ) {
			classes.push( 'is-end' );
		}
		if ( start && rangeEnd && date > start && date < rangeEnd ) {
			classes.push( 'is-in-range' );
		}
		if ( ! end && date === rangeEnd ) {
			classes.push( 'is-preview-end' );
		}
		return classes.join( ' ' );
	};

	return (
		<div className="rentpilot-calendar">
			<div className="rentpilot-calendar__header">
				<button
					type="button"
					className="rentpilot-calendar__nav"
					onClick={ () => onMonthChange( addMonths( month, -1 ) ) }
					disabled={ month <= minMonth }
					aria-label={ __( 'Previous month', 'rentpilot' ) }
				>
					<span aria-hidden="true">‹</span>
				</button>
				<h4
					className="rentpilot-calendar__title"
					id={ `${ idPrefix }-month` }
					aria-live="polite"
				>
					{ names.month.format( parse( month ) ) }
				</h4>
				<button
					type="button"
					className="rentpilot-calendar__nav"
					onClick={ () => onMonthChange( addMonths( month, 1 ) ) }
					aria-label={ __( 'Next month', 'rentpilot' ) }
				>
					<span aria-hidden="true">›</span>
				</button>
			</div>
			<table
				className="rentpilot-calendar__grid"
				role="grid"
				aria-labelledby={ `${ idPrefix }-month` }
				aria-busy={ loading ? 'true' : 'false' }
				ref={ gridRef }
				onKeyDown={ onKeyDown }
			>
				<thead>
					<tr>
						{ weekdays.map( ( day ) => (
							<th key={ day.long } scope="col" abbr={ day.long }>
								{ day.short }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ weeks.map( ( week, row ) => (
						<tr key={ row }>
							{ week.map( ( date, col ) => {
								if ( ! date ) {
									return <td key={ col } />;
								}
								const info = days[ date ] || {};
								const selectable =
									! loading && isSelectable( date );
								const status = labels[ info.status ] || '';
								const note = noteFor( date );
								return (
									<td
										key={ date }
										role="gridcell"
										aria-selected={
											date === start || date === end
												? 'true'
												: undefined
										}
									>
										<button
											type="button"
											data-date={ date }
											className={ dayClasses(
												date,
												info,
												selectable
											) }
											tabIndex={
												date === activeDay ? 0 : -1
											}
											aria-disabled={
												selectable ? undefined : 'true'
											}
											aria-label={
												names.full.format(
													parse( date )
												) +
												( status
													? ', ' + status
													: '' ) +
												( note ? ', ' + note : '' )
											}
											title={ note || undefined }
											onClick={ () => {
												keyboard.current = false;
												setFocused( date );
												if ( selectable ) {
													onSelect( date );
												}
											} }
											onMouseEnter={ () =>
												setHovered( date )
											}
											onFocus={ () => setHovered( date ) }
										>
											{ Number( date.slice( 8 ) ) }
										</button>
									</td>
								);
							} ) }
						</tr>
					) ) }
				</tbody>
			</table>
			<ul className="rentpilot-calendar__legend">
				<li className="is-available">
					{ __( 'Available', 'rentpilot' ) }
				</li>
				<li className="is-partial">
					{ __( 'Partly booked', 'rentpilot' ) }
				</li>
				<li className="is-booked">
					{ __( 'Fully booked', 'rentpilot' ) }
				</li>
				<li className="is-closed">{ __( 'Closed', 'rentpilot' ) }</li>
				<li className="is-today">{ __( 'Today', 'rentpilot' ) }</li>
			</ul>
		</div>
	);
}
