/**
 * kwawingu/signup view: honeypot check -> consent check -> POST /signup -> "check your email".
 * The visitor's browser talks to this WordPress site only; the site relays to KwaWingu.
 */

/**
 * Build the sign-up payload. Returns { bot: true } when the honeypot is filled,
 * { error: 'email' | 'consent' } when a required answer is missing.
 *
 * @param {HTMLFormElement} form
 * @return {Object}
 */
function kwawinguToursBuildSignupPayload( form ) {
	const hp = form.querySelector( '[name="kwawingu_tours_hp"]' );
	if ( hp && '' !== hp.value ) {
		return { bot: true };
	}
	const email = form.querySelector( '[name="email"]' );
	const value = email ? ( email.value || '' ).trim() : '';
	if ( ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( value ) ) {
		return { error: 'email' };
	}
	const consent = form.querySelector( '[name="consent"]' );
	if ( ! consent || ! consent.checked ) {
		return { error: 'consent' };
	}
	const payload = {
		email: value,
		consent: true,
		language: form.getAttribute( 'data-lang' ) === 'sw' ? 'sw' : 'en',
	};
	const name = form.querySelector( '[name="name"]' );
	if ( name && ( name.value || '' ).trim() !== '' ) {
		payload.name = name.value.trim();
	}
	const guide = form.querySelector( '[name="guide"]' );
	if ( guide && guide.checked ) {
		payload.guide = true;
	}
	const post = ( form.getAttribute( 'data-post' ) || '' ).trim();
	if ( post !== '' ) {
		payload.postId = post;
	}
	return payload;
}

( function () {
	'use strict';

	function i18n( key, fallback ) {
		const p = window.kwawinguToursProxy;
		return ( p && p.i18n && p.i18n[ key ] ) || fallback;
	}

	function init( form ) {
		const status = form.querySelector( '.kwt-signup__status' );

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			const payload = kwawinguToursBuildSignupPayload( form );
			const done = i18n(
				'signupDone',
				'Almost done. Check your email and press the confirm button.'
			);
			if ( payload.bot ) {
				status.textContent = done;
				return;
			}
			if ( payload.error ) {
				status.textContent =
					payload.error === 'consent'
						? i18n(
								'signupConsent',
								'Please tick the box to agree to the emails.'
						  )
						: i18n(
								'signupEmail',
								'Please enter a valid email address.'
						  );
				return;
			}
			const btn = form.querySelector( 'button[type="submit"]' );
			if ( btn ) {
				btn.disabled = true;
			}
			status.textContent = i18n( 'loading', 'Sending' );
			window.kwawinguToursProxy
				.post( '/signup', payload )
				.then( function () {
					form.reset();
					status.textContent = done;
					if ( btn ) {
						btn.disabled = false;
					}
				} )
				.catch( function ( err ) {
					status.textContent =
						( err && err.message ) ||
						i18n(
							'error',
							'Something went wrong. Please try again.'
						);
					if ( btn ) {
						btn.disabled = false;
					}
				} );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		Array.prototype.forEach.call(
			document.querySelectorAll( '.kwt-signup' ),
			init
		);
	} );
} )();

/* Testable exports (ignored in the browser). */
if ( typeof module !== 'undefined' && module.exports ) {
	module.exports = {
		buildSignupPayload: kwawinguToursBuildSignupPayload,
	};
}
