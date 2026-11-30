/**
 * What an update task's install covers, pure so it is tested without a render.
 *
 * @param {?Object} issue the action item, `{ updates: [{ type, items }] }`
 * @return {{type: ?string, groups: Array, count: number}}
 *   `type` the one upgrader type the item names (`null` for none or several),
 *   `groups` the non-empty installs, `count` the updates they install (WordPress
 *   counts once)
 */
export const updatesPlan = ( issue ) => {
	const groups = ( issue?.updates ?? [] ).filter(
		( group ) => 'core' === group.type || group.items?.length > 0
	);
	const types = [ ...new Set( groups.map( ( group ) => group.type ) ) ];
	return {
		type: 1 === types.length ? types[ 0 ] : null,
		groups,
		count: groups.reduce(
			( sum, group ) =>
				sum + ( 'core' === group.type ? 1 : group.items.length ),
			0
		),
	};
};
