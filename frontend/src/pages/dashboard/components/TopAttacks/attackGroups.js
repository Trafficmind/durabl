// Groups the card lists (Dashboard design: Top Attacks Blocked).
const TOP_ATTACKS_LIMIT = 6;

/**
 * The OWASP rule groups that fired most over the last 24 hours: each rule's
 * `events_24h` summed per group, busiest first (ties by group id), groups that
 * fired nothing left out. `total` counts every group, not only the listed ones.
 * @param {Array}  rules   `useOwaspRulesQuery()` rows (`group_id`, `events_24h`)
 * @param {Array}  groups  `useOwaspGroupsQuery()` rows (`id`, `name`)
 * @param {number} [limit] groups to keep
 * @return {{total: number, max: number, rows: Array<{id: string, name: string, count: number}>}} the card's figures
 */
export const topAttackGroups = ( rules, groups, limit = TOP_ATTACKS_LIMIT ) => {
	const names = new Map(
		( Array.isArray( groups ) ? groups : [] ).map( ( group ) => [
			String( group.id ),
			group.name,
		] )
	);
	const counts = new Map();
	let total = 0;
	for ( const rule of Array.isArray( rules ) ? rules : [] ) {
		const count = Number( rule.events_24h ) || 0;
		if ( count <= 0 ) {
			continue;
		}
		const id = String( rule.group_id ?? '' );
		counts.set( id, ( counts.get( id ) || 0 ) + count );
		total += count;
	}
	const rows = [ ...counts ]
		.map( ( [ id, count ] ) => ( {
			id,
			name: names.get( id ) || id,
			count,
		} ) )
		.sort( ( a, b ) => b.count - a.count || a.id.localeCompare( b.id ) )
		.slice( 0, limit );
	return { total, max: rows[ 0 ]?.count ?? 0, rows };
};
