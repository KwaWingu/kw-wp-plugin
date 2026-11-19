/**
 * Regression tests for the on-site booking payload — the exact field mapping
 * that was wrong in 1.0 and fixed in 1.1. Guards against a regression to the
 * old {customer, pax} shape.
 */
const {
	buildBookingPayload,
	readBookingRef,
	readPortalUrl,
	readPortalToken,
	bookingLookupRequest,
	paymentReceived,
	idemKey,
	quoteTotal,
	tripChoice,
	buildQuoteBody,
	departureOptions,
	readPaymentUrl,
	quoteId,
} = require( './view' );

describe( 'tripChoice', () => {
	it( 'books a scheduled departure by its id', () => {
		expect( tripChoice( { models: [ 'JOINING', 'PRIVATE' ], departureId: 'D1', date: '2027-01-10' } ) )
			.toEqual( { departureId: 'D1', bookingModel: 'JOINING' } );
	} );

	it( 'books a private tour on the chosen date with its booking model (the API requires both)', () => {
		expect( tripChoice( { models: [ 'PRIVATE', 'CUSTOM' ], defaultModel: 'PRIVATE', date: '2027-01-10' } ) )
			.toEqual( { date: '2027-01-10', bookingModel: 'PRIVATE' } );
		expect( tripChoice( { models: [ 'GROUP' ], date: '2027-01-10' } ) )
			.toEqual( { date: '2027-01-10', bookingModel: 'GROUP' } );
	} );

	it( 'is incomplete without a departure or a date, or for a joining-only tour with a date', () => {
		expect( tripChoice( { models: [ 'PRIVATE' ] } ) ).toBeNull();
		expect( tripChoice( { models: [ 'JOINING' ], date: '2027-01-10' } ) ).toBeNull();
		expect( tripChoice( { models: [ 'PRIVATE' ], date: '10/01/2027' } ) ).toBeNull();
	} );
} );

describe( 'buildQuoteBody', () => {
	it( 'is a QuoteRequest: tour, party, the trip choice and the accommodation level', () => {
		expect( buildQuoteBody( {
			tourSlug: 'kili',
			adults: '2',
			children: 1,
			level: 'Luxury',
			choice: { date: '2027-01-10', bookingModel: 'PRIVATE' },
		} ) ).toEqual( {
			tourSlug: 'kili',
			adults: 2,
			children: 1,
			infants: 0,
			date: '2027-01-10',
			bookingModel: 'PRIVATE',
			accommodationTier: 'Luxury',
		} );
	} );
} );

describe( 'departureOptions', () => {
	it( 'reads /availability dates and drops sold-out, cancelled and full ones', () => {
		const res = { dates: [
			{ date: '2026-12-01', departureId: 'D1', availableSeats: 4, status: 'available', currency: 'USD' },
			{ date: '2026-12-08', departureId: 'D2', availableSeats: 0, status: 'sold_out', currency: 'USD' },
			{ date: '2026-12-15', departureId: 'D3', availableSeats: 6, status: 'cancelled', currency: 'USD' },
		] };
		expect( departureOptions( res ) ).toEqual( [ { id: 'D1', date: '2026-12-01', seats: 4 } ] );
	} );

	it( 'falls back to a /departures page', () => {
		expect( departureOptions( { data: [ { id: 'D9', departureDate: '2027-02-01', availableSeats: 3, status: 'available' } ] } ) )
			.toEqual( [ { id: 'D9', date: '2027-02-01', seats: 3 } ] );
	} );
} );

describe( 'payment intent and quote readers', () => {
	it( 'opens a hosted payment page only for https (Pesapal, DPO, PayPal); a USSD push has none', () => {
		expect( readPaymentUrl( { paymentUrl: 'https://pay.pesapal.com/x', provider: 'PESAPAL' } ) ).toBe( 'https://pay.pesapal.com/x' );
		expect( readPaymentUrl( { paymentUrl: null, provider: 'SNIPPE' } ) ).toBe( '' );
		expect( readPaymentUrl( { paymentUrl: 'javascript:alert(1)' } ) ).toBe( '' );
	} );

	it( 'reads QuoteResult.quoteId', () => {
		expect( quoteId( { quoteId: 'q-1', totalAmount: 10 } ) ).toBe( 'q-1' );
		expect( quoteId( {} ) ).toBe( '' );
	} );
} );

describe( 'buildBookingPayload', () => {
	it( 'maps form values to the real API field names (no customer/pax)', () => {
		const p = buildBookingPayload( {
			tourSlug: 'safari',
			adults: 2,
			children: 1,
			infants: 0,
			firstName: ' Jane ',
			lastName: 'Doe',
			email: 'j@x.com',
			phone: '255700',
			departureId: 'D1',
			idempotencyKey: 'k1',
		} );
		expect( p ).toEqual( {
			tourSlug: 'safari',
			adults: 2,
			children: 1,
			infants: 0,
			guestFirstName: 'Jane',
			guestLastName: 'Doe',
			guestEmail: 'j@x.com',
			guestPhone: '255700',
			idempotencyKey: 'k1',
			departureId: 'D1',
		} );
		expect( p.customer ).toBeUndefined();
		expect( p.pax ).toBeUndefined();
	} );

	it( 'carries the quoteId, the open date, its booking model and the level', () => {
		const p = buildBookingPayload( {
			tourSlug: 'kili',
			adults: 2,
			firstName: 'A',
			lastName: 'B',
			email: 'e',
			phone: 'p',
			date: '2027-01-10',
			bookingModel: 'PRIVATE',
			level: 'Mid-range',
			quoteId: 'q-1',
			idempotencyKey: 'k',
		} );
		expect( p.quoteId ).toBe( 'q-1' );
		expect( p.date ).toBe( '2027-01-10' );
		expect( p.bookingModel ).toBe( 'PRIVATE' );
		expect( p.accommodationTier ).toBe( 'Mid-range' );
		expect( p.departureId ).toBeUndefined();
	} );

	it( 'omits departureId when empty and defaults adults to 1', () => {
		const p = buildBookingPayload( {
			tourSlug: 'x',
			firstName: 'A',
			lastName: 'B',
			email: 'e',
			phone: 'p',
		} );
		expect( p.departureId ).toBeUndefined();
		expect( p.adults ).toBe( 1 );
		expect( p.children ).toBe( 0 );
		expect( p.infants ).toBe( 0 );
	} );

	it( 'generates an idempotency key of at most 30 chars', () => {
		const p = buildBookingPayload( { tourSlug: 'x' } );
		expect( typeof p.idempotencyKey ).toBe( 'string' );
		expect( p.idempotencyKey.length ).toBeGreaterThan( 0 );
		expect( p.idempotencyKey.length ).toBeLessThanOrEqual( 30 );
	} );
} );

describe( 'idemKey', () => {
	it( 'is <= 30 chars', () => {
		expect( idemKey().length ).toBeLessThanOrEqual( 30 );
	} );
} );

describe( 'response readers', () => {
	it( 'reads the ref from booking.ref / bookingReference / res.ref', () => {
		expect( readBookingRef( { booking: { ref: 'R1' } } ) ).toBe( 'R1' );
		expect( readBookingRef( { data: { booking: { bookingReference: 'R2' } } } ) ).toBe( 'R2' );
		expect( readBookingRef( { ref: 'R3' } ) ).toBe( 'R3' );
		expect( readBookingRef( {} ) ).toBe( '' );
	} );

	it( 'reads the portal URL from res or booking', () => {
		expect( readPortalUrl( { portalUrl: 'https://p' } ) ).toBe( 'https://p' );
		expect( readPortalUrl( { data: { portalUrl: 'https://d' } } ) ).toBe( 'https://d' );
		expect( readPortalUrl( { booking: { portalUrl: 'https://b' } } ) ).toBe( 'https://b' );
		expect( readPortalUrl( {} ) ).toBe( '' );
	} );

	it( 'reads the portal token from BookingResult.portalToken (top level, data, or booking)', () => {
		expect( readPortalToken( { booking: { ref: 'R1' }, portalToken: 'tok-1' } ) ).toBe( 'tok-1' );
		expect( readPortalToken( { data: { booking: { ref: 'R1' }, portalToken: 'tok-2' } } ) ).toBe( 'tok-2' );
		expect( readPortalToken( { booking: { ref: 'R1', portalToken: 'tok-3' } } ) ).toBe( 'tok-3' );
		expect( readPortalToken( { booking: { ref: 'R1' } } ) ).toBe( '' );
		expect( readPortalToken( undefined ) ).toBe( '' );
	} );
} );

describe( 'bookingLookupRequest (post-booking status poll)', () => {
	it( 'sends the portal token as the X-Portal-Token header and never in the query string', () => {
		const r = bookingLookupRequest( 'KWG-1', 'tok-1' );
		expect( r.headers ).toEqual( { 'X-Portal-Token': 'tok-1' } );
		expect( r.params ).toEqual( { ref: 'KWG-1' } );
		expect( JSON.stringify( r.params ) ).not.toMatch( /tok-1/ );
	} );

	it( 'returns null without a token — the proxy refuses tokenless lookups, so no poll starts', () => {
		expect( bookingLookupRequest( 'KWG-1', '' ) ).toBeNull();
	} );
} );

describe( 'quoteTotal', () => {
	it( 'reads totalAmount + currency from the Quote schema (never "TZS 0")', () => {
		expect( quoteTotal( { totalAmount: 4900000, baseAmount: 4900000, currency: 'TZS' } ) )
			.toBe( 'TZS ' + ( 4900000 ).toLocaleString() );
		expect( quoteTotal( { data: { totalAmount: 1200, currency: 'USD' } } ) ).toBe( 'USD ' + ( 1200 ).toLocaleString() );
	} );
} );

describe( 'paymentReceived (when the poll may stop)', () => {
	it( 'is false for a freshly created booking: CONFIRMED with the whole total still due', () => {
		expect( paymentReceived( { status: 'CONFIRMED', totalAmountMinor: 2450000, balanceAmountMinor: 2450000, totalAmount: 2450000, balanceAmount: 2450000 } ) ).toBe( false );
	} );

	it( 'is true once the balance drops below the total (deposit or full payment), on the exact minor units', () => {
		expect( paymentReceived( { status: 'CONFIRMED', totalAmountMinor: 2450000, balanceAmountMinor: 1450000 } ) ).toBe( true );
		expect( paymentReceived( { status: 'CONFIRMED', totalAmountMinor: 2450000, balanceAmountMinor: 0 } ) ).toBe( true );
	} );

	it( 'falls back to the decimal pair, then to a paid/completed status of any case', () => {
		expect( paymentReceived( { status: 'CONFIRMED', totalAmount: 100.5, balanceAmount: 50.25 } ) ).toBe( true );
		expect( paymentReceived( { status: 'COMPLETED' } ) ).toBe( true );
		expect( paymentReceived( { paymentStatus: 'paid' } ) ).toBe( true );
		expect( paymentReceived( { status: 'CONFIRMED' } ) ).toBe( false );
		expect( paymentReceived( undefined ) ).toBe( false );
	} );
} );
