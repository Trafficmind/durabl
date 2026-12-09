import {
	CUSTOM_RULES_FIELD_OPERATORS,
	CUSTOM_WAF_RULE_TYPES,
	WafSource,
} from '../../../../constants';

/**
 * The fields the custom-rule builder offers, each with its operators. Only the
 * Trafficmind edge can read the JA4 fingerprint, and the server saves a rule on it
 * only while the rules live in the zone (`configured: remote` on
 * `GET /waf/enforcement`). So the field is left out otherwise, and while that
 * answer is still loading — unless the rule being edited already names it: such a
 * rule came from the zone, and its condition must keep its field and operators.
 *
 * @param {string|undefined} configured `GET /waf/enforcement`'s `configured`.
 * @param {string[]}         ruleFields The fields the edited rule names.
 * @return {Object} Field → the operators offered for it.
 */
export const customRuleFieldOperators = ( configured, ruleFields = [] ) =>
	configured === WafSource.REMOTE ||
	ruleFields.includes( CUSTOM_WAF_RULE_TYPES.JA4 )
		? CUSTOM_RULES_FIELD_OPERATORS
		: Object.fromEntries(
				Object.entries( CUSTOM_RULES_FIELD_OPERATORS ).filter(
					( [ field ] ) => field !== CUSTOM_WAF_RULE_TYPES.JA4
				)
		  );
