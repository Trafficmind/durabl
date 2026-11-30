import { __ } from 'lib/i18n';
import {
	useCacheHeadersQuery,
	useEnsureEdgeRuleMutation,
} from '../../../hooks/useCacheHeadersApi';
import {
	ALL_CACHE_RULES,
	useCacheRulesListQuery,
} from '../../../../hooks/useCacheRulesListQuery';
import {
	EdgeRuleStates,
	edgeRuleConflicts,
	edgeRuleState,
	findOwnRule,
} from '../../../edgeRuleState';

const { adminUrls = {} } = window.durabl ?? {};

// Each sentence translated whole and chosen by key — never a ternary between
// `__()` calls, which the minifier folds out of the catalogue.
const RULE_TEXT = {
	[ EdgeRuleStates.MISSING ]: __(
		'The edge does not cache pages without a rule. Creating it caches pages at the edge for the page cache TTL.'
	),
	[ EdgeRuleStates.DISABLED ]: __(
		"The plugin's edge rule is switched off, so the edge does not cache pages"
	),
};

const RULE_ACTION = {
	[ EdgeRuleStates.MISSING ]: __( 'Create rule' ),
	[ EdgeRuleStates.DISABLED ]: __( 'Turn rule on' ),
};

/**
 * The edge half of Page caching: whether the zone holds the plugin's rule, the
 * button that creates or switches it on, and the rules that would override the
 * page cache TTL. Mounted only while the page gate is open, the zone is active
 * and page caching is on (`usePageCachingNotices`); shows nothing until the
 * zone's rules are read.
 */
export const useEdgeRuleNotice = () => {
	const headers = useCacheHeadersQuery();
	// The notices are hints: a failed read shows none of them, and the Rules tab
	// reports the failure where the list lives.
	const rules = useCacheRulesListQuery( ALL_CACHE_RULES, {
		meta: { skipErrorBanner: true },
	} );
	const ensure = useEnsureEdgeRuleMutation();

	const list = rules.data?.data;
	const ready = undefined !== headers.data && Array.isArray( list );
	const own = ready
		? findOwnRule(
				headers.data?.edge_rule?.id ?? null,
				headers.data?.edge_rule_match,
				list
		  )
		: null;
	const conflicts = ready
		? edgeRuleConflicts(
				own,
				list,
				headers.data?.edge_rule_requires,
				headers.data?.edge_rule_match?.expression
		  )
		: { names: [], more: 0, modified: false };
	// A rule changed by hand is never offered for switching on: the server refuses
	// it, and the "changed by hand" note says what to do instead.
	const state = ready && ! conflicts.modified ? edgeRuleState( own ) : null;

	return {
		ready,
		ruleText: RULE_TEXT[ state ] ?? null,
		ruleAction: RULE_ACTION[ state ] ?? null,
		rulesUrl: adminUrls.caching
			? `${ adminUrls.caching }&subpage=rules`
			: null,
		busy: ensure.isPending,
		handleEnsure: () => {
			if ( ! ensure.isPending ) {
				ensure.mutate();
			}
		},
		conflictNames: conflicts.names,
		conflictMore: conflicts.more,
		modified: conflicts.modified,
	};
};
