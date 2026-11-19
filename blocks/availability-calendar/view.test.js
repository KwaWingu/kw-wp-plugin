/**
 * The calendar reads GET /tours/{slug}/availability (`{ dates: [...] }`).
 */
const { availabilityDays } = require( './view' );

describe( 'availabilityDays', () => {
	it( 'maps availability dates onto the grid shape; sold out and cancelled read as 0 seats', () => {
		expect( availabilityDays( { dates: [
			{ date: '2026-12-01', departureId: 'D1', availableSeats: 5, status: 'available', currency: 'USD' },
			{ date: '2026-12-08', departureId: 'D2', availableSeats: 3, status: 'sold_out', currency: 'USD' },
			{ date: '2026-12-15', departureId: 'D3', availableSeats: 6, status: 'cancelled', currency: 'USD' },
		] } ) ).toEqual( [
			{ date: '2026-12-01', availableSeats: 5 },
			{ date: '2026-12-08', availableSeats: 0 },
			{ date: '2026-12-15', availableSeats: 0 },
		] );
	} );

	it( 'is empty for an empty or unexpected answer', () => {
		expect( availabilityDays( { dates: [] } ) ).toEqual( [] );
		expect( availabilityDays( null ) ).toEqual( [] );
	} );
} );
