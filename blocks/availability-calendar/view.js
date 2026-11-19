/**
 * kwawingu/availability-calendar view: fetch a month's availability, paint a month grid.
 */

/**
 * Days of a GET /tours/{slug}/availability answer (`{ dates: [...] }`) in the shape
 * the month grid reads: a sold-out or cancelled date shows as 0 seats.
 *
 * @param {Object} res Proxy response.
 * @return {Array<{date:string,availableSeats:number}>}
 */
function kwawinguToursAvailabilityDays( res ) {
	return ( ( res && res.dates ) || [] ).map( function ( d ) {
		var status = String( d.status || 'available' ).toLowerCase();
		return {
			date: String( d.date || '' ),
			availableSeats: status === 'available' ? Number( d.availableSeats || 0 ) : 0
		};
	} );
}

( function () {
	'use strict';
	// English fallbacks; localized names come from window.kwawinguToursProxy.i18n at render time.
	var MONTHS_EN = [ 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ];
	var DOW_EN = [ 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ];

	function months() {
		var m = window.kwawinguToursProxy && window.kwawinguToursProxy.i18n && window.kwawinguToursProxy.i18n.months;
		return ( m && m.length === 12 ) ? m : MONTHS_EN;
	}
	function dow() {
		var d = window.kwawinguToursProxy && window.kwawinguToursProxy.i18n && window.kwawinguToursProxy.i18n.dow;
		return ( d && d.length === 7 ) ? d : DOW_EN;
	}

	function init( root ) {
		var tourSlug = root.getAttribute( 'data-tour' );
		var head = root.querySelector( '.kwt-availcal__head' );
		var gridEl = root.querySelector( '.kwt-availcal__grid' );
		var now = new Date();
		var year = now.getUTCFullYear();
		var month = now.getUTCMonth();
		var departures = [];
		var loaded = {};

		function pad2( n ) { return ( n < 10 ? '0' : '' ) + n; }

		// GET /tours/{slug}/availability?month=YYYY-MM, one month at a time: it applies
		// stop-sell, the operator's minimum notice and agent allotments, which the raw
		// /departures list does not. A key without availability:read falls back to it.
		function load() {
			var key = year + '-' + pad2( month + 1 );
			if ( loaded[ key ] ) { return; }
			loaded[ key ] = true;
			window.kwawinguToursProxy.get( '/availability', { tourSlug: tourSlug, month: key } ).then( function ( res ) {
				departures = departures.concat( kwawinguToursAvailabilityDays( res ) );
				render();
			} ).catch( function () {
				return window.kwawinguToursProxy.get( '/departures', { tourSlug: tourSlug } ).then( function ( res ) {
					departures = departures.concat( ( res && res.data ) || [] );
					render();
				} );
			} ).catch( function () { render(); } );
		}
		render();
		load();

		function header() {
			head.textContent = '';
			var prev = document.createElement( 'button' );
			prev.type = 'button';
			prev.className = 'kwt-availcal__nav';
			prev.textContent = '‹';
			prev.addEventListener( 'click', function () { shift( -1 ); } );
			var title = document.createElement( 'span' );
			title.className = 'kwt-availcal__title';
			title.textContent = months()[ month ] + ' ' + year;
			var next = document.createElement( 'button' );
			next.type = 'button';
			next.className = 'kwt-availcal__nav';
			next.textContent = '›';
			next.addEventListener( 'click', function () { shift( 1 ); } );
			head.appendChild( prev );
			head.appendChild( title );
			head.appendChild( next );
		}

		function shift( delta ) {
			month += delta;
			if ( month < 0 ) { month = 11; year--; }
			if ( month > 11 ) { month = 0; year++; }
			render();
			load();
		}

		function render() {
			header();
			gridEl.textContent = '';
			var grid = window.kwawinguToursBuildMonthGrid( departures, year, month );
			var table = document.createElement( 'table' );
			table.className = 'kwt-availcal__table';
			var headRow = document.createElement( 'tr' );
			dow().forEach( function ( d ) {
				var th = document.createElement( 'th' );
				th.textContent = d;
				headRow.appendChild( th );
			} );
			table.appendChild( headRow );
			grid.weeks.forEach( function ( week ) {
				var tr = document.createElement( 'tr' );
				week.forEach( function ( cell ) {
					var td = document.createElement( 'td' );
					if ( cell ) {
						var dayEl = document.createElement( 'span' );
						dayEl.className = 'kwt-availcal__day';
						dayEl.textContent = String( cell.day );
						td.appendChild( dayEl );
						if ( cell.departures.length ) {
							var seats = cell.departures[ 0 ].availableSeats;
							td.className = ( seats === 0 ) ? 'kwt-availcal__cell is-soldout' : 'kwt-availcal__cell is-open';
							var tag = document.createElement( 'span' );
							tag.className = 'kwt-availcal__seats';
							tag.textContent = ( seats === 0 ) ? window.kwawinguToursProxy.i18n.soldOut : ( seats != null ? seats + '' : '•' );
							td.appendChild( tag );
						}
					}
					tr.appendChild( td );
				} );
				table.appendChild( tr );
			} );
			gridEl.appendChild( table );
		}
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		Array.prototype.forEach.call( document.querySelectorAll( '.kwt-availcal' ), init );
	} );
}() );

/* Testable exports (ignored in the browser). */
if ( typeof module !== 'undefined' && module.exports ) {
	module.exports = { availabilityDays: kwawinguToursAvailabilityDays };
}
