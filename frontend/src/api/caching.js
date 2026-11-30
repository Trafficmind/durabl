import { http } from './http';

const R = '/cache';
const CC = '/cache-configuration';

export const getCachePerformanceStatistics = ( { period } = {} ) =>
	http
		.get( `${ R }/performance-statistics`, { period } )
		.then( ( data ) => ( { data } ) );

export const getContentTypeCacheStatistics = ( { period } = {} ) =>
	http
		.get( `${ R }/content-type-statistics`, { period } )
		.then( ( data ) => ( { data } ) );

export const getDynamicCacheStatistics = ( { period } = {} ) =>
	http
		.get( `${ R }/dynamic-statistics`, { period } )
		.then( ( data ) => ( { data } ) );

// ── Cache Configuration ───────────────────────────────────────────────────────

export const getCacheDevModeStatus = () =>
	http.get( `${ CC }/dev-mode` ).then( ( data ) => ( { data } ) );

export const getSortQueryRowStatus = () =>
	http.get( `${ CC }/sort-query-row` ).then( ( data ) => ( { data } ) );

export const getCachingLevelType = () =>
	http.get( `${ CC }/level` ).then( ( data ) => ( { data } ) );

export const getBrowserCacheTtl = () =>
	http.get( `${ CC }/browser-ttl` ).then( ( data ) => ( { data } ) );

export const setCacheDevModeStatus = ( { status } = {} ) =>
	http
		.put( `${ CC }/dev-mode`, { status: !! status } )
		.then( ( data ) => ( { data, status: 200 } ) );

export const setSortQueryRowStatus = ( { status } = {} ) =>
	http
		.put( `${ CC }/sort-query-row`, { status: !! status } )
		.then( ( data ) => ( { data, status: 200 } ) );

export const setCachingLevelType = ( { type } = {} ) =>
	http
		.put( `${ CC }/level`, { type } )
		.then( ( data ) => ( { data, status: 200 } ) );

export const setBrowserCacheTtl = ( { value } = {} ) =>
	http
		.put( `${ CC }/browser-ttl`, { value: Number( value ) } )
		.then( ( data ) => ( { data, status: 200 } ) );

export const purgeCache = ( {
	type,
	content_type: contentType = '',
	content = [],
} = {} ) =>
	http
		.post( `${ CC }/purge`, {
			type,
			content_type: contentType,
			content: Array.isArray( content ) ? content : [],
		} )
		.then( ( data ) => ( { data, status: 200 } ) );

// ── Cache headers ─────────────────────────────────────────────────────────────

// Local only (no panel call). The routes have no entitlement condition; the card
// and header emission require the `caching` add-on and a linked zone. Flat payload.
export const getCacheHeaders = () => http.get( '/cache-headers' );

// Partial update: any of `enabled`, `ttl`, `stale_if_error`,
// `stale_while_revalidate`. Answers the full read.
export const updateCacheHeaders = ( data = {} ) =>
	http.put( '/cache-headers', data );

// Find, switch on or create the zone cache rule the tab owns. Takes no body:
// the rule's expression and parameters are the server's. Behind `caching`.
export const ensureCacheHeadersEdgeRule = () =>
	http.post( '/cache-headers/edge-rule' );

// ── Cache Rules ───────────────────────────────────────────────────────────────

const RULES = '/caching/rules';

// The rules screen filters and paginates locally, so it asks for the whole list
// in one call. The bound has to be sent explicitly: `buildQuery` drops
// `undefined`, and the backend's own default is `_end = 10`
// (`CachingController::list_args()`) — an omitted bound therefore silently
// truncates the list to ten rules. 500 is headroom over the edge's own cap on
// cache rules per zone (~125).
export const CACHE_RULES_FETCH_LIMIT = 500;

export const getCacheRulesList = ( { filters = {} } = {} ) => {
	const { _start = 0, _end = CACHE_RULES_FETCH_LIMIT, search = '' } = filters;
	return http.get( RULES, { _start, _end, search } );
};

export const getCacheRule = ( { ruleId } = {} ) =>
	http
		.get( `${ RULES }/${ encodeURIComponent( ruleId ) }` )
		.then( ( data ) => ( { data } ) );

export const createCacheRule = ( {
	name,
	expression,
	action_parameters: actionParameters = {},
} = {} ) =>
	http
		.post( RULES, {
			name,
			expression,
			action_parameters: actionParameters,
		} )
		.then( ( data ) => ( { data, status: 201 } ) );

export const editCacheRule = ( {
	ruleId,
	name,
	expression,
	action_parameters: actionParameters = {},
} = {} ) =>
	http
		.put( `${ RULES }/${ encodeURIComponent( ruleId ) }`, {
			name,
			expression,
			action_parameters: actionParameters,
		} )
		.then( ( data ) => ( { data, status: 200 } ) );

export const deleteCacheRule = ( { ruleId } = {} ) =>
	http
		.delete( `${ RULES }/${ encodeURIComponent( ruleId ) }` )
		.then( ( data ) => ( { data, status: 200 } ) );

export const toggleCacheRuleEnabled = ( { ruleId, enabled } = {} ) =>
	http
		.patch( `${ RULES }/${ encodeURIComponent( ruleId ) }/toggle-enabled`, {
			enabled: !! enabled,
		} )
		.then( ( data ) => ( { data, status: 200 } ) );
