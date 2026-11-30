/**
 * The draft model behind the Caching Rules edit drawer, kept out of the
 * business hook so the two decisions worth getting right here are testable
 * without rendering: whether the drawer may write at all, and what exactly it
 * writes.
 *
 * `PUT /caching/rules/{id}` hands the edge a rebuilt rule — name, expression
 * and action parameters, with no merge against the stored one
 * (`CachingService::update_rule()`) — so the payload below is the whole rule,
 * and the create defaults are a shape to paint, never a body.
 */

import {
	MATCH_TYPES,
	CACHE_ELIGIBILITY_TYPES,
	EDGE_TTL_MODE_TYPES,
	BROWSER_TTL_MODE_TYPES,
} from '../../constants';

export const DEFAULT_EDGE_TTL = {
	mode: EDGE_TTL_MODE_TYPES.BYPASS_BY_DEFAULT,
	default: null,
};
export const DEFAULT_BROWSER_TTL = {
	mode: BROWSER_TTL_MODE_TYPES.RESPECT_ORIGIN,
	default: null,
};
export const DEFAULT_CACHE_KEY = {
	cache_by_device_type: false,
	ignore_query_string: false,
};

/**
 * Whether the rule the drawer is editing has actually been read. A query that
 * failed settles with `data` undefined and `isLoading` false, so "not loading"
 * is not "read" — the form would still hold the create defaults, and saving
 * them replaces the operator's rule with an empty name, an empty expression
 * and the default action parameters.
 *
 * A payload carrying no rule counts as unread rather than as an answer: there
 * would be nothing to paint the form from, which is the state this guards.
 *
 * @param {*} data Query data, as the data layer hands it over (one envelope
 *                 deeper than the rule itself).
 * @return {boolean} True once a rule has landed.
 */
export const isRuleLoaded = ( data ) => Boolean( data?.data );

/**
 * The stored rule as the form holds it. `expression: 'true'` is how the edge
 * spells "every request", which the form shows as the `ALL` match type with an
 * empty expression box rather than as the literal.
 *
 * @param {Object} rule A rule from `GET /caching/rules/{id}`.
 * @return {Object} The draft the form starts from.
 */
export const ruleToDraft = ( rule ) => {
	const ap = rule?.action_parameters || {};
	const matchesAll = rule?.expression === 'true';

	return {
		name: rule?.name || '',
		expression: matchesAll ? '' : rule?.expression || '',
		matchType: matchesAll ? MATCH_TYPES.ALL : MATCH_TYPES.CUSTOM,
		cacheAction: ap.cache
			? CACHE_ELIGIBILITY_TYPES.ELIGIBLE
			: CACHE_ELIGIBILITY_TYPES.BYPASS,
		edgeTTL: ap.edge_ttl || DEFAULT_EDGE_TTL,
		browserTTL: ap.browser_ttl || DEFAULT_BROWSER_TTL,
		cacheKey: ap.cache_key || DEFAULT_CACHE_KEY,
		originPass: ap.origin_error_page_passthru ?? false,
		originCache: ap.origin_cache_control ?? false,
	};
};

/**
 * The body of a create or an update. A bypass rule carries nothing but
 * `cache: false` — the edge caches nothing there, so every TTL and cache-key
 * parameter beside it would describe caching that does not happen.
 *
 * @param {Object} draft The form's current values.
 * @return {Object} `{ name, expression, action_parameters }`.
 */
export const buildRulePayload = ( draft ) => {
	const isBypass = draft.cacheAction === CACHE_ELIGIBILITY_TYPES.BYPASS;
	const actionParams = { cache: ! isBypass };

	if ( ! isBypass ) {
		if ( draft.edgeTTL?.mode ) {
			actionParams.edge_ttl = draft.edgeTTL;
		}
		if ( draft.browserTTL?.mode ) {
			actionParams.browser_ttl = draft.browserTTL;
		}
		if (
			draft.cacheKey?.cache_by_device_type ||
			draft.cacheKey?.ignore_query_string
		) {
			actionParams.cache_key = draft.cacheKey;
		}
		if ( draft.originPass ) {
			actionParams.origin_error_page_passthru = draft.originPass;
		}
		if ( draft.originCache ) {
			actionParams.origin_cache_control = draft.originCache;
		}
	}

	return {
		name: draft.name.trim(),
		expression:
			draft.matchType === MATCH_TYPES.ALL ? 'true' : draft.expression,
		action_parameters: actionParams,
	};
};
