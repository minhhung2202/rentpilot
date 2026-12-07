/**
 * Rental booking form: pickup and return dates (and times), quantity and price.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import Calendar from './Calendar';
import Step from './Step';
import Summary from './Summary';
import {
	LengthPicker,
	TimePicker,
	bestPosition,
	endTimes,
	keyPositions,
	lengthText,
	startTimes,
} from './TimeFields';
import { fetchAvailability, fetchPrices, fetchQuote, fetchSlots } from './api';
import formatMoney from './money';
import {
	addDays,
	daysBetween,
	eachDay,
	formatter,
	monthEnd,
	monthStart,
	parse,
	fromMinutes,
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
	const weekdayText = useMemo(
		() =>
			formatter( config.locale, {
				weekday: 'short',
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
	// Step the customer opened again with "Change"; null follows the next step to do.
	const [ editing, setEditing ] = useState( null );
	// Hourly rentals: the pickup time step stays open (to fine-tune the minute) until the
	// customer confirms it; then the rental length step opens.
	const [ timeDone, setTimeDone ] = useState( false );
	// Hourly rentals: whether the next calendar click picks a later return day.
	const [ pickingReturn, setPickingReturn ] = useState( false );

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

	// Daily rentals pick the return day after the pickup day; hourly ones only after "Return on a later day".
	const choosingReturn = !! start && ( hourly ? pickingReturn : ! end );

	const isSelectable = ( date ) => {
		return choosingReturn
			? isValidReturn( date ) || canPickup( date )
			: canPickup( date );
	};

	const clearTimes = () => {
		setTimeDone( false );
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

	// Hourly rentals: one click picks the pickup day and moves on to the time. After "Return on
	// a later day", a click on a later day makes it the return day and keeps the pickup time.
	const onSelectHourly = ( date ) => {
		setEditing( null );
		setPickingReturn( false );
		if (
			pickingReturn &&
			start &&
			date >= start &&
			isValidReturn( date )
		) {
			if ( date === end ) {
				return;
			}
			setEnd( date );
			setEndTime( '' );
			setMessage( rangeText( start, date ) );
			return;
		}
		if ( date === start && date === end ) {
			return;
		}
		setStart( date );
		setEnd( date );
		clearTimes();
		setMessage(
			sprintf(
				/* translators: %s: pickup date. */
				__( 'Pickup date: %s. Now choose a pickup time.', 'rentpilot' ),
				dateText.format( parse( date ) )
			)
		);
	};

	// Hourly rentals: reopen the calendar to pick a later return day.
	const pickLaterDay = () => {
		setEditing( 'date' );
		setPickingReturn( true );
		setMessage(
			__( 'Click the day you want to return the rental.', 'rentpilot' )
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
			setEditing( null );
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

	// Hourly rentals: the key lengths and their prices, fetched once per pickup time and return day.
	const lengthOffset = start && end ? daysBetween( start, end ) * 1440 : 0;
	const positions =
		hourly && startTime
			? keyPositions( {
					ends,
					lengthOf: ( minutes ) =>
						lengthOffset + minutes - toMinutes( startTime ),
					discounts: config.discounts || [],
					package: config.package || 0,
				} )
			: [];
	const endStamp = ( minutes ) =>
		1440 === minutes
			? `${ addDays( end, 1 ) } 00:00`
			: `${ end } ${ fromMinutes( minutes ) }`;
	const priceEnds = positions.map( ( position ) =>
		endStamp( ends[ position ] )
	);
	const pricesKey = priceEnds.length
		? `${ start } ${ startTime }|${ priceEnds.join( ',' ) }|${ qty }`
		: '';
	const [ prices, setPrices ] = useState( { key: '', items: null } );
	useEffect( () => {
		if ( ! pricesKey ) {
			return undefined;
		}
		const [ priceStart, list ] = pricesKey.split( '|' );
		const controller = new window.AbortController();
		fetchPrices(
			config.productId,
			{ start: priceStart, ends: list.split( ',' ), qty },
			controller.signal
		)
			.then( ( response ) =>
				setPrices( { key: pricesKey, items: response.prices || [] } )
			)
			.catch( ( error ) => {
				if ( error && 'AbortError' !== error.name ) {
					setPrices( { key: pricesKey, items: [] } );
				}
			} );
		return () => controller.abort();
		// eslint-disable-next-line react-hooks/exhaustive-deps -- pricesKey holds start, ends and qty.
	}, [ pricesKey, config.productId ] );

	const pricesReady = !! pricesKey && prices.key === pricesKey;
	const priced = positions.map( ( position, row ) => {
		const item = pricesReady && prices.items ? prices.items[ row ] : null;
		return item && item.rental
			? { amount: item.rental.amount, bookable: item.bookable }
			: null;
	} );
	const best = bestPosition( positions, priced );

	// Pre-select the smart default once the prices are in (the shortest length if they fail).
	const defaultEnd =
		pricesReady && positions.length ? fromMinutes( ends[ best ] ) : '';
	useEffect( () => {
		if ( hourly && startTime && ! endTime && defaultEnd ) {
			setEndTime( defaultEnd );
		}
	}, [ hourly, startTime, endTime, defaultEnd ] );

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

	// The open step: the one reopened with "Change", else the next one to do.
	let next = null;
	if ( ! start || ! end ) {
		next = 'date';
	} else if ( hourly ) {
		next = startTime ? 'length' : 'time';
	}
	const openStep = editing || next;

	let dateSummary = '';
	if ( start && end && hourly ) {
		dateSummary =
			start === end
				? weekdayText.format( parse( start ) )
				: sprintf(
						/* translators: 1: pickup date, 2: return date. */
						__( '%1$s to %2$s', 'rentpilot' ),
						weekdayText.format( parse( start ) ),
						weekdayText.format( parse( end ) )
					);
	} else if ( start && end ) {
		dateSummary = sprintf(
			/* translators: 1: pickup date, 2: return date, 3: number of days. */
			_n(
				'%1$s to %2$s (%3$d day)',
				'%1$s to %2$s (%3$d days)',
				daysBetween( start, end ) + 1,
				'rentpilot'
			),
			dayText.format( parse( start ) ),
			dateText.format( parse( end ) ),
			daysBetween( start, end ) + 1
		);
	}

	const calendar = (
		<>
			<p className="rentpilot-step__hint">{ message || hint }</p>
			{ availabilityError && (
				<ul className="woocommerce-error" role="alert">
					<li>{ availabilityError }</li>
				</ul>
			) }
			<Calendar
				month={ month }
				minMonth={ minMonth }
				today={ config.today }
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
		</>
	);

	return (
		<div className="rentpilot-booking">
			{ /* Read out what changed; the same text is shown in the date step. */ }
			<p className="screen-reader-text" role="status" aria-live="polite">
				{ message }
			</p>

			<Step
				id="date"
				number={ hourly ? 1 : 0 }
				title={
					hourly
						? __( 'Pickup date', 'rentpilot' )
						: __( 'Rental dates', 'rentpilot' )
				}
				open={ 'date' === openStep }
				summary={ dateSummary }
				onEdit={ () => {
					setEditing( 'date' );
					setPickingReturn( false );
					setMessage( '' );
				} }
				idPrefix={ idPrefix }
			>
				{ calendar }
			</Step>

			{ hourly && (
				<Step
					id="time"
					number={ 2 }
					title={ __( 'Pickup time', 'rentpilot' ) }
					open={
						!! start &&
						!! end &&
						'date' !== openStep &&
						( 'time' === editing || ! timeDone )
					}
					summary={ startTime }
					onEdit={ () => {
						setEditing( 'time' );
						setTimeDone( false );
					} }
					idPrefix={ idPrefix }
				>
					<TimePicker
						key={ start }
						slots={
							start && slots[ start ] ? slots[ start ].slots : []
						}
						value={ startTime }
						onChange={ ( time ) => {
							setStartTime( time );
							setEndTime( '' );
							setEditing( null );
						} }
						loading={ loadingSlots }
						note={ timeNote }
						idPrefix={ idPrefix }
						onConfirm={ () => {
							setTimeDone( true );
							setEditing( null );
						} }
					/>
				</Step>
			) }

			{ hourly && (
				<Step
					id="length"
					number={ 3 }
					title={ __( 'Rental length', 'rentpilot' ) }
					open={
						'date' !== openStep &&
						!! startTime &&
						timeDone &&
						'time' !== editing
					}
					summary={
						timeDone && endTime && startTime
							? lengthText(
									lengthOffset +
										toMinutes( endTime ) -
										toMinutes( startTime )
								)
							: ''
					}
					onEdit={ () => {
						setTimeDone( true );
						setEditing( null );
					} }
					idPrefix={ idPrefix }
				>
					<LengthPicker
						ends={ ends }
						endTime={ endTime }
						onEndTime={ setEndTime }
						offset={ lengthOffset }
						startTime={ startTime }
						discounts={ config.discounts || [] }
						positions={ positions }
						priced={ priced }
						loading={ ! pricesReady }
						best={ best }
						maxMinutes={ config.maxMinutes || 0 }
						closes={
							end && slots[ end ] && slots[ end ].closes
								? toMinutes( slots[ end ].closes )
								: null
						}
						money={ ( amount, precise ) =>
							formatMoney( amount, config.currency, precise )
						}
						returnDay={
							end ? weekdayText.format( parse( end ) ) : ''
						}
						onLaterDay={
							config.maxMinutes >= 1440 ? pickLaterDay : null
						}
						idPrefix={ idPrefix }
					/>
				</Step>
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
				returnBy={
					hourly && request
						? sprintf(
								/* translators: 1: return time, 2: return day. */
								__( '%1$s, %2$s', 'rentpilot' ),
								endTime,
								weekdayText.format( parse( end ) )
							)
						: ''
				}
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
