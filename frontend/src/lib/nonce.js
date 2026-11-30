/**
 * Keeps window.durabl.nonce fresh for the whole life of the page.
 *
 * The nonce is emitted once at page render (Admin::enqueue_assets,
 * CustomerSurface) and is valid for only ~12–24h, while the admin and the
 * account sections are long-lived pages that never reload. Two sources keep it
 * current, and neither depends on the other:
 *
 * - WordPress Heartbeat, when a page has it: the backend adds a fresh nonce to
 *   every answer, the expired-Heartbeat-nonce one included
 *   (AjaxDispatcher::add_nonce). Heartbeat is optional — optimizers disable or
 *   deregister it — so jQuery is only ever read if present.
 * - The plugin's own refresh (`durabl_refresh_nonce`, a plain `fetch` with the
 *   cookie session): asked when no nonce arrived for five minutes while the page
 *   is visible, when a hidden page becomes visible after such a silence, and
 *   reactively by api/http.js on `403 invalid_nonce`. A failed background ask
 *   counts as one: the next waits another five minutes, and a gone session
 *   stops the watchdog until a nonce arrives again. Its action is in the URL
 *   (`admin-ajax.php?action=durabl_refresh_nonce`, lib/ajaxUrl), so the edge
 *   counts it apart from the API routes.
 *
 * Every caller shares one request in flight, each request is bounded to ten
 * seconds, and a nonce equal to the current one still counts as fresh: equality
 * says nothing about expiry. A `401 session_expired` rejects the refresh with the
 * server's error so the caller can say sign in again; any other failure resolves
 * `undefined`.
 */

import { ajaxActionUrl } from './ajaxUrl';

const REFRESH_ACTION = 'durabl_refresh_nonce';

/** Silence after which the page asks for a nonce itself. */
export const NONCE_WATCHDOG_MS = 5 * 60 * 1000;

/** How long one refresh request may take. */
export const NONCE_REFRESH_TIMEOUT_MS = 10 * 1000;

// How often the watchdog looks; it asks only once the silence is long enough.
const WATCHDOG_CHECK_MS = 60 * 1000;

let started = false;
let lastReceived = Date.now();
// The last background ask, answered or not: a failure must not re-ask every check.
let lastAsked = 0;
// Set by a `session_expired` answer; only a delivered nonce clears it.
let sessionGone = false;
let inFlight = null;

/**
 * Store a well-formed nonce, equal to the current one or not.
 *
 * @param {*} fresh A candidate nonce.
 * @return {string|undefined} The nonce stored, if any.
 */
const applyNonce = ( fresh ) => {
	if ( 'string' !== typeof fresh || '' === fresh || ! window.durabl ) {
		return undefined;
	}
	window.durabl.nonce = fresh;
	lastReceived = Date.now();
	sessionGone = false;
	return fresh;
};

const fetchNonce = async () => {
	const ajaxUrl = window.durabl?.ajaxUrl;
	if ( ! ajaxUrl || 'function' !== typeof window.fetch ) {
		return undefined;
	}

	const controller =
		'function' === typeof AbortController ? new AbortController() : null;
	let timer;

	try {
		timer = setTimeout(
			() => controller?.abort(),
			NONCE_REFRESH_TIMEOUT_MS
		);
		// The action is in the URL and the refresh takes no input, so the POST has
		// no body.
		const response = await window.fetch(
			ajaxActionUrl( ajaxUrl, REFRESH_ACTION ),
			{
				method: 'POST',
				credentials: 'same-origin',
				signal: controller?.signal,
			}
		);
		const data = await response.json();
		if ( 401 === response.status && 'session_expired' === data?.code ) {
			throw data;
		}
		return response.ok ? applyNonce( data?.durabl_nonce ) : undefined;
	} catch ( error ) {
		if ( 'session_expired' === error?.code ) {
			throw error;
		}
		// A timeout, a network failure or an answer that is not ours.
		return undefined;
	} finally {
		clearTimeout( timer );
	}
};

/**
 * Ask the plugin's own refresh for a nonce now; concurrent callers share the
 * one request.
 *
 * @return {Promise<string|undefined>} The fresh nonce, or undefined when none
 *                                     could be obtained. Rejects with the
 *                                     server's `session_expired` error.
 */
export const refreshNonce = () => {
	if ( ! inFlight ) {
		inFlight = fetchNonce().finally( () => {
			inFlight = null;
		} );
	}
	return inFlight;
};

// A background refresh reports nothing: the next request says what failed.
const refreshInBackground = () => {
	lastAsked = Date.now();
	refreshNonce().catch( ( error ) => {
		sessionGone = 'session_expired' === error?.code;
	} );
};

const silentTooLong = () =>
	! sessionGone &&
	'hidden' !== document.visibilityState &&
	Date.now() - Math.max( lastReceived, lastAsked ) >= NONCE_WATCHDOG_MS;

/**
 * Start keeping the nonce fresh. Idempotent — every mount calls it, and a page
 * with two account sections mounts twice.
 */
export const initNonceRefresh = () => {
	if ( started ) {
		return;
	}
	started = true;
	lastReceived = Date.now();

	const jq = window.jQuery;
	if ( jq ) {
		jq( document ).on( 'heartbeat-tick', ( _event, data ) =>
			applyNonce( data?.durabl_nonce )
		);
	}

	setInterval( () => {
		if ( silentTooLong() ) {
			refreshInBackground();
		}
	}, WATCHDOG_CHECK_MS );

	// A suspended or hidden tab may have missed every tick.
	document.addEventListener( 'visibilitychange', () => {
		if ( silentTooLong() ) {
			refreshInBackground();
		}
	} );
};
