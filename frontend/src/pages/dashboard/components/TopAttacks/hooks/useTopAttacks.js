import { useMemo } from '@wordpress/element';
import { formatCount } from 'lib/format';
import { useOwaspRulesQuery } from 'hooks/useOwaspRules';
import { useOwaspGroupsQuery } from 'hooks/useOwaspGroups';
import { topAttackGroups } from '../attackGroups';

/**
 * Business hook for the Top Attacks Blocked card: the OWASP rule groups that
 * fired most over the last 24 hours, off the WAF page's own rule and group reads
 * (the page header already reads the rules on every network screen, so the card
 * adds the groups and nothing else).
 */
export const useTopAttacks = () => {
	const rulesQuery = useOwaspRulesQuery();
	const groupsQuery = useOwaspGroupsQuery();

	const { total, max, rows } = useMemo(
		() => topAttackGroups( rulesQuery.data, groupsQuery.data ),
		[ rulesQuery.data, groupsQuery.data ]
	);

	return {
		totalText: rulesQuery.data ? formatCount( total ) : undefined,
		hasData: rows.length > 0,
		max,
		// The shared RankedBarList's row shape.
		rows: rows.map( ( row ) => ( {
			key: row.id,
			label: row.name,
			value: row.count,
			valueText: formatCount( row.count ),
		} ) ),
		isLoading: rulesQuery.isLoading || groupsQuery.isLoading,
		unavailable: rulesQuery.isError || groupsQuery.isError,
		rulesUrl: window.durabl?.adminUrls?.waf,
	};
};
