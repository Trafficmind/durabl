import { ajaxActionUrl } from 'lib/ajaxUrl';
import { ErrorKind } from 'lib/apiError';
import { __ } from 'lib/i18n';
import { refreshNonce } from 'lib/nonce';

/*
 * The admin UI's transport to the plugin's REST routes (Ajax\AjaxDispatcher).
 *
 * Every call is a POST to admin-ajax.php rather than to /wp-json: some security
 * plugins and server rules block /wp-json/* but leave admin-ajax.php open.
 *
 * Wire format:
 * - URL: `admin-ajax.php?action=durabl_api&route=<REST route path>`, e.g.
 *   `route=/durabl/v1/scan/status` (lib/ajaxUrl).
 * - POST body (multipart): `nonce`, `method`, `query` (the REST query
 *   parameters as a URL-encoded string, e.g. `page=2&per_page=10`, sent only
 *   when there are any) and `body` (the JSON payload, sent only when given).
 *
 * The route is in the URL because the edge rate-limits per client IP, host and
 * URL. With the route in the body, every call of a page shared one counter and a
 * page loading its data at once was banned for the burst (TM-3376). The URL
 * holds the route path and nothing else: the query parameters, the nonce and the
 * payload stay in the body, so the URL is unique per route, never per request,
 * and repeated calls to one route are still counted together.
 */
const ACTION = 'durabl_api';

// Only scalars become query args. Data hooks that pass an api function straight to
// `queryFn` hand it TanStack's context object ({ client, queryKey, signal, meta }),
// and without this filter those land in the REST query as `client=[object Object]`.
const isScalar = ( v ) =>
	'string' === typeof v || 'number' === typeof v || 'boolean' === typeof v;

const buildQuery = ( params ) => {
	const clean = Object.fromEntries(
		Object.entries( params ).filter(
			( [ , v ] ) => isScalar( v ) && '' !== v
		)
	);
	return new URLSearchParams( clean ).toString();
};

/**
 * An endpoint as `[ route path, its own query ]`: a few endpoints carry a query
 * the params object cannot express (`tables[]=a&tables[]=b`), and only the path
 * may go into the URL.
 *
 * @param {string} endpoint The endpoint below the namespace, maybe with a query.
 * @return {string[]} The path and the query without its `?`.
 */
const splitEndpoint = ( endpoint ) => {
	const at = endpoint.indexOf( '?' );
	return at < 0
		? [ endpoint, '' ]
		: [ endpoint.slice( 0, at ), endpoint.slice( at + 1 ) ];
};

const BASE = '/durabl/v1';

// Which admin this screen belongs to, for the calls the backend makes to the panel on
// our behalf. The backend cannot work it out for itself: these requests land on
// `admin-ajax.php`, where `is_network_admin()` is false whatever screen opened it, so
// the answer is taken at page render and travels back here. Absent on single-site (and
// on any page that did not localize it), where the header is simply not sent.
const scopeHeaders = () => {
	const scope = window.durabl?.scope;

	return scope ? { 'X-TM-Scope': scope } : {};
};

const request = async (
	method,
	route,
	query = '',
	body = null,
	retryOnNonce = true
) => {
	const { ajaxUrl, nonce } = window.durabl ?? {};

	const form = new FormData();
	form.append( 'nonce', nonce ?? '' );
	form.append( 'method', method );

	if ( query ) {
		form.append( 'query', query );
	}

	if ( body !== null ) {
		form.append( 'body', JSON.stringify( body ) );
	}

	const response = await fetch( ajaxActionUrl( ajaxUrl, ACTION, route ), {
		method: 'POST',
		headers: scopeHeaders(),
		body: form,
	} );

	let data;
	try {
		data = await response.json();
	} catch {
		// `data` is not decoration: `lib/apiError` shows a message only when the
		// error carries a `kind`, so without one this sentence would be replaced
		// by the generic fallback. The answer was not JSON at all — a proxy's
		// error page, or a PHP fatal — which is this site malfunctioning.
		throw {
			code: 'parse_error',
			message: __(
				'The server returned a response that Durabl could not read'
			),
			data: { status: 500, kind: ErrorKind.INTERNAL },
		};
	}

	if ( ! response.ok ) {
		// The nonce localized at page load expires after ~12–24h. Heartbeat or
		// the watchdog in lib/nonce normally keeps window.durabl.nonce
		// current, but if a request still hits an expired token (e.g. right
		// after a suspended tab wakes), ask the plugin's own refresh directly —
		// never wait for a Heartbeat that may be off — and replay once. A
		// refresh that finds the session gone rejects with `session_expired`,
		// which propagates as is: no replay after it.
		if ( 403 === response.status && 'invalid_nonce' === data?.code ) {
			if ( retryOnNonce ) {
				const fresh = await refreshNonce();
				if ( fresh ) {
					return request( method, route, query, body, false );
				}
			}
			// Same reason as above, and this is the message that matters most:
			// it is the only one that tells the operator what to do.
			throw {
				code: 'invalid_nonce',
				message: __(
					'Your session security token expired. Please reload the page.'
				),
				data: { status: 403, kind: ErrorKind.PERMISSION },
			};
		}
		throw data;
	}

	return data;
};

const call = ( method, endpoint, params = {}, body = null ) => {
	const [ path, ownQuery ] = splitEndpoint( endpoint );
	const query = [ ownQuery, buildQuery( params ) ]
		.filter( ( part ) => '' !== part )
		.join( '&' );

	return request( method, `${ BASE }${ path }`, query, body );
};

export const http = {
	get: ( endpoint, params = {} ) => call( 'GET', endpoint, params ),

	post: ( endpoint, data = {} ) => call( 'POST', endpoint, {}, data ),

	put: ( endpoint, data = {} ) => call( 'PUT', endpoint, {}, data ),

	patch: ( endpoint, data = {} ) => call( 'PATCH', endpoint, {}, data ),

	delete: ( endpoint ) => call( 'DELETE', endpoint ),
};
