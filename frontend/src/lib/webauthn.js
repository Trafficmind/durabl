import { __ } from 'lib/i18n';

/**
 * The browser half of a WebAuthn ceremony: the two encodings, and what the
 * authenticator's refusals mean to a person.
 *
 * `navigator.credentials` speaks `ArrayBuffer`; the REST surface speaks base64url.
 * Everything here is that translation plus error copy — no React, no fetch, so the
 * whole file is testable without a DOM.
 *
 * Newer browsers ship `PublicKeyCredential.parseCreationOptionsFromJSON()` and
 * `toJSON()`, which would replace most of this — they are deliberately not used:
 * Safari only gained them in 17.4 and Firefox later still, so relying on them would
 * silently narrow which browsers can register a passkey at all.
 */

/** Whether this browser can run a ceremony at all. */
export const passkeysSupported = () =>
	typeof window !== 'undefined' &&
	!! window.PublicKeyCredential &&
	!! window.navigator?.credentials?.create &&
	!! window.navigator?.credentials?.get;

/**
 * Whether the page is in a secure context, the precondition WebAuthn has beyond
 * support. Checked separately because the two fail for different reasons and the
 * fix for one is not the fix for the other — plain HTTP needs a certificate, not a
 * newer browser.
 */
export const secureContext = () =>
	typeof window === 'undefined' || !! window.isSecureContext;

/**
 * @param {string} value Base64url, unpadded, as the REST surface sends it.
 * @return {Uint8Array} The bytes it encodes.
 */
export const fromBase64Url = ( value ) => {
	const padded = String( value ).replace( /-/g, '+' ).replace( /_/g, '/' );
	const binary = window.atob(
		padded + '='.repeat( ( 4 - ( padded.length % 4 ) ) % 4 )
	);
	const bytes = new Uint8Array( binary.length );

	for ( let i = 0; i < binary.length; i++ ) {
		bytes[ i ] = binary.charCodeAt( i );
	}

	return bytes;
};

/**
 * @param {ArrayBuffer|Uint8Array} buffer
 * @return {string} Base64url, unpadded — the only spelling the backend accepts.
 */
export const toBase64Url = ( buffer ) => {
	const bytes = new Uint8Array( buffer );
	let binary = '';

	for ( let i = 0; i < bytes.length; i++ ) {
		binary += String.fromCharCode( bytes[ i ] );
	}

	return window
		.btoa( binary )
		.replace( /\+/g, '-' )
		.replace( /\//g, '_' )
		.replace( /=+$/, '' );
};

/**
 * Registration options as `navigator.credentials.create()` wants them: the three
 * fields the server sends base64url-encoded become buffers, everything else is
 * passed through untouched so a future option needs no change here.
 *
 * @param {Object} options The `options` object from `POST …/registration`.
 * @return {Object} `PublicKeyCredentialCreationOptions`.
 */
export const creationOptionsFrom = ( options ) => ( {
	...options,
	challenge: fromBase64Url( options.challenge ),
	user: {
		...options.user,
		id: fromBase64Url( options.user.id ),
	},
	excludeCredentials: ( options.excludeCredentials ?? [] ).map(
		( credential ) => ( {
			...credential,
			id: fromBase64Url( credential.id ),
		} )
	),
} );

/**
 * Sign-in options as `navigator.credentials.get()` wants them.
 *
 * @param {Object} options The `options` object from the login begin call.
 * @return {Object} `PublicKeyCredentialRequestOptions`.
 */
export const requestOptionsFrom = ( options ) => ( {
	...options,
	challenge: fromBase64Url( options.challenge ),
	allowCredentials: ( options.allowCredentials ?? [] ).map(
		( credential ) => ( {
			...credential,
			id: fromBase64Url( credential.id ),
		} )
	),
} );

/**
 * A credential as the REST surface reads it.
 *
 * Both ceremonies produce the same envelope with a different `response`, so one
 * function serialises both — the fields of the one that did not happen are simply
 * absent. `transports` is lifted out of the response because that is where the
 * backend stores it, and `getTransports()` is optional: a browser without it sends
 * nothing rather than failing.
 *
 * @param {Object} credential The `PublicKeyCredential` the browser returned.
 * @return {Object} JSON-safe payload.
 */
export const credentialToJson = ( credential ) => {
	const response = credential.response ?? {};

	const payload = {
		id: credential.id,
		rawId: toBase64Url( credential.rawId ),
		type: credential.type,
		response: {
			clientDataJSON: toBase64Url( response.clientDataJSON ),
		},
	};

	if ( response.attestationObject ) {
		payload.response.attestationObject = toBase64Url(
			response.attestationObject
		);
		payload.transports =
			'function' === typeof response.getTransports
				? response.getTransports()
				: [];
	}

	if ( response.authenticatorData ) {
		payload.response.authenticatorData = toBase64Url(
			response.authenticatorData
		);
		payload.response.signature = toBase64Url( response.signature );
		// Null for a credential the authenticator did not store an account with.
		// The backend refuses that, but it must be able to say so itself.
		payload.response.userHandle = response.userHandle
			? toBase64Url( response.userHandle )
			: '';
	}

	return payload;
};

/**
 * What to tell the person when the browser refuses.
 *
 * `null` means "say nothing": `NotAllowedError` is what a cancelled prompt and a
 * timed-out one both raise, and the person who just dismissed the dialog does not
 * need to be told they dismissed it.
 *
 * @param {Error} error The rejection from `create()`/`get()`.
 * @return {?string} A sentence, or null when the refusal speaks for itself.
 */
export const describeCeremonyError = ( error ) => {
	const name = error?.name ?? '';

	if ( 'NotAllowedError' === name ) {
		return null;
	}

	if ( 'InvalidStateError' === name ) {
		return __( 'This device already has a passkey for this site' );
	}

	if ( 'SecurityError' === name ) {
		return __(
			'This site’s address does not allow passkeys. It must be served over HTTPS.'
		);
	}

	if ( 'NotSupportedError' === name || 'AbortError' === name ) {
		return __( 'This device cannot create a passkey for this site' );
	}

	return __( 'The passkey could not be created. Try again.' );
};

/**
 * Why this browser cannot offer passkeys, or null when it can.
 *
 * @return {?string} A sentence naming the missing precondition.
 */
export const unavailableReason = () => {
	if ( ! secureContext() ) {
		return __(
			'Passkeys need a secure connection. Open this site over HTTPS.'
		);
	}

	if ( ! passkeysSupported() ) {
		return __( 'This browser does not support passkeys' );
	}

	return null;
};
