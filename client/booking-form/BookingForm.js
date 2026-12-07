/**
 * Rental booking form: pickup and return dates (and times), quantity and price.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import Calendar from './Calendar';
import Summary from './Summary';
import TimeFields, { endTimes, startTimes } from './TimeFields';
import { fetchAvailability, fetchQuote, fetchSlots } from './api';
import {
	addDays,
	daysBetween,
	eachDay,
	formatter,
	monthEnd,
	monthStart,
	parse,
	toMinutes,
} from './dates';

/**
 * Day statuses a rental can start on.
 */
const PICKUP_STATUSES = [ 'available', 'partial' ];

/**
 * Day statuses a rental can never end on.
 */
const NO_RETURN_STATUSES = [ 'past', 'closed' ];

/**
 * Message of a failed request.
 *
 * @param {Object} error Error from apiFetch.
 * @return {string} Message.
 */
const errorMessage = ( error ) =>
	( error && error.message ) ||
	__( 'Something went wrong. Please try again.', 'rentpilot' );

/**
 * The booking form.
 *
 * @param {Object}          props        Props.
 * @param {Object}          props.config Settings from the server.
 * @param {HTMLFormElement} props.form   Form around the app.
 * @return {Element} Form.
 */
export default function BookingForm( { config, form } ) {
	const hourly = 'time' === config.mode;
	const idPrefix = `rentpilot-${ config.productId }`;
	const minMonth = monthStart( config.today );
	const dayText = useMemo(
		() =>
			formatter( config.locale, {
				day: 'numeric',
				month: 'short',
			} ),
		[ config.locale ]
	);
	const dateText = useMemo(
		() =>
			formatter( config.locale, {
				day: 'numeric',
				month: 'short',
				year: 'numeric',
			} ),
		[ config.locale ]
	);

	const [ month, setMonth ] = useState( minMonth );
	const [ days, setDays ] = useState( {} );
	const [ loadingMonth, setLoadingMonth ] = useState( false );
	const [ availabilityError, setAvailabilityError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	const loadedMonths = useRef( new Set() );

	const [ start, setStart ] = useState( null );
	const [ end, setEnd ] = useState( null );
	const [ startTime, setStartTime ] = useState( '' );
	const [ endTime, setEndTime ] = useState( '' );
	const [ qty, setQty ] = useState( 1 );
	const [ message, setMessage ] = useState( '' );

	const [ slots, setSlots ] = useState( {} );
	const [ loadingSlots, setLoadingSlots ] = useState( false );

	const [ quote, setQuote ] = useState( null );
	const [ loadingQuote, setLoadingQuote ] = useState( false );
	const [ quoteError, setQuoteError ] = useState( '' );

	// Availability of the month shown, fetched once per month.
	useEffect( () => {
		if ( loadedMonths.current.has( month ) ) {
			return undefined;
		}
		let active = true;
		setLoadingMonth( true );
		fetchAvailability( config.productId, month, monthEnd( month ) )
			.then( ( response ) => {
				loadedMonths.current.add( month );
				setDays( ( previous ) => ( {
					...previous,
					...response.days,
				} ) );
				if ( active ) {
					setAvailabilityError( '' );
				}
			} )
			.catch(
				( error ) =>
					active && setAvailabilityError( errorMessage( error ) )
			)
			.finally( () => active && setLoadingMonth( false ) );
		return () => {
			active = false;
		};
	}, [ month, reload, config.productId ] );

	// Reload the calendar days once per requested period. Time slots are kept, so the chosen
	// times and the server's message stay on screen; the quote stays the final check.
	const refreshedFor = useRef( '' );
	const refreshAvailability = ( key ) => {
		if ( refreshedFor.current === key ) {
			return;
		}
		refreshedFor.current = key;
		loadedMonths.current.clear();
		setReload( ( value ) => value + 1 );
	};

	// Time slots of the pickup and return days of hourly rentals.
	useEffect( () => {
		if ( ! hourly || ! start || ! end ) {
			return undefined;
		}
		const missing = [ ...new Set( [ start, end ] ) ].filter(
			( date ) => ! slots[ date ]
		);
		if ( ! missing.length ) {
			return undefined;
		}
		let active = true;
		setLoadingSlots( true );
		Promise.all(
			missing.map( ( date ) => fetchSlots( config.productId, date ) )
		)
			.then( ( responses ) => {
				if ( ! active ) {
					return;
				}
				setLoadingSlots( false );
				setSlots( ( previous ) => {
					const next = { ...previous };
					responses.forEach(
						( response ) => ( next[ response.date ] = response )
					);
					return next;
				} );
			} )
			.catch( ( error ) => {
				if ( active ) {
					setLoadingSlots( false );
					setQuoteError( errorMessage( error ) );
				}
			} );
		return () => {
			active = false;
		};
	}, [ hourly, start, end, slots, config.productId ] );

	const canPickup = ( date ) => {
		const info = days[ date ];
		return (
			!! info &&
			PICKUP_STATUSES.includes( info.status ) &&
			( hourly || info.free >= qty )
		);
	};

	const isValidReturn = ( date ) => {
		const info = days[ date ];
		if (
			! start ||
			date < start ||
			! info ||
			NO_RETURN_STATUSES.includes( info.status )
		) {
			return false;
		}

		const length =
			( daysBetween( start, date ) + ( hourly ? 0 : 1 ) ) * 1440;
		if ( ! hourly && length < config.minMinutes ) {
			return false;
		}
		if ( config.maxMinutes && length > config.maxMinutes ) {
			return false;
		}

		// Daily: every day needs enough free items. Hourly: the full days in between do.
		const range = hourly
			? eachDay( addDays( start, 1 ), addDays( date, -1 ) )
			: eachDay( start, date );
		return range.every(
			( day ) => ! days[ day ] || days[ day ].free >= qty
		);
	};

	const isSelectable = ( date ) => {
		// Hourly rentals keep a return day after the first click, so later days stay clickable as return days.
		const choosingReturn = start && ( hourly || ! end );
		return choosingReturn
			? isValidReturn( date ) || canPickup( date )
			: canPickup( date );
	};

	const clearTimes = () => {
		setStartTime( '' );
		setEndTime( '' );
	};

	const rangeText = ( from, to ) =>
		sprintf(
			/* translators: 1: pickup date, 2: return date. */
			__( 'Rental from %1$s to %2$s.', 'rentpilot' ),
			dateText.format( parse( from ) ),
			dateText.format( parse( to ) )
		);

	// Hourly rentals: one click picks the day and shows the time fields at once; clicking a
	// later day makes it the return day, keeping the pickup time.
	const onSelectHourly = ( date ) => {
		if ( start && date !== end && date >= start && isValidReturn( date ) ) {
			setEnd( date );
			setEndTime( '' );
			setMessage(
				date === start
					? __( 'Choose the pickup and return times.', 'rentpilot' )
					: rangeText( start, date ) +
							' ' +
							__(
								'Choose the pickup and return times.',
								'rentpilot'
							)
			);
			return;
		}
		setStart( date );
		setEnd( date );
		clearTimes();
		// Only mention a later return day when the maximum length allows one.
		setMessage(
			config.maxMinutes >= 1440
				? __(
						'Choose the pickup and return times. To return on a later day, click that day.',
						'rentpilot'
					)
				: __( 'Choose the pickup and return times.', 'rentpilot' )
		);
	};

	/**
	 * What to do after a pickup day is chosen: the return days allowed by the length limits,
	 * so customers know why other days cannot be chosen.
	 *
	 * @param {string} date Pickup date.
	 * @return {string} Message.
	 */
	const returnPrompt = ( date ) => {
		const first = dayText.format(
			parse( addDays( date, Math.max( 1, config.minDays ) - 1 ) )
		);
		if ( config.maxDays ) {
			return sprintf(
				/* translators: 1: earliest return date, 2: latest return date. */
				__(
					'Now choose your return date, between %1$s and %2$s.',
					'rentpilot'
				),
				first,
				dayText.format( parse( addDays( date, config.maxDays - 1 ) ) )
			);
		}
		if ( config.minDays > 1 ) {
			return sprintf(
				/* translators: %s: earliest return date. */
				__( 'Now choose your return date, from %s.', 'rentpilot' ),
				first
			);
		}
		return __( 'Now choose your return date.', 'rentpilot' );
	};

	/**
	 * Why a day cannot be the return day although it is free: the rental would be too long or
	 * too short. Shown on the day (tooltip and screen readers); empty otherwise.
	 *
	 * @param {string} date Date.
	 * @return {string} Note.
	 */
	const lengthNote = ( date ) => {
		const choosingReturn = start && ( hourly || ! end );
		const info = days[ date ];
		if (
			! choosingReturn ||
			date <= start ||
			! info ||
			NO_RETURN_STATUSES.includes( info.status )
		) {
			return '';
		}
		const length =
			( daysBetween( start, date ) + ( hourly ? 0 : 1 ) ) * 1440;
		if ( config.maxLabel && length > config.maxMinutes ) {
			return sprintf(
				/* translators: %s: longest rental, such as "7 days". */
				__( 'too long (max %s)', 'rentpilot' ),
				config.maxLabel
			);
		}
		if ( ! hourly && config.minLabel && length < config.minMinutes ) {
			return sprintf(
				/* translators: %s: shortest rental, such as "2 days". */
				__( 'too short (min %s)', 'rentpilot' ),
				config.minLabel
			);
		}
		return '';
	};

	const onSelect = ( date ) => {
		if ( hourly ) {
			onSelectHourly( date );
		} else if ( ! start || end ) {
			setStart( date );
			setEnd( null );
			setMessage( returnPrompt( date ) );
		} else if ( isValidReturn( date ) ) {
			setEnd( date );
			setMessage( rangeText( start, date ) );
		} else {
			setStart( date );
			setMessage(
				sprintf(
					/* translators: %s: date. */
					__( '%s is your new pickup date.', 'rentpilot' ),
					dayText.format( parse( date ) )
				) +
					' ' +
					returnPrompt( date )
			);
		}
	};

	const clear = () => {
		setStart( null );
		setEnd( null );
		clearTimes();
		setQuote( null );
		setMessage( '' );
	};

	const starts = hourly ? startTimes( slots[ start ] ) : [];
	const ends = hourly
		? endTimes( {
				startDay: slots[ start ],
				endDay: slots[ end ],
				start,
				end,
				startTime,
				qty,
				minMinutes: config.minMinutes,
				maxMinutes: config.maxMinutes,
			} )
		: [];

	// Why today's first pickup is later than opening time: the minimum notice.
	let timeNote = '';
	const pickupDay = hourly && start ? slots[ start ] : null;
	if ( pickupDay && pickupDay.earliest && config.notice ) {
		const [ earliestDate, earliestTime ] = pickupDay.earliest.split( ' ' );
		const cut =
			earliestDate === start &&
			toMinutes( earliestTime ) > toMinutes( pickupDay.opens );
		if ( cut && ! starts.length ) {
			timeNote = sprintf(
				/* translators: %s: minimum notice, such as "2 hours". */
				__(
					'Pickups must be booked at least %s ahead, so no pickup time is left on this day.',
					'rentpilot'
				),
				config.notice
			);
		} else if ( cut && start === config.today ) {
			timeNote = sprintf(
				/* translators: 1: minimum notice, such as "2 hours", 2: time. */
				__(
					'Pickups must be booked at least %1$s ahead. The earliest pickup today is %2$s.',
					'rentpilot'
				),
				config.notice,
				starts[ 0 ]
			);
		} else if ( cut ) {
			timeNote = sprintf(
				/* translators: 1: minimum notice, such as "2 hours", 2: time. */
				__(
					'Pickups must be booked at least %1$s ahead. The earliest pickup on this day is %2$s.',
					'rentpilot'
				),
				config.notice,
				starts[ 0 ]
			);
		}
	}

	// What is sent to the server: dates, or local date and time.
	let request = null;
	if ( start && end && ! hourly ) {
		request = { start, end };
	} else if (
		start &&
		end &&
		startTime &&
		endTime &&
		ends.includes( toMinutes( endTime ) )
	) {
		const atMidnight = 1440 === toMinutes( endTime );
		request = {
			start: `${ start } ${ startTime }`,
			end: `${ atMidnight ? addDays( end, 1 ) : end } ${ atMidnight ? '00:00' : endTime }`,
		};
	}
	const requestKey = request
		? `${ request.start }|${ request.end }|${ qty }`
		: '';

	// Price of the chosen period, debounced; older requests are cancelled.
	useEffect( () => {
		if ( ! requestKey ) {
			setQuote( null );
			setQuoteError( '' );
			setLoadingQuote( false );
			return undefined;
		}
		const [ quoteStart, quoteEnd ] = requestKey.split( '|' );
		const controller = new window.AbortController();
		setLoadingQuote( true );
		const timer = setTimeout( () => {
			fetchQuote(
				config.productId,
				{ start: quoteStart, end: quoteEnd, qty },
				controller.signal
			)
				.then( ( response ) => {
					setQuote( response );
					setQuoteError( '' );
					if (
						( response.errors || [] ).some(
							( item ) => 'unavailable' === item.code
						)
					) {
						refreshAvailability( requestKey );
					}
				} )
				.catch( ( error ) => {
					if ( error && 'AbortError' !== error.name ) {
						setQuoteError( errorMessage( error ) );
					}
				} )
				.finally(
					() =>
						! controller.signal.aborted && setLoadingQuote( false )
				);
		}, 250 );
		return () => {
			clearTimeout( timer );
			controller.abort();
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- requestKey holds start, end and qty.
	}, [ requestKey, config.productId ] );

	// The add-to-cart button works only for a bookable period, and only once the cart accepts rentals.
	useEffect( () => {
		const button =
			form && form.querySelector( '.rentpilot-booking-form__submit' );
		if ( button ) {
			button.disabled = ! (
				config.canSubmit &&
				quote &&
				quote.bookable &&
				! loadingQuote
			);
		}
	}, [ form, config.canSubmit, quote, loadingQuote ] );

	const hint = hourly
		? __( 'Choose your pickup date.', 'rentpilot' )
		: __( 'Choose your pickup date, then your return date.', 'rentpilot' );

	return (
		<div className="rentpilot-booking">
			{ /* WooCommerce's info notice, styled by the theme (rule W15). */ }
			<div
				className="woocommerce-info rentpilot-booking__hint"
				role="status"
				aria-live="polite"
			>
				{ message || hint }
			</div>
			{ availabilityError && (
				<ul className="woocommerce-error" role="alert">
					<li>{ availabilityError }</li>
				</ul>
			) }

			<Calendar
				month={ month }
				minMonth={ minMonth }
				days={ days }
				locale={ config.locale }
				startOfWeek={ config.startOfWeek }
				start={ start }
				end={ end }
				isSelectable={ isSelectable }
				canReturn={ isValidReturn }
				noteFor={ lengthNote }
				onSelect={ onSelect }
				onMonthChange={ setMonth }
				loading={ loadingMonth }
				idPrefix={ idPrefix }
			/>

			{ start && (
				<p className="rentpilot-booking__selection">
					<span>
						{ sprintf(
							/* translators: %s: pickup date. */
							__( 'Pickup: %s', 'rentpilot' ),
							dateText.format( parse( start ) )
						) }
					</span>
					{ end && (
						<span>
							{ sprintf(
								/* translators: %s: return date. */
								__( 'Return: %s', 'rentpilot' ),
								dateText.format( parse( end ) )
							) }
						</span>
					) }
					<button
						type="button"
						className="rentpilot-booking__clear"
						onClick={ clear }
					>
						{ __( 'Clear dates', 'rentpilot' ) }
					</button>
				</p>
			) }

			{ hourly && start && end && (
				<TimeFields
					starts={ starts }
					ends={ ends }
					startTime={ startTime }
					endTime={ endTime }
					onStartTime={ ( time ) => {
						setStartTime( time );
						setEndTime( '' );
					} }
					onEndTime={ setEndTime }
					loading={ loadingSlots }
					idPrefix={ idPrefix }
					note={ timeNote }
				/>
			) }

			{ config.units > 1 ? (
				<p className="rentpilot-booking__qty">
					<label htmlFor={ `${ idPrefix }-qty` }>
						{ __( 'Quantity', 'rentpilot' ) }
					</label>
					<input
						id={ `${ idPrefix }-qty` }
						type="number"
						name="quantity"
						min="1"
						max={ config.units }
						step="1"
						value={ qty }
						onChange={ ( event ) =>
							setQty(
								Math.min(
									config.units,
									Math.max(
										1,
										parseInt( event.target.value, 10 ) || 1
									)
								)
							)
						}
					/>
				</p>
			) : (
				<input type="hidden" name="quantity" value="1" />
			) }

			<Summary
				quote={ quote }
				loading={ loadingQuote }
				error={ quoteError }
			/>

			<input
				type="hidden"
				name="rentpilot_start"
				value={ request ? request.start : '' }
			/>
			<input
				type="hidden"
				name="rentpilot_end"
				value={ request ? request.end : '' }
			/>
		</div>
	);
}
