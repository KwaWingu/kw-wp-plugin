/**
 * KwaWingu proxy client. Same-origin fetch to /wp-json/kwawingu/v1/* with the
 * REST nonce. No keys here — the server proxy holds them.
 *
 * On a 403 (stale nonce — common on full-page-cached sites where the nonce is
 * baked into cached HTML and expires), it mints a fresh nonce from the public
 * /nonce endpoint and retries the request ONCE. POST /bookings carries an
 * idempotencyKey, so a retried create is deduplicated by the API.
 */
( function () {
	'use strict';
	var cfg = window.kwawinguToursProxy || {};

	function build( method, path, dataOrParams, headers ) {
		var url = cfg.root + path;
		var opts = { method: method, headers: { 'X-WP-Nonce': cfg.nonce } };
		// Caller headers (e.g. X-Portal-Token) never override the nonce.
		Object.keys( headers || {} ).forEach( function ( k ) {
			if ( 'X-WP-Nonce' !== k ) { opts.headers[ k ] = headers[ k ]; }
		} );
		if ( 'GET' === method && dataOrParams ) {
			var qs = Object.keys( dataOrParams ).map( function ( k ) {
				return encodeURIComponent( k ) + '=' + encodeURIComponent( dataOrParams[ k ] );
			} ).join( '&' );
			if ( qs ) { url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + qs; }
		} else if ( dataOrParams ) {
			opts.headers['Content-Type'] = 'application/json';
			opts.body = JSON.stringify( dataOrParams );
		}
		return { url: url, opts: opts };
	}

	function refreshNonce() {
		return fetch( cfg.root + '/nonce' ).then( function ( r ) {
			return r.json();
		} ).then( function ( b ) {
			if ( b && b.nonce ) { cfg.nonce = b.nonce; }
			return cfg.nonce;
		} );
	}

	function req( method, path, dataOrParams, retried, headers ) {
		var r = build( method, path, dataOrParams, headers );
		return fetch( r.url, r.opts ).then( function ( resp ) {
			if ( 403 === resp.status && ! retried ) {
				// Stale nonce (likely a cached page) — mint a fresh one and retry once.
				return refreshNonce().then( function () {
					return req( method, path, dataOrParams, true, headers );
				} );
			}
			return resp.json().then( function ( body ) {
				if ( ! resp.ok ) {
					// Keep the REST error's code and data: a 409 price_changed carries the
					// re-priced quote in data.quote.
					var err = new Error( ( body && body.message ) || cfg.i18n.error );
					err.status = resp.status;
					err.code = ( body && body.code ) || '';
					err.data = ( body && body.data ) || {};
					throw err;
				}
				return body;
			} );
		} );
	}

	cfg.get = function ( path, params, headers ) { return req( 'GET', path, params, false, headers ); };
	cfg.post = function ( path, body, headers ) { return req( 'POST', path, body, false, headers ); };
	window.kwawinguToursProxy = cfg;
} )();
