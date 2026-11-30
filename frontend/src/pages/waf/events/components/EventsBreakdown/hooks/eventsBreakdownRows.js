import { __, sprintf } from 'lib/i18n';
import { getCountryName } from 'lib/countries';
import dataMaps from 'lib/mappings';
import { humanizeKey, ownLabel } from '../../../../../../lib/humanizeKey';
import { systemTypeLabel } from '../../../../../../lib/securityEventLabels';

// The by-source dimensions whose values are a request's `system_type`: the
// panel's key, and the local log's.
const SYSTEM_TYPE_KEYS = [ 'system_type', 'rule_action' ];

/**
 * The title of a by-source dimension's card. A dimension key is a wire token
 * (`host`, `user_agent`, `custom_rules`): its label in the shared map, matched
 * exactly; a key the map does not name yet in its readable form
 * (`source_asn` → "Source asn"); an empty key as "Unknown".
 *
 * @param {string} key the dimension
 * @return {string} the title
 */
export const dimensionTitle = ( key ) =>
	ownLabel( dataMaps, String( key ?? '' ) ) ??
	( humanizeKey( key ) || __( 'Unknown' ) );

/**
 * Group the flat by-source payload (`[{ key, value, total }]`) into one list
 * per dimension `key`, in first-seen order, each sorted by total and capped to
 * `limit`.
 *
 * @param {Array}  data  the by-source rows
 * @param {number} limit the rows each dimension keeps
 * @return {Array<{key: string, rows: Array<{value: string, total: number}>}>} the groups
 */
export const groupByKey = ( data, limit ) => {
	const map = {};
	const order = [];
	( data || [] ).forEach( ( item ) => {
		if ( ! map[ item.key ] ) {
			map[ item.key ] = [];
			order.push( item.key );
		}
		map[ item.key ].push( {
			value: item.value,
			total: Number( item.total ) || 0,
		} );
	} );
	return order.map( ( key ) => ( {
		key,
		rows: map[ key ]
			.sort( ( a, b ) => b.total - a.total )
			.slice( 0, limit ),
	} ) );
};

/**
 * What one by-source row is called: a country's name, an empty value as
 * "Empty <dimension>", a `system_type`'s label, and anything else as it is —
 * hosts, addresses, paths, user agents, and the rule names the `custom_rules`
 * and `rate_limits` dimensions carry in `value` (locally and from the panel), so
 * a rule name is never relabelled as a system type.
 *
 * @param {string} key   the dimension
 * @param {Object} row   `{ value }`, a row of `groupByKey()`
 * @param {string} title the dimension's title
 * @return {string} the label
 */
export const sourceItemLabel = ( key, row, title ) => {
	if ( 'country' === key ) {
		return getCountryName( row.value );
	}
	if ( ! row.value ) {
		/* translators: %s: dimension name (e.g. Referrers) */
		return sprintf( __( 'Empty %s' ), title );
	}
	if ( SYSTEM_TYPE_KEYS.includes( key ) ) {
		return systemTypeLabel( row.value );
	}
	return row.value;
};
