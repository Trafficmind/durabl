/**
 * The admin-ajax.php URL of one plugin action and, for the API transport, one
 * REST route: `admin-ajax.php?action=durabl_api&route=/durabl/v1/scan/status`.
 *
 * The edge rate-limits per client IP, host and URL. The action and the route are
 * in the URL so that each route, and the nonce refresh, gets a counter of its
 * own instead of every call of a page sharing one (TM-3376). Nothing that varies
 * per request goes into the URL: the query parameters, the nonce and the payload
 * stay in the POST body, so the URL is the same for every call to one route and
 * repeated calls to it are still counted together.
 *
 * Supported model:
 * - `ajaxUrl` is the value the page bootstrap localized: absolute
 *   (`Admin::bootstrap_data()`), root-relative (`CustomerSurface`) or relative.
 *   It is never resolved, so the browser resolves the result exactly as it would
 *   have resolved `ajaxUrl` itself.
 * - A query `ajaxUrl` already carries is kept, in its order, except an `action`
 *   or `route` of its own, which this call's values replace. A fragment is
 *   dropped: it never reaches the server.
 * - `action` comes first, then `route` when one is given. Both are
 *   percent-encoded except `/`, which a query may carry as is, so a route stays
 *   readable in access logs.
 */

const OWN_PARAMS = [ 'action', 'route' ];

const encode = ( value ) =>
	encodeURIComponent( String( value ) ).replace( /%2F/gi, '/' );

/**
 * The decoded name of one `name=value` query pair.
 *
 * @param {string} pair A query pair as it appears in the URL.
 * @return {string} Its name.
 */
const pairName = ( pair ) => {
	const name = pair.split( '=' )[ 0 ];
	try {
		return decodeURIComponent( name.replace( /\+/g, ' ' ) );
	} catch {
		return name;
	}
};

/**
 * @param {string}  ajaxUrl The localized admin-ajax.php URL.
 * @param {string}  action  The `wp_ajax_*` action.
 * @param {string=} route   The REST route path, for the API transport only.
 * @return {string} The URL for this action and route.
 */
export const ajaxActionUrl = ( ajaxUrl, action, route ) => {
	const base = String( ajaxUrl ?? '' ).split( '#' )[ 0 ];
	const at = base.indexOf( '?' );
	const path = at < 0 ? base : base.slice( 0, at );
	const kept =
		at < 0
			? []
			: base
					.slice( at + 1 )
					.split( '&' )
					.filter(
						( pair ) =>
							'' !== pair &&
							! OWN_PARAMS.includes( pairName( pair ) )
					);

	const own = [ `action=${ encode( action ) }` ];
	if ( undefined !== route ) {
		own.push( `route=${ encode( route ) }` );
	}

	return `${ path }?${ [ ...kept, ...own ].join( '&' ) }`;
};
