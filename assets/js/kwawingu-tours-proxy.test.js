/**
 * Covers the stale-nonce recovery: a 403 triggers one /nonce refresh + retry.
 * (wp-scripts runs tests in a jsdom environment, so `window` is available.)
 */

const loadProxy = ( nonce ) => {
	window.kwawinguToursProxy = {
		root: '/wp-json/kwawingu/v1',
		nonce,
		i18n: { error: 'err' },
	};
	jest.resetModules();
	require( './kwawingu-tours-proxy.js' );
	return window.kwawinguToursProxy;
};

const jsonResponse = ( ok, status, body ) =>
	Promise.resolve( {
		ok,
		status,
		json: () => Promise.resolve( body ),
	} );

afterEach( () => {
	delete global.fetch;
	delete window.kwawinguToursProxy;
} );

test( 'retries once with a fresh nonce after a 403', async () => {
	const calls = [];
	global.fetch = jest.fn( ( url, opts ) => {
		calls.push( {
			url,
			nonce:
				opts && opts.headers ? opts.headers[ 'X-WP-Nonce' ] : undefined,
		} );
		if ( url.indexOf( '/nonce' ) !== -1 ) {
			return jsonResponse( true, 200, { nonce: 'fresh' } );
		}
		if ( calls.length === 1 ) {
			return jsonResponse( false, 403, { message: 'bad nonce' } );
		}
		return jsonResponse( true, 200, { data: 'ok' } );
	} );

	const proxy = loadProxy( 'stale' );
	const out = await proxy.get( '/search', { q: 'x' } );

	expect( out ).toEqual( { data: 'ok' } );
	// 1) original (stale) → 403, 2) /nonce refresh, 3) retry with fresh nonce.
	expect( calls.length ).toBe( 3 );
	expect( calls[ 0 ].nonce ).toBe( 'stale' );
	expect( calls[ 2 ].nonce ).toBe( 'fresh' );
} );

test( 'does not retry a second time (no infinite loop)', async () => {
	global.fetch = jest.fn( ( url ) => {
		if ( url.indexOf( '/nonce' ) !== -1 ) {
			return jsonResponse( true, 200, { nonce: 'fresh' } );
		}
		return jsonResponse( false, 403, { message: 'still bad' } );
	} );

	const proxy = loadProxy( 'stale' );
	await expect( proxy.get( '/search', {} ) ).rejects.toThrow( 'still bad' );
	// original + nonce + one retry = 3; the retry's 403 is NOT retried again.
	expect( global.fetch.mock.calls.length ).toBe( 3 );
} );

test( 'forwards caller headers (X-Portal-Token) on GET, keeps them on the nonce retry, and never lets them replace the nonce', async () => {
	const calls = [];
	global.fetch = jest.fn( ( url, opts ) => {
		calls.push( { url, headers: ( opts && opts.headers ) || {} } );
		if ( url.indexOf( '/nonce' ) !== -1 ) {
			return jsonResponse( true, 200, { nonce: 'fresh' } );
		}
		if ( calls.length === 1 ) {
			return jsonResponse( false, 403, { message: 'bad nonce' } );
		}
		return jsonResponse( true, 200, { data: { status: 'paid' } } );
	} );

	const proxy = loadProxy( 'stale' );
	const out = await proxy.get( '/booking', { ref: 'KWG-1' }, { 'X-Portal-Token': 'tok-1', 'X-WP-Nonce': 'forged' } );

	expect( out ).toEqual( { data: { status: 'paid' } } );
	expect( calls[ 0 ].headers[ 'X-Portal-Token' ] ).toBe( 'tok-1' );
	expect( calls[ 0 ].headers[ 'X-WP-Nonce' ] ).toBe( 'stale' );
	expect( calls[ 2 ].headers[ 'X-Portal-Token' ] ).toBe( 'tok-1' );
	expect( calls[ 2 ].headers[ 'X-WP-Nonce' ] ).toBe( 'fresh' );
	expect( calls[ 0 ].url ).not.toMatch( /tok-1/ );
} );

test( 'a refusal keeps the REST error code and data (price_changed carries the new quote)', async () => {
	global.fetch = jest.fn( () =>
		jsonResponse( false, 409, {
			code: 'price_changed',
			message: 'The price of this trip has changed.',
			data: { status: 409, quote: { quoteId: 'q-2', totalAmount: 5100, currency: 'USD' } },
		} )
	);
	const proxy = loadProxy( 'n' );
	await expect( proxy.post( '/bookings', {} ) ).rejects.toMatchObject( {
		message: 'The price of this trip has changed.',
		status: 409,
		code: 'price_changed',
		data: { quote: { quoteId: 'q-2' } },
	} );
} );
