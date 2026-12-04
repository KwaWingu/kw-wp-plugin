/**
 * Unit tests for the sign-up payload builder (honeypot, email, consent, optional fields).
 */
const { buildSignupPayload } = require( './view' );

function makeForm( fields, attrs ) {
	const a = Object.assign( { 'data-lang': 'en', 'data-post': '' }, attrs );
	return {
		getAttribute( n ) {
			return a[ n ];
		},
		querySelector( selector ) {
			const m = /\[name="([^"]+)"\]/.exec( selector );
			return m && fields[ m[ 1 ] ] ? fields[ m[ 1 ] ] : null;
		},
	};
}

describe( 'buildSignupPayload', function () {
	it( 'treats a filled honeypot as a bot', function () {
		expect(
			buildSignupPayload(
				makeForm( {
					kwawingu_tours_hp: { value: 'x' },
					email: { value: 'a@b.co' },
					consent: { checked: true },
				} )
			)
		).toEqual( { bot: true } );
	} );

	it( 'needs a valid email and the consent box', function () {
		expect(
			buildSignupPayload(
				makeForm( {
					email: { value: 'nope' },
					consent: { checked: true },
				} )
			)
		).toEqual( { error: 'email' } );
		expect(
			buildSignupPayload(
				makeForm( {
					email: { value: 'a@b.co' },
					consent: { checked: false },
				} )
			)
		).toEqual( { error: 'consent' } );
	} );

	it( 'sends email, consent, language, name, guide and the synced post', function () {
		const p = buildSignupPayload(
			makeForm(
				{
					email: { value: ' a@b.co ' },
					consent: { checked: true },
					name: { value: 'Amina' },
					guide: { checked: true },
				},
				{
					'data-lang': 'sw',
					'data-post': '00000000-0000-0000-0000-0000000000b6',
				}
			)
		);
		expect( p ).toEqual( {
			email: 'a@b.co',
			consent: true,
			language: 'sw',
			name: 'Amina',
			guide: true,
			postId: '00000000-0000-0000-0000-0000000000b6',
		} );
	} );
} );
