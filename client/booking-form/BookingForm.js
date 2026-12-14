/**
 * Rental booking form: pickup and return dates (and times), quantity and price.
 */
import {
	createInterpolateElement,
	createPortal,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import Calendar from './Calendar';
import Extras from './Extras';
import Step from './Step';
import Summary from './Summary';
import {
	ConfirmBar,
	LengthPicker,
	TimePicker,
	UNIT_MINUTES,
	bestPosition,
	endTimes,
	keyPositions,
	lengthText,
	nextTaken,
	startTimes,
} from './TimeFields';
import { fetchAvailability, fetchPrices, fetchQuote, fetchSlots } from './api';
import formatMoney from './money';
import {
	addDays,
	addMonths,
	daysBetween,
	eachDay,
	formatDate,
	formatTime,
	monthEnd,
	monthStart,
	fromMinutes,
	toMinutes,
} from './dates';
import { returnPoint } from './return-point';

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
	// Unit lengths and prices are shown in: the hour for hourly rentals, else the price unit.
	const unit = hourly ? 'hour' : config.unit || 'day';
	// Daily rentals: the longest length listed. Without a longest rental, the booking window
	// limits it (return days are loaded a few months at a time, as the list reaches them).
	const dayCap =
		config.maxDays || Math.max( 1, Math.ceil( config.maxMinutes / 1440 ) );
	// The longest rental the store set, in minutes; 0 when only the booking window limits it.
	const setMax = config.setMaxMinutes || 0;
	const idPrefix = `rentpilot-${ config.productId }`;
	const minMonth = monthStart( config.today );
	// Dates and times in the site's formats, as in the cart, checkout and emails. Days in the
	// form also name the weekday, unless the site's date format already does.
	const dateFormat = config.dateFormat || 'F j, Y';
	const timeFormat = config.timeFormat || 'g:i a';
	const dayFormat = /(^|[^\\])[Dl]/.test( dateFormat )
		? dateFormat
		: `D, ${ dateFormat }`;
	const weekdayText = ( ymd ) => formatDate( ymd, dayFormat );
	const timeText = ( minutes ) => formatTime( minutes, timeFormat );
	// Hour buttons of the time picker follow the site's 12- or 24-hour clock.
	const twelveHour = /(^|[^\\])[gh]/.test( timeFormat );
	const hourFormat = /(^|[^\\])a/.test( timeFormat ) ? 'g a' : 'g A';
	const hourText = ( minutes ) =>
		formatTime( minutes, twelveHour ? hourFormat : 'H' );
	const percentText = useMemo( () => {
		let number;
		try {
			number = new window.Intl.NumberFormat( config.locale, {
				maximumFractionDigits: 2,
			} );
		} catch {
			number = new window.Intl.NumberFormat( undefined, {
				maximumFractionDigits: 2,
			} );
		}
		return ( value ) => number.format( value );
	}, [ config.locale ] );
	const dateText = ( ymd ) => formatDate( ymd, dateFormat );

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
	// The step the customer's last action opened, so the keyboard focus can follow it there.
	const [ focusTarget, setFocusTarget ] = useState( { step: '', count: 0 } );
	const focusStep = ( step ) =>
		setFocusTarget( ( previous ) => ( {
			step,
			count: previous.count + 1,
		} ) );
	const focusFor = ( step ) =>
		focusTarget.step === step ? focusTarget.count : 0;

	const [ slots, setSlots ] = useState( {} );
	const [ loadingSlots, setLoadingSlots ] = useState( false );

	const [ quote, setQuote ] = useState( null );
	const [ loadingQuote, setLoadingQuote ] = useState( false );
	// Most items that can be rented for a quoted period ("start|end"), required extras included.
	const [ periodFree, setPeriodFree ] = useState( { key: '', free: null } );
	const [ quoteError, setQuoteError ] = useState( '' );

	// Extras the product offers; required ones are always chosen.
	const offeredExtras = useMemo(
		() => ( Array.isArray( config.extras ) ? config.extras : [] ),
		[ config.extras ]
	);
	const [ chosenExtras, setChosenExtras ] = useState( [] );
	const selectedExtras = offeredExtras
		.filter(
			( extra ) => extra.required || chosenExtras.includes( extra.key )
		)
		.map( ( extra ) => extra.key );
	// Extras get their own step only when the customer has something to choose; required ones
	// alone are shown in the price summary.
	const extrasStep = offeredExtras.some( ( extra ) => ! extra.required );
	const requiredExtras = extrasStep
		? []
		: offeredExtras
				.filter( ( extra ) => extra.required )
				.map( ( extra ) => extra.key );
	// With an Extras step, the rental length step stays open (to compare lengths) until the
	// customer confirms the length; then the Extras step opens. Like the pickup time step.
	const [ lengthDone, setLengthDone ] = useState( false );
	// Whether the Extras step was opened, so it shows what was chosen once closed again.
	const [ extrasSeen, setExtrasSeen ] = useState( false );
	const toggleExtra = ( key, on ) =>
		setChosenExtras( ( previous ) =>
			on
				? [ ...previous.filter( ( item ) => item !== key ), key ]
				: previous.filter( ( item ) => item !== key )
		);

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

	// Only hourly rentals pick a return day on the calendar, after "Return on a later day".
	const choosingReturn = hourly && !! start && pickingReturn;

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
			dateText( from ),
			dateText( to )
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
			focusStep( startTime && timeDone ? 'length' : 'time' );
			return;
		}
		if ( date === start && date === end ) {
			return;
		}
		setStart( date );
		setEnd( date );
		clearTimes();
		focusStep( 'time' );
		setMessage(
			sprintf(
				/* translators: %s: pickup date. */
				__( 'Pickup date: %s. Now choose a pickup time.', 'rentpilot' ),
				dateText( date )
			)
		);
	};

	// Hourly rentals: reopen the calendar to pick a later return day.
	const pickLaterDay = () => {
		setEditing( 'date' );
		setPickingReturn( true );
		focusStep( 'date' );
		setMessage(
			__( 'Click the day you want to return the rental.', 'rentpilot' )
		);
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
		const length = daysBetween( start, date ) * 1440;
		if ( config.maxLabel && length > config.maxMinutes ) {
			return sprintf(
				/* translators: %s: longest rental, such as "7 days". */
				__( 'too long (max %s)', 'rentpilot' ),
				config.maxLabel
			);
		}
		return '';
	};

	const onSelect = ( date ) => {
		if ( hourly ) {
			onSelectHourly( date );
		} else {
			// Daily rentals: one click picks the pickup day; the length step picks the return day.
			setEditing( null );
			if ( date === start ) {
				return;
			}
			setStart( date );
			setEnd( null );
			focusStep( 'length' );
			setMessage(
				sprintf(
					/* translators: %s: pickup date. */
					__(
						'Pickup date: %s. Now choose how long you need it.',
						'rentpilot'
					),
					dateText( date )
				)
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
				bufferMinutes: config.bufferMinutes || 0,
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

	// Daily rentals: the return days that fit after the pickup day, up to the first day without
	// enough free items (or a month not loaded yet).
	const returnDays = [];
	let blockedOn = '';
	let missingOn = '';
	if ( ! hourly && start ) {
		for ( let count = 1; count <= dayCap; count++ ) {
			const date = addDays( start, count - 1 );
			const info = days[ date ];
			if ( ! info || ! loadedMonths.current.has( monthStart( date ) ) ) {
				missingOn = date;
				break;
			}
			if ( info.free < qty ) {
				blockedOn = date;
				break;
			}
			if ( isValidReturn( date ) ) {
				returnDays.push( date );
			}
		}
	}

	// Daily rentals: load the next months the return-day list reaches, up to three at a time
	// (the availability route allows about three months per request). Only what the list needs
	// is loaded, so a booking a few days ahead stops it early.
	const [ moreError, setMoreError ] = useState( '' );
	const [ loadingMore, setLoadingMore ] = useState( false );
	const [ retryMore, setRetryMore ] = useState( 0 );
	const moreRequest = useRef( 0 );
	useEffect( () => {
		if ( ! missingOn ) {
			return;
		}
		const first = monthStart( missingOn );
		const months = [ first, addMonths( first, 1 ), addMonths( first, 2 ) ];
		const request = ++moreRequest.current;
		setLoadingMore( true );
		setMoreError( '' );
		fetchAvailability( config.productId, first, monthEnd( months[ 2 ] ) )
			.then( ( response ) => {
				months.forEach( ( item ) => loadedMonths.current.add( item ) );
				// Kept even when the pickup day changed meanwhile: the days are still right.
				setDays( ( previous ) => ( {
					...previous,
					...response.days,
				} ) );
			} )
			.catch(
				( error ) =>
					request === moreRequest.current &&
					setMoreError( errorMessage( error ) )
			)
			.finally(
				() => request === moreRequest.current && setLoadingMore( false )
			);
	}, [ missingOn, retryMore, reload, config.productId ] );

	// The return points of the length step and their lengths in minutes: return times of the
	// pickup day (hourly) or return days (daily).
	const lengthOffset = start && end ? daysBetween( start, end ) * 1440 : 0;
	let lengths = [];
	if ( hourly && startTime ) {
		lengths = ends.map(
			( minutes ) => lengthOffset + minutes - toMinutes( startTime )
		);
	} else if ( ! hourly ) {
		lengths = returnDays.map(
			( date ) => ( daysBetween( start, date ) + 1 ) * 1440
		);
	}
	let index = -1;
	if ( hourly && endTime ) {
		index = ends.indexOf( toMinutes( endTime ) );
	} else if ( ! hourly && end ) {
		index = returnDays.indexOf( end );
	}

	// The key lengths and their prices, fetched once per pickup and return points.
	const positions = keyPositions( {
		ends: lengths,
		lengthOf: ( minutes ) => minutes,
		discounts: config.discounts || [],
		// Hourly: the "first hours" package. Weekly and monthly: one week or month.
		package:
			( hourly && ( config.package || 0 ) ) ||
			( 'week' === unit || 'month' === unit ? UNIT_MINUTES[ unit ] : 0 ),
		// Daily lists without a longest rental end where the list was cut: not a key length.
		longest: hourly || !! config.maxDays,
	} );
	const endStamp = ( minutes ) => returnPoint( end, minutes ).stamp;
	const priceEnds = positions.map( ( position ) =>
		hourly ? endStamp( ends[ position ] ) : returnDays[ position ]
	);
	const priceStart = hourly ? `${ start } ${ startTime }` : start;
	const pricesKey = priceEnds.length
		? `${ priceStart }|${ priceEnds.join( ',' ) }|${ qty }`
		: '';
	const [ prices, setPrices ] = useState( { key: '', items: null } );
	useEffect( () => {
		if ( ! pricesKey ) {
			return undefined;
		}
		const [ from, list ] = pricesKey.split( '|' );
		const controller = new window.AbortController();
		fetchPrices(
			config.productId,
			{ start: from, ends: list.split( ',' ), qty },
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
			? {
					amount: item.rental.amount,
					bookable: item.bookable,
					// From the server: the discount really applied and the units charged.
					discount: Number( item.discount ) || 0,
					billed: item.billed || null,
				}
			: null;
	} );
	const best = bestPosition( positions, priced );

	// Pre-select the smart default once the prices are in (the shortest length if they fail).
	let defaultEnd = '';
	if ( pricesReady && positions.length ) {
		defaultEnd = hourly ? fromMinutes( ends[ best ] ) : returnDays[ best ];
	}
	// After a quantity change made the chosen length unavailable, the customer chooses again:
	// no default is picked for them until the pickup changes.
	const pickupKey = `${ start }|${ hourly ? end : '' }|${ startTime }`;
	const [ lostFor, setLostFor ] = useState( '' );
	const lengthLost = '' !== lostFor && lostFor === pickupKey;
	useEffect( () => {
		if ( lengthLost ) {
			return;
		}
		if ( hourly && startTime && ! endTime && defaultEnd ) {
			setEndTime( defaultEnd );
		} else if ( ! hourly && start && ! end && defaultEnd ) {
			setEnd( defaultEnd );
		}
	}, [ hourly, start, end, startTime, endTime, defaultEnd, lengthLost ] );

	// A new quantity keeps the chosen length while it is still free; otherwise it is cleared
	// with a message (shown in the length step and read out), never silently.
	const shownQty = useRef( qty );
	useEffect( () => {
		if ( shownQty.current === qty ) {
			return;
		}
		shownQty.current = qty;
		const lost = hourly
			? !! endTime && ! ends.includes( toMinutes( endTime ) )
			: !! end && ! returnDays.includes( end );
		if ( ! lost ) {
			return;
		}
		if ( hourly ) {
			setEndTime( '' );
		} else {
			setEnd( null );
		}
		setLostFor( pickupKey );
		setMessage(
			sprintf(
				/* translators: %d: number of items. */
				_n(
					'The chosen rental length is not free for %d item. Please choose another length.',
					'The chosen rental length is not free for %d items. Please choose another length.',
					qty,
					'rentpilot'
				),
				qty
			)
		);
		// eslint-disable-next-line react-hooks/exhaustive-deps -- Runs only when the quantity changes.
	}, [ qty ] );

	// What is sent to the server: dates, or local date and time.
	let request = null;
	if ( ! hourly && start && end && returnDays.includes( end ) ) {
		request = { start, end };
	} else if (
		start &&
		end &&
		startTime &&
		endTime &&
		ends.includes( toMinutes( endTime ) )
	) {
		request = {
			start: `${ start } ${ startTime }`,
			end: endStamp( toMinutes( endTime ) ),
		};
	}
	const requestKey = request
		? `${ request.start }|${ request.end }|${ qty }|${ selectedExtras.join(
				','
			) }`
		: '';

	// Price of the chosen period, debounced; older requests are cancelled.
	useEffect( () => {
		if ( ! requestKey ) {
			setQuote( null );
			setQuoteError( '' );
			setLoadingQuote( false );
			return undefined;
		}
		const [ quoteStart, quoteEnd, , quoteExtras ] = requestKey.split( '|' );
		const controller = new window.AbortController();
		setLoadingQuote( true );
		const timer = setTimeout( () => {
			fetchQuote(
				config.productId,
				{
					start: quoteStart,
					end: quoteEnd,
					qty,
					extras: quoteExtras ? quoteExtras.split( ',' ) : [],
				},
				controller.signal
			)
				.then( ( response ) => {
					setQuote( response );
					setQuoteError( '' );
					setPeriodFree( {
						key: `${ quoteStart }|${ quoteEnd }`,
						free: Number.isInteger( response.free )
							? response.free
							: null,
					} );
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
		// eslint-disable-next-line react-hooks/exhaustive-deps -- requestKey holds start, end, qty and extras.
	}, [ requestKey, config.productId ] );

	// Whether each extra is free for the chosen period, from the last quote.
	const extraStates = {};
	if ( quote && Array.isArray( quote.extras ) ) {
		quote.extras.forEach( ( item ) => ( extraStates[ item.key ] = item ) );
	}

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

	const hint = __( 'Choose your pickup date.', 'rentpilot' );

	// The open step: the one reopened with "Change", else the next one to do.
	let next = 'length';
	if ( ! start || ( hourly && ! end ) ) {
		next = 'date';
	} else if ( hourly && ! startTime ) {
		next = 'time';
	}
	const openStep = editing || next;

	// The rental length step, and the Extras step after it once a length is chosen and
	// confirmed. Without an Extras step the length step never needs confirming.
	const lengthReady = hourly
		? 'date' !== openStep && !! startTime && timeDone && 'time' !== editing
		: !! start && 'date' !== openStep;
	const lengthChosen = index >= 0 && ( ! hourly || timeDone );
	const lengthConfirmed = extrasStep && lengthDone && lengthChosen;
	const lengthOpen = lengthReady && ! lengthConfirmed;
	const extrasOpen = lengthReady && lengthConfirmed;
	// A new pickup (day or time) or a length no longer free asks for a new confirmation.
	useEffect( () => {
		if ( ! lengthChosen ) {
			setLengthDone( false );
			setExtrasSeen( false );
		}
	}, [ lengthChosen ] );
	const confirmLength = () => {
		setLengthDone( true );
		setExtrasSeen( true );
		focusStep( 'extras' );
	};
	// Closed after it was opened (an earlier step is open again): what was chosen.
	let extrasSummary = '';
	if ( ! extrasOpen && lengthChosen && extrasSeen ) {
		const names = offeredExtras
			.filter( ( extra ) => selectedExtras.includes( extra.key ) )
			.map( ( extra ) => extra.label );
		extrasSummary = names.length
			? names.reduce( ( list, name ) =>
					sprintf(
						/* translators: 1: extras listed so far, 2: next extra, such as "Helmet". */
						_x( '%1$s, %2$s', 'list of extras', 'rentpilot' ),
						list,
						name
					)
				)
			: __( 'None', 'rentpilot' );
	}

	let dateSummary = '';
	if ( start && end && hourly ) {
		dateSummary =
			start === end
				? weekdayText( start )
				: sprintf(
						/* translators: 1: pickup date, 2: return date. */
						__( '%1$s to %2$s', 'rentpilot' ),
						weekdayText( start ),
						weekdayText( end )
					);
	} else if ( start && ! hourly ) {
		dateSummary = weekdayText( start );
	}

	// Why the list ends: past closing time or a booking (hourly, same day), or a booking (daily).
	// A disabled row shows the longest rental the store set when it does not fit; without one
	// only the "free until" note is shown.
	let cut = null;
	const lastEnd = ends[ ends.length - 1 ];
	const laterDayAllowed = config.maxMinutes >= 1440;
	const closes =
		hourly && end && slots[ end ] && slots[ end ].closes
			? toMinutes( slots[ end ].closes )
			: null;
	const closing = null !== closes && lastEnd >= closes;
	const tooShort =
		setMax > 0 && lengths.length && lengths[ lengths.length - 1 ] < setMax;
	if ( hourly && ends.length && ! lengthOffset && closing ) {
		// Past closing time a longer rental is still possible with "Return on a later day".
		if ( tooShort && ! laterDayAllowed ) {
			cut = {
				length: setMax,
				reason: sprintf(
					/* translators: %s: closing time. */
					__( 'past closing time (%s)', 'rentpilot' ),
					timeText( closes )
				),
				free: '',
			};
		}
	} else if (
		hourly &&
		ends.length &&
		! lengthOffset &&
		( tooShort || ! setMax )
	) {
		// When the buffer cut the list, the next booking starts up to a buffer (plus a slot)
		// after the last return time: that time is kept free to prepare the item.
		const buffer = config.bufferMinutes || 0;
		const taken = nextTaken( slots[ start ], startTime, qty );
		const bookedFrom =
			buffer > 0 &&
			null !== taken &&
			taken > lastEnd &&
			taken - lastEnd < buffer + slots[ start ].step
				? taken
				: lastEnd;
		cut = {
			length: tooShort ? setMax : 0,
			reason: sprintf(
				/* translators: %s: time or day the next booking starts. */
				__( 'booked from %s', 'rentpilot' ),
				timeText( bookedFrom )
			),
			free:
				bookedFrom > lastEnd
					? sprintf(
							/* translators: 1: last return time, 2: time the next booking starts. */
							__(
								'Free until %1$s, to leave time to prepare it for the next booking at %2$s.',
								'rentpilot'
							),
							timeText( lastEnd ),
							timeText( bookedFrom )
						)
					: sprintf(
							/* translators: %s: last free time or day. */
							__(
								'Free until %s, the next booking starts then.',
								'rentpilot'
							),
							timeText( lastEnd )
						),
		};
	} else if ( ! hourly && blockedOn && returnDays.length ) {
		if ( ! setMax || tooShort ) {
			cut = {
				length: setMax,
				reason: sprintf(
					/* translators: %s: time or day the next booking starts. */
					__( 'booked from %s', 'rentpilot' ),
					weekdayText( blockedOn )
				),
				free: sprintf(
					/* translators: %s: last free time or day. */
					__(
						'Free until %s, the next booking starts then.',
						'rentpilot'
					),
					weekdayText( addDays( blockedOn, -1 ) )
				),
			};
		}
	}

	const returnDay = end ? weekdayText( end ) : '';
	const timeAndDay = ( time, date ) =>
		sprintf(
			/* translators: 1: time, 2: day. */
			_x( '%1$s, %2$s', 'time and day', 'rentpilot' ),
			time,
			weekdayText( date )
		);
	// A return time on the return day, with that day when it is not the pickup day. Times of
	// 24:00 or later fall on the next day (see returnPoint()).
	const returnAtText = ( minutes, always = false ) => {
		const point = returnPoint( end, minutes );
		return always || point.day !== start
			? timeAndDay( timeText( point.minutes ), point.day )
			: timeText( point.minutes );
	};
	let pickupText = '';
	let returnText = '';
	if ( request && hourly ) {
		pickupText = timeAndDay( timeText( toMinutes( startTime ) ), start );
		returnText = returnAtText( toMinutes( endTime ), true );
	} else if ( request ) {
		pickupText = weekdayText( start );
		returnText = returnDay;
	}
	const lengthProps = {
		lengths,
		index,
		cut,
		discounts: config.discounts || [],
		positions,
		priced,
		loading: ! pricesReady,
		best,
		current:
			quote && quote.rental && ! loadingQuote
				? quote.rental.amount
				: null,
		currentDiscount:
			quote && quote.rental && ! loadingQuote
				? Number( quote.discount ) || 0
				: null,
		percent: percentText,
		money: ( amount, precise ) =>
			formatMoney( amount, config.currency, precise ),
		idPrefix,
	};

	// Most items rented at once: every item needs one of each required extra, so a required
	// extra with a smaller stock lowers it. Once a period is quoted, what is free for it.
	const capacity = Number.isInteger( config.capacity )
		? config.capacity
		: config.units;
	const quotedFree =
		request &&
		periodFree.key === `${ request.start }|${ request.end }` &&
		null !== periodFree.free
			? periodFree.free
			: capacity;
	const maxQty = Math.max( 1, Math.min( capacity, quotedFree ) );

	// Quantity sits next to Add to cart, in WooCommerce's own quantity markup.
	const [ qtySlot, setQtySlot ] = useState( null );
	useEffect( () => {
		const button =
			capacity > 1 &&
			form &&
			form.querySelector( '.rentpilot-booking-form__submit' );
		if ( ! button ) {
			return undefined;
		}
		const slot = document.createElement( 'div' );
		slot.className = 'quantity rentpilot-booking-form__qty';
		button.parentNode.insertBefore( slot, button );
		setQtySlot( slot );
		return () => slot.remove();
	}, [ form, capacity ] );

	// The chosen length and its Confirm button, closing the length step (with an Extras step).
	let returnWhen = '';
	if ( lengthChosen && hourly ) {
		returnWhen = returnAtText( toMinutes( endTime ) );
	} else if ( lengthChosen ) {
		returnWhen = weekdayText( end );
	}
	const confirmBar = extrasStep && lengthChosen && (
		<ConfirmBar onConfirm={ confirmLength }>
			{ createInterpolateElement(
				sprintf(
					/* translators: 1: return day or time, 2: rental length, such as "3 days". */
					__( 'Return by <strong>%1$s</strong> · %2$s', 'rentpilot' ),
					returnWhen,
					hourly
						? lengthText( lengths[ index ] )
						: lengthText( lengths[ index ], unit )
				),
				{ strong: <strong /> }
			) }
		</ConfirmBar>
	);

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
				number={ 1 }
				title={ __( 'Pickup date', 'rentpilot' ) }
				open={ 'date' === openStep }
				summary={ dateSummary }
				onEdit={ () => {
					setEditing( 'date' );
					setPickingReturn( false );
					setMessage( '' );
					focusStep( 'date' );
				} }
				idPrefix={ idPrefix }
				focus={ focusFor( 'date' ) }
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
					summary={
						startTime ? timeText( toMinutes( startTime ) ) : ''
					}
					onEdit={ () => {
						setEditing( 'time' );
						setTimeDone( false );
						focusStep( 'time' );
					} }
					idPrefix={ idPrefix }
					focus={ focusFor( 'time' ) }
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
						timeText={ timeText }
						hourText={ hourText }
						onConfirm={ () => {
							setTimeDone( true );
							setEditing( null );
							focusStep( 'length' );
						} }
					/>
				</Step>
			) }

			{ hourly && (
				<Step
					id="length"
					number={ 3 }
					title={ __( 'Rental length', 'rentpilot' ) }
					open={ lengthOpen }
					summary={
						timeDone && index >= 0
							? lengthText( lengths[ index ] )
							: ''
					}
					onEdit={ () => {
						setTimeDone( true );
						setLengthDone( false );
						setEditing( null );
						focusStep( 'length' );
					} }
					idPrefix={ idPrefix }
					focus={ focusFor( 'length' ) }
				>
					<LengthPicker
						{ ...lengthProps }
						onPick={ ( position ) => {
							setEndTime( fromMinutes( ends[ position ] ) );
							setLostFor( '' );
						} }
						notice={ lengthLost && ! endTime ? message : '' }
						until={ ( position ) =>
							sprintf(
								/* translators: %s: return time or day. */
								__( 'until %s', 'rentpilot' ),
								returnAtText( ends[ position ] )
							)
						}
						optionText={ ( position ) =>
							returnAtText( ends[ position ] )
						}
						unit="hour"
						selectLabel={ __( 'Or return at', 'rentpilot' ) }
						emptyText={ __(
							'No rental length fits from this pickup time. Please choose another time.',
							'rentpilot'
						) }
						onLaterDay={ laterDayAllowed ? pickLaterDay : null }
					/>
					{ confirmBar }
				</Step>
			) }

			{ ! hourly && (
				<Step
					id="length"
					number={ 2 }
					title={ __( 'Rental length', 'rentpilot' ) }
					open={ lengthOpen }
					summary={
						index >= 0 ? lengthText( lengths[ index ], unit ) : ''
					}
					onEdit={ () => {
						setLengthDone( false );
						setEditing( null );
						focusStep( 'length' );
					} }
					idPrefix={ idPrefix }
					focus={ focusFor( 'length' ) }
				>
					<LengthPicker
						{ ...lengthProps }
						notice={ lengthLost && ! end ? message : '' }
						onPick={ ( position ) => {
							setEnd( returnDays[ position ] );
							setLostFor( '' );
							setMessage(
								rangeText( start, returnDays[ position ] )
							);
						} }
						until={ ( position ) =>
							sprintf(
								/* translators: %s: return time or day. */
								__( 'until %s', 'rentpilot' ),
								weekdayText( returnDays[ position ] )
							)
						}
						optionText={ ( position ) =>
							weekdayText( returnDays[ position ] )
						}
						unit={ unit }
						selectLabel={ __( 'Or return on', 'rentpilot' ) }
						error={ moreError }
						onRetry={ () => setRetryMore( ( value ) => value + 1 ) }
						loadingMore={ loadingMore && !! returnDays.length }
						emptyText={
							loadingMonth || loadingMore
								? __( 'Loading return days…', 'rentpilot' )
								: __(
										'No rental length fits from this pickup day. Please choose another day.',
										'rentpilot'
									)
						}
						onLaterDay={ null }
					/>
					{ confirmBar }
				</Step>
			) }

			{ qtySlot &&
				createPortal(
					<>
						<label
							className="screen-reader-text"
							htmlFor={ `${ idPrefix }-qty` }
						>
							{ __( 'Quantity', 'rentpilot' ) }
						</label>
						<input
							id={ `${ idPrefix }-qty` }
							className="input-text qty text"
							type="number"
							name="quantity"
							min="1"
							max={ maxQty }
							step="1"
							value={ qty }
							onChange={ ( event ) =>
								setQty(
									Math.min(
										maxQty,
										Math.max(
											1,
											parseInt(
												event.target.value,
												10
											) || 1
										)
									)
								)
							}
						/>
					</>,
					qtySlot
				) }
			{ capacity <= 1 && (
				<input type="hidden" name="quantity" value="1" />
			) }

			{ extrasStep && (
				<Step
					id="extras"
					number={ hourly ? 4 : 3 }
					title={ __( 'Extras', 'rentpilot' ) }
					open={ extrasOpen }
					summary={ extrasSummary }
					onEdit={ () => {
						if ( hourly ) {
							setTimeDone( true );
						}
						setLengthDone( true );
						setEditing( null );
						focusStep( 'extras' );
					} }
					idPrefix={ idPrefix }
					focus={ focusFor( 'extras' ) }
				>
					<Extras
						extras={ offeredExtras }
						selected={ selectedExtras }
						states={ request ? extraStates : {} }
						qty={ qty }
						loading={ loadingQuote }
						onToggle={ toggleExtra }
						idPrefix={ idPrefix }
					/>
				</Step>
			) }
			{ /* Sent from here, so the chosen extras are kept while their step is closed. */ }
			{ selectedExtras.map( ( key ) => (
				<input
					key={ key }
					type="hidden"
					name="rentpilot_extras[]"
					value={ key }
				/>
			) ) }

			<Summary
				pickup={ pickupText }
				returnBy={ returnText }
				quote={ quote }
				requiredExtras={ requiredExtras }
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
