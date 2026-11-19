/**
 * kwawingu/booking view: pick a departure or a start date -> live quote (quoteId)
 * -> create the booking with that quoteId -> start payment through the operator's
 * gateway (USSD push, or its hosted page) -> poll until paid -> link to the portal.
 */
function kwawinguToursMoney( n, currency ) {
	return ( currency || '' ) + ' ' + ( Number( n ) || 0 ).toLocaleString();
}

/**
 * The party total of a POST /quote response, formatted in its own currency.
 *
 * The Quote schema names it `totalAmount` (with `currency`); the previous
 * `total || perPersonTotal` chain matched nothing and always showed "TZS 0".
 *
 * @param {Object} res Proxy response (`{ data: Quote }` or the quote itself).
 * @return {string} e.g. "TZS 4,900,000".
 */
function kwawinguToursQuoteTotal( res ) {
	var data = ( res && res.data ) || res || {};
	var amount = data.totalAmount != null ? data.totalAmount : ( data.total || 0 );
	return kwawinguToursMoney( amount, data.currency );
}

/** The quoteId of a POST /quote response (QuoteResult.quoteId), or ''. */
function kwawinguToursQuoteId( res ) {
	var data = ( res && res.data ) || res || {};
	return data.quoteId ? String( data.quoteId ) : '';
}

/** ≤30-char idempotency key, one per booking attempt. */
function kwawinguToursIdemKey() {
	return ( 'wp-' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 8 ) ).slice( 0, 30 );
}

/**
 * Which trip the guest has chosen, in the API's terms.
 *
 * A scheduled departure is booked by its id (JOINING). Without one, a PRIVATE or
 * GROUP tour is booked on a date the guest picks, and the API then needs both the
 * `date` and the `bookingModel` (it refuses "tourSlug, date and bookingModel are
 * required without a departure").
 *
 * @param {Object} v { models: string[], defaultModel, departureId, date }.
 * @return {?Object} { departureId } | { date, bookingModel } | null when incomplete.
 */
function kwawinguToursTripChoice( v ) {
	v = v || {};
	if ( v.departureId ) {
		var picked = { departureId: v.departureId };
		if ( ( v.models || [] ).indexOf( 'JOINING' ) !== -1 ) {
			picked.bookingModel = 'JOINING';
		}
		return picked;
	}
	if ( ! v.date || ! /^\d{4}-\d{2}-\d{2}$/.test( v.date ) ) {
		return null;
	}
	var models = v.models || [];
	var model = '';
	if ( ( v.defaultModel === 'PRIVATE' || v.defaultModel === 'GROUP' ) && models.indexOf( v.defaultModel ) !== -1 ) {
		model = v.defaultModel;
	} else if ( models.indexOf( 'PRIVATE' ) !== -1 ) {
		model = 'PRIVATE';
	} else if ( models.indexOf( 'GROUP' ) !== -1 ) {
		model = 'GROUP';
	}
	return model ? { date: v.date, bookingModel: model } : null;
}

/**
 * The POST /quote body (QuoteRequest) for the current form state.
 *
 * @param {Object} v { tourSlug, adults, children, infants, level, choice }.
 * @return {Object}
 */
function kwawinguToursBuildQuoteBody( v ) {
	var body = {
		tourSlug: v.tourSlug,
		adults: Number( v.adults ) || 1,
		children: Number( v.children ) || 0,
		infants: Number( v.infants ) || 0
	};
	var choice = v.choice || {};
	[ 'departureId', 'date', 'bookingModel' ].forEach( function ( k ) {
		if ( choice[ k ] ) { body[ k ] = choice[ k ]; }
	} );
	if ( v.level ) {
		body.accommodationTier = v.level;
	}
	return body;
}

/**
 * Build the create-booking payload in the EXACT shape the KwaWingu API expects:
 * the quote fields plus the lead guest, and the quoteId the guest accepted, so the
 * booking charges that total or refuses with 409 price_changed.
 *
 * @param {Object} v - collected form values (tourSlug, adults, children, infants,
 *                      firstName, lastName, email, phone, departureId?, date?,
 *                      bookingModel?, level?, quoteId?, idempotencyKey?).
 */
function kwawinguToursBuildBookingPayload( v ) {
	var payload = {
		tourSlug: v.tourSlug,
		adults: Number( v.adults ) || 1,
		children: Number( v.children ) || 0,
		infants: Number( v.infants ) || 0,
		guestFirstName: ( v.firstName || '' ).trim(),
		guestLastName: ( v.lastName || '' ).trim(),
		guestEmail: ( v.email || '' ).trim(),
		guestPhone: ( v.phone || '' ).trim(),
		idempotencyKey: v.idempotencyKey || kwawinguToursIdemKey()
	};
	if ( v.departureId ) {
		payload.departureId = v.departureId;
	}
	if ( v.date ) {
		payload.date = v.date;
	}
	if ( v.bookingModel ) {
		payload.bookingModel = v.bookingModel;
	}
	if ( v.level ) {
		payload.accommodationTier = v.level;
	}
	if ( v.quoteId ) {
		payload.quoteId = v.quoteId;
	}
	return payload;
}

/**
 * Bookable departures from GET /tours/{slug}/availability (`{ dates: [...] }`),
 * which already leaves out stop-sell dates and those inside the operator's minimum
 * notice. A `/departures` page (`{ data: [...] }`) is read too, as the fallback.
 *
 * @param {Object} res Proxy response.
 * @return {Array<{id:string,date:string,seats:?number}>}
 */
function kwawinguToursDepartureOptions( res ) {
	var rows = ( res && ( res.dates || res.data ) ) || [];
	var out = [];
	rows.forEach( function ( d ) {
		var id = d.departureId || d.id || '';
		var status = String( d.status || 'available' ).toLowerCase();
		if ( ! id || status === 'sold_out' || status === 'cancelled' ) {
			return;
		}
		var seats = d.availableSeats != null ? Number( d.availableSeats ) : null;
		if ( seats === 0 ) {
			return;
		}
		out.push( { id: id, date: String( d.date || d.departureDate || '' ), seats: seats } );
	} );
	return out;
}

/** Extract the booking ref from the create-booking response (shape varies). */
function kwawinguToursReadBookingRef( res ) {
	var booking = ( res && ( res.booking || ( res.data && res.data.booking ) ) ) || res || {};
	return booking.ref || booking.bookingReference || ( res && res.ref ) || '';
}

/** Extract the guest portal URL from the create-booking response. */
function kwawinguToursReadPortalUrl( res ) {
	var booking = ( res && ( res.booking || ( res.data && res.data.booking ) ) ) || {};
	return ( res && ( res.portalUrl || ( res.data && res.data.portalUrl ) ) ) || booking.portalUrl || '';
}

/**
 * Extract the guest portal token from the create-booking response
 * (`BookingResult.portalToken` — a per-booking secret, not recoverable later).
 */
function kwawinguToursReadPortalToken( res ) {
	var booking = ( res && ( res.booking || ( res.data && res.data.booking ) ) ) || {};
	return ( res && ( res.portalToken || ( res.data && res.data.portalToken ) ) ) || booking.portalToken || '';
}

/**
 * The hosted payment page of a PaymentIntent, when the operator's gateway has one.
 *
 * Snippe answers a mobile-money USSD push with `paymentUrl: null` (the guest approves
 * on the phone); Pesapal, DPO and PayPal answer with a page the guest must open.
 * Only an https URL is returned, never a javascript:/data: URI.
 *
 * @param {Object} res PaymentIntent (or `{ data: PaymentIntent }`).
 * @return {string}
 */
function kwawinguToursReadPaymentUrl( res ) {
	var data = ( res && res.data ) || res || {};
	var url = data.paymentUrl ? String( data.paymentUrl ) : '';
	return /^https:\/\//i.test( url ) ? url : '';
}

/**
 * Whether a BookingDetail shows that money has arrived.
 *
 * The API's `status` is the booking lifecycle (INQUIRY, QUOTE, CONFIRMED, ON_TRIP,
 * COMPLETED, CANCELLED — upper case) and a booking is CONFIRMED the moment it is
 * created, before any payment, so it cannot mean "paid". What can: the balance
 * dropping below the total. `*Minor` are exact integers and are preferred; the
 * decimal pair is the fallback for an older payload; a lower-cased status of
 * paid/completed is the last resort when no amounts are present at all.
 *
 * @param {Object} data BookingDetail (the `data` of a lookup response, or the response).
 * @return {boolean}
 */
function kwawinguToursPaymentReceived( data ) {
	data = data || {};
	var pairs = [ [ data.totalAmountMinor, data.balanceAmountMinor ], [ data.totalAmount, data.balanceAmount ] ];
	for ( var i = 0; i < pairs.length; i++ ) {
		var total = Number( pairs[ i ][ 0 ] ), balance = Number( pairs[ i ][ 1 ] );
		if ( pairs[ i ][ 0 ] != null && pairs[ i ][ 1 ] != null && ! isNaN( total ) && ! isNaN( balance ) ) {
			return total > 0 && balance < total;
		}
	}
	var st = String( data.paymentStatus || data.status || '' ).toLowerCase();
	return st === 'paid' || st === 'completed';
}

/**
 * The proxy request that looks a booking up while polling for payment.
 *
 * The guest is identified only by the `X-Portal-Token` header — the per-booking
 * secret from the create response, which the API validates server-side. The
 * proxy refuses tokenless lookups (403), so without a token this returns null
 * and the caller must not poll.
 *
 * @param {string} ref   Booking reference.
 * @param {string} token Portal token, or '' when none was issued.
 * @return {?{params: Object, headers: Object}} Arguments for the '/booking' get, or null.
 */
function kwawinguToursBookingLookupRequest( ref, token ) {
	if ( ! token ) {
		return null;
	}
	return { params: { ref: ref }, headers: { 'X-Portal-Token': token } };
}

( function () {
	'use strict';

	function i18n( key ) {
		var t = window.kwawinguToursProxy && window.kwawinguToursProxy.i18n;
		return ( t && t[ key ] ) || '';
	}

	function init( form ) {
		var proxy = window.kwawinguToursProxy;
		var status = form.querySelector( '.kwt-booking__status' );
		var priceEl = form.querySelector( '.kwt-booking__price' );
		var select = form.querySelector( '.kwt-booking__departure' );
		var dateEl = form.querySelector( '.kwt-booking__date' );
		var levelEl = form.querySelector( '.kwt-booking__level' );
		var tourSlug = form.getAttribute( 'data-tour' );
		var models = ( form.getAttribute( 'data-models' ) || '' ).split( ' ' ).filter( Boolean );
		var defaultModel = form.getAttribute( 'data-default-model' ) || '';
		var quote = { id: '', key: '' };
		var attempt = { key: '', state: '' };

		if ( dateEl ) {
			dateEl.min = new Date().toISOString().slice( 0, 10 );
		}

		function pax() {
			return {
				adults: Number( form.adults.value ) || 1,
				children: Number( form.children.value ) || 0,
				infants: Number( form.infants.value ) || 0
			};
		}

		function choice() {
			return kwawinguToursTripChoice( {
				models: models,
				defaultModel: defaultModel,
				departureId: select ? select.value : '',
				date: dateEl ? dateEl.value : ''
			} );
		}

		function quoteBody() {
			var p = pax();
			return kwawinguToursBuildQuoteBody( {
				tourSlug: tourSlug,
				adults: p.adults,
				children: p.children,
				infants: p.infants,
				level: levelEl ? levelEl.value : '',
				choice: choice() || {}
			} );
		}

		// 1. Bookable departures: /availability first (stop-sell and minimum notice
		// applied), /departures as the fallback for a key without availability:read.
		function fillDepartures( items ) {
			items.forEach( function ( d ) {
				var opt = document.createElement( 'option' );
				opt.value = d.id;
				opt.textContent = d.date + ( d.seats != null ? ' (' + d.seats + ')' : '' );
				select.appendChild( opt );
			} );
		}
		if ( select ) {
			proxy.get( '/availability', { tourSlug: tourSlug } ).then( function ( res ) {
				fillDepartures( kwawinguToursDepartureOptions( res ) );
			} ).catch( function () {
				return proxy.get( '/departures', { tourSlug: tourSlug } ).then( function ( res ) {
					fillDepartures( kwawinguToursDepartureOptions( res ) );
				} );
			} ).catch( function () { /* leave the select with just the placeholder */ } );
		}

		// 2. Live price (and the quoteId the booking will hold the guest to).
		function refreshPrice() {
			quote.id = '';
			if ( select && dateEl ) {
				// A departure and an own date are alternatives: the last one touched wins.
				if ( this === select && select.value ) { dateEl.value = ''; }
				if ( this === dateEl && dateEl.value ) { select.value = ''; }
			}
			if ( ! choice() ) {
				priceEl.textContent = '';
				return;
			}
			var body = quoteBody();
			var key = JSON.stringify( body );
			quote.key = key;
			priceEl.textContent = i18n( 'loading' );
			proxy.post( '/quote', body ).then( function ( res ) {
				if ( quote.key !== key ) { return; } // a newer change is being priced
				quote.id = kwawinguToursQuoteId( res );
				priceEl.textContent = i18n( 'total' ) + ' ' + kwawinguToursQuoteTotal( res );
			} ).catch( function ( err ) {
				if ( quote.key === key ) { priceEl.textContent = ( err && err.message ) || ''; }
			} );
		}
		[ select, dateEl, levelEl, form.adults, form.children, form.infants ].forEach( function ( el ) {
			if ( el ) { el.addEventListener( 'change', refreshPrice ); }
		} );

		// 3. Submit: create the booking at the quoted price, then pay + poll.
		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var picked = choice();
			if ( ! picked ) {
				status.textContent = i18n( 'chooseDate' );
				return;
			}
			status.textContent = i18n( 'loading' );
			var phone = form.phone.value.trim();
			var p = pax();
			var values = {
				tourSlug: tourSlug,
				adults: p.adults,
				children: p.children,
				infants: p.infants,
				firstName: form.firstName.value,
				lastName: form.lastName.value,
				email: form.email.value.trim(),
				phone: phone,
				departureId: picked.departureId || '',
				date: picked.date || '',
				bookingModel: picked.bookingModel || '',
				level: levelEl ? levelEl.value : '',
				quoteId: quote.id
			};
			// One key per attempt: a retry of the same booking (double click, a network
			// drop, the stale-nonce retry) is answered with the booking already made.
			var state = JSON.stringify( values );
			if ( attempt.state !== state ) {
				attempt = { key: kwawinguToursIdemKey(), state: state };
			}
			values.idempotencyKey = attempt.key;
			var payload = kwawinguToursBuildBookingPayload( values );

			proxy.post( '/bookings', payload, { 'Idempotency-Key': attempt.key } ).then( function ( res ) {
				var ref = kwawinguToursReadBookingRef( res );
				var portalUrl = kwawinguToursReadPortalUrl( res );
				var portalToken = kwawinguToursReadPortalToken( res );
				if ( ! ref ) { throw new Error( i18n( 'error' ) ); }
				// The proxy requires the portal token on /payment-intent and /booking:
				// it proves this browser owns this booking before any intent is created.
				return proxy.post( '/payment-intent', { ref: ref, phone: phone }, { 'X-Portal-Token': portalToken } ).then( function ( intent ) {
					var payUrl = kwawinguToursReadPaymentUrl( intent );
					status.textContent = '';
					if ( payUrl ) {
						// Pesapal, DPO or PayPal: the guest pays on the gateway's own page.
						var a = document.createElement( 'a' );
						a.href = payUrl;
						a.className = 'kwt-btn';
						a.textContent = i18n( 'continueToPayment' );
						status.appendChild( a );
						window.location.assign( payUrl );
						return;
					}
					status.textContent = i18n( 'checkPhone' );
					poll( ref, { token: portalToken }, portalUrl, 0 );
				} );
			} ).catch( function ( err ) {
				// 409 price_changed: show the new total and hold the guest to it on resubmit.
				if ( err && err.data && err.data.quote && err.data.quote.quoteId ) {
					quote.id = String( err.data.quote.quoteId );
					priceEl.textContent = i18n( 'total' ) + ' ' + kwawinguToursMoney( err.data.quote.totalAmount, err.data.quote.currency );
				}
				status.textContent = ( err && err.message ) || i18n( 'error' );
			} );
		} );

		function poll( ref, guest, portalUrl, tries ) {
			if ( tries > 40 ) { return; }
			var lookup = kwawinguToursBookingLookupRequest( ref, guest.token );
			if ( ! lookup ) { return; }
			setTimeout( function () {
				proxy.get( '/booking', lookup.params, lookup.headers ).then( function ( res ) {
					var data = res && res.data ? res.data : res;
					if ( kwawinguToursPaymentReceived( data ) ) {
						status.textContent = '';
						var msg = document.createElement( 'span' );
						msg.textContent = i18n( 'paymentReceived' ) + ' ';
						status.appendChild( msg );
						// Only link https URLs — never a javascript:/data: URI, even if the API is compromised.
						if ( portalUrl && /^https:\/\//i.test( portalUrl ) ) {
							var a = document.createElement( 'a' );
							a.href = portalUrl;
							a.textContent = i18n( 'manageBooking' );
							status.appendChild( a );
						}
					} else {
						poll( ref, guest, portalUrl, tries + 1 );
					}
				} ).catch( function () { poll( ref, guest, portalUrl, tries + 1 ); } );
			}, 5000 );
		}
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		Array.prototype.forEach.call( document.querySelectorAll( 'form.kwt-booking' ), init );
	} );
} )();

/* Testable exports (ignored in the browser). */
if ( typeof module !== 'undefined' && module.exports ) {
	module.exports = {
		buildBookingPayload: kwawinguToursBuildBookingPayload,
		buildQuoteBody: kwawinguToursBuildQuoteBody,
		tripChoice: kwawinguToursTripChoice,
		departureOptions: kwawinguToursDepartureOptions,
		readBookingRef: kwawinguToursReadBookingRef,
		readPortalUrl: kwawinguToursReadPortalUrl,
		readPortalToken: kwawinguToursReadPortalToken,
		readPaymentUrl: kwawinguToursReadPaymentUrl,
		quoteId: kwawinguToursQuoteId,
		bookingLookupRequest: kwawinguToursBookingLookupRequest,
		paymentReceived: kwawinguToursPaymentReceived,
		idemKey: kwawinguToursIdemKey,
		money: kwawinguToursMoney,
		quoteTotal: kwawinguToursQuoteTotal
	};
}
