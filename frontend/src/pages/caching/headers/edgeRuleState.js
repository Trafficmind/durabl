/**
 * Pure decisions behind Page caching's edge notices (TM-3001): whether the
 * zone holds the plugin's cache rule, and which rules would override the table.
 *
 * `rules` is `GET /caching/rules`' list. A field the panel left out is read the way
 * the edge reads it: `origin_cache_control` serialises with `omitempty`, so absent
 * means false.
 */

export const EdgeRuleStates = {
	ACTIVE: 'active',
	DISABLED: 'disabled',
	MISSING: 'missing',
};

/** How many conflicting rules are named before "and N more". */
export const NAMED_CONFLICTS = 5;

/**
 * The plugin's rule among the zone's, the way `POST /cache-headers/edge-rule`
 * finds it: the recorded id, else the newest rule with our name and expression
 * (one created before its id was recorded, which the route adopts). The panel
 * lists the newest first.
 *
 * @param {?string} edgeRuleId the id `GET /cache-headers` recorded for this zone
 * @param {?Object} match      `GET /cache-headers`' `edge_rule_match`: `{ name, expression }`
 * @param {Array}   rules      the zone's rules
 * @return {?Object} the rule, or null
 */
export const findOwnRule = ( edgeRuleId, match, rules ) => {
	const list = rules ?? [];
	const recorded = edgeRuleId
		? list.find( ( rule ) => rule?.id === edgeRuleId )
		: null;
	if ( recorded ) {
		return recorded;
	}

	return (
		( match &&
			list.find(
				( rule ) =>
					rule?.name === match.name &&
					rule?.expression === match.expression
			) ) ??
		null
	);
};

/**
 * The plugin's rule in the zone: switched on, switched off, or not there.
 *
 * @param {?Object} own {@link findOwnRule}'s answer
 * @return {string} one of EdgeRuleStates
 */
export const edgeRuleState = ( own ) => {
	if ( ! own ) {
		return EdgeRuleStates.MISSING;
	}

	return own.enabled ? EdgeRuleStates.ACTIVE : EdgeRuleStates.DISABLED;
};

/**
 * Whether an enabled rule that caches makes the edge ignore the site's headers:
 * a fixed edge lifetime, or headers it does not honour (then the zone's Browser TTL
 * or the rule's own browser setting replaces them, and `no-store` is not obeyed).
 * A rule's `browser_ttl` needs no check of its own — the edge applies it only when
 * `origin_cache_control` is off. A bypass rule (`cache: false`) overrides nothing.
 *
 * @param {Object} rule
 * @return {boolean} overrides the table
 */
const overridesHeaders = ( rule ) => {
	const params = rule?.action_parameters ?? {};

	return (
		true === params.cache &&
		( 'override_origin' === params.edge_ttl?.mode ||
			true !== params.origin_cache_control )
	);
};

/**
 * Whether `actual` holds every value of `expected`, nested objects compared the
 * same way — `EdgeRule::follows_headers()`' comparison.
 *
 * @param {*} actual
 * @param {*} expected
 * @return {boolean} contained
 */
const contains = ( actual, expected ) =>
	null !== expected && 'object' === typeof expected
		? null !== actual &&
		  'object' === typeof actual &&
		  Object.keys( expected ).every( ( key ) =>
				contains( actual[ key ], expected[ key ] )
		  )
		: actual === expected;

/**
 * Other enabled rules that would override the table, and whether the plugin's
 * own rule — switched on or off — was changed so it no longer follows the
 * site's headers or no longer carries the server's expression (a changed one may
 * match a signed-in user's requests). Both are the server's (`edge_rule_requires`,
 * `edge_rule_match`), the same checks that make `POST /cache-headers/edge-rule`
 * refuse the rule.
 *
 * @param {?Object} own        {@link findOwnRule}'s answer
 * @param {Array}   rules      the zone's rules
 * @param {Object}  requires   the action parameters our rule must keep
 * @param {?string} expression the expression our rule must keep
 * @return {{ names: string[], more: number, modified: boolean }} the conflicts
 */
export const edgeRuleConflicts = ( own, rules, requires, expression ) => {
	const others = ( rules ?? [] ).filter(
		( rule ) =>
			rule?.enabled && rule.id !== own?.id && overridesHeaders( rule )
	);

	return {
		names: others
			.slice( 0, NAMED_CONFLICTS )
			.map( ( rule ) => String( rule.name ?? '' ) ),
		more: Math.max( 0, others.length - NAMED_CONFLICTS ),
		modified:
			!! own &&
			( ( !! requires &&
				! contains( own.action_parameters ?? {}, requires ) ) ||
				( !! expression && own.expression !== expression ) ),
	};
};
