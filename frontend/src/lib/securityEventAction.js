// System types whose verdict the OWASP (Coraza) engine itself decided.
export const CORAZA_RULE_SYSTEM_TYPES = [
	'coraza_waf',
	'block_by_coraza_waf_bot',
];

/**
 * Whether a sampled request log that another layer decided still matched OWASP
 * (Coraza) rules — a passive match, since that layer, not the WAF, settled it.
 * @param {Object} log a row of `GET /analytics/security/events/events-statistics`
 */
export const hasCorazaMatch = ( log ) =>
	! CORAZA_RULE_SYSTEM_TYPES.includes( log.system_type || '' ) &&
	( log.coraza_matched_rule_ids?.length ?? 0 ) > 0;

// Every action `actionKeyOf()` yields, in the order the WAF Events action
// filter lists them: the values the events endpoint filters on.
export const SECURITY_EVENT_ACTIONS = [ 'challenge', 'block', 'log' ];

/**
 * The action a sampled request log shows: a challenge system type is a
 * challenge, a non-Coraza row that still matched Coraza rules is a passive log,
 * and anything else was blocked. Shared by the WAF Events tab and the
 * Dashboard's Firewall Events card, so the two never call one row differently.
 * @param {Object} log a row of `GET /analytics/security/events/events-statistics`
 * @return {'challenge'|'log'|'block'} the action key
 */
export const actionKeyOf = ( log ) => {
	if ( ( log.system_type || '' ).includes( 'challenge' ) ) {
		return 'challenge';
	}
	if ( hasCorazaMatch( log ) ) {
		return 'log';
	}
	return 'block';
};
