import { __ } from 'lib/i18n';

/**
 * Group the matched OWASP rules of a `coraza_details` value — a JSON string
 * (or the parsed array) of rules, each tagged with its `group_description` —
 * in first-seen group order. Anything unreadable is no match.
 *
 * @param {string|Array|null|undefined} details
 * @return {Array<{group: string, rules: Array<Object>}>} Rule groups.
 */
export const parseOwaspGroups = ( details ) => {
	if ( ! details ) {
		return [];
	}
	let parsed;
	try {
		parsed = typeof details === 'string' ? JSON.parse( details ) : details;
	} catch {
		return [];
	}
	if ( ! Array.isArray( parsed ) ) {
		return [];
	}
	const byGroup = {};
	const groups = [];
	parsed.forEach( ( rule ) => {
		const key = rule.group_description || __( 'Rules' );
		if ( ! byGroup[ key ] ) {
			byGroup[ key ] = { group: key, rules: [] };
			groups.push( byGroup[ key ] );
		}
		byGroup[ key ].rules.push( rule );
	} );
	return groups;
};

/**
 * Sum of the matched rules' anomaly scores.
 *
 * @param {Array<{rules: Array<Object>}>} groups
 * @return {number} Total score.
 */
export const totalOwaspScore = ( groups ) =>
	groups
		.flatMap( ( g ) => g.rules )
		.reduce( ( sum, r ) => sum + ( Number( r.anomaly_score ) || 0 ), 0 );
