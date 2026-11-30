import { useCallback, useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/format';
import { datacenterLabel } from 'lib/datacenters';

const ITEMS_OPTIONS = [
	{ value: '5', label: __( 'Show 5' ) },
	{ value: '10', label: __( 'Show 10' ) },
	{ value: '15', label: __( 'Show 15' ) },
];

/**
 * Turns one `{ <label>, count }`-style API list into a ranked top-N section:
 * rows sorted by count desc (`RankedBarList` draws each bar against the largest
 * entry), and a right-hand value that is either an abbreviated count or a
 * share-of-total %.
 *
 * @param {string}   key      stable section key
 * @param {string}   title    card title (already translated)
 * @param {Array}    rawItems source rows
 * @param {Function} getLabel `(row) => string` extracts the display label
 * @param {boolean}  percent  render the value as a % of the section total
 * @param {number}   count    max rows to keep
 */
export const buildSection = (
	key,
	title,
	rawItems,
	getLabel,
	percent,
	count
) => {
	const items = ( Array.isArray( rawItems ) ? rawItems : [] )
		.map( ( item ) => ( {
			label: getLabel( item ),
			value: Number( item.count ?? item.value ?? 0 ),
		} ) )
		.filter( ( item ) => item.value > 0 );

	const total = items.reduce( ( sum, item ) => sum + item.value, 0 );
	const top = [ ...items ]
		.sort( ( a, b ) => b.value - a.value )
		.slice( 0, count );

	// `RankedBarList` rows: the bar is drawn against the largest entry shown.
	const rows = top.map( ( item ) => ( {
		label: item.label,
		value: item.value,
		valueText: percent
			? `${ Math.round( ( item.value / ( total || 1 ) ) * 100 ) }%`
			: formatNumberShort( item.value ),
	} ) );

	return { key, title, rows };
};

/**
 * All logic for the redesigned "DNS Query Overview" block: shapes the five
 * top-N lists (record type, DNS records, data centers, query name, source IP)
 * and adapts the items-per-page select to the parent's event-based handler.
 * Reads the live `/dns/analytics` overview
 *
 * @param {Object}   root0
 * @param {Object}   root0.data              `analyticsData` from `useDnsQueriesApi`
 * @param {string}   root0.items             active items-per-page value
 * @param {Function} root0.handleItemsChange `(event) => void` items-per-page setter
 */
export const useDnsQueriesOverview = ( {
	data = {},
	items,
	handleItemsChange,
} ) => {
	const count = Number( items ) || 5;

	const sections = useMemo( () => {
		const source = {
			record_type_counts: data.record_type_counts,
			dns_records: data.dns_records,
			datacenter_counts: data.datacenter_counts,
			domains: data.domains,
			source_ip_counts: data.source_ip_counts,
		};

		return [
			buildSection(
				'record_type',
				__( 'Record type' ),
				source.record_type_counts,
				( item ) => item.type,
				false,
				count
			),
			buildSection(
				'dns_records',
				__( 'DNS records' ),
				source.dns_records,
				( item ) => item.matched_domain || item.type,
				false,
				count
			),
			buildSection(
				'datacenter',
				__( 'Data centers' ),
				source.datacenter_counts,
				( item ) => datacenterLabel( item.info ),
				true,
				count
			),
			buildSection(
				'query_name',
				__( 'Query name' ),
				source.domains,
				( item ) => item.domain,
				false,
				count
			),
			buildSection(
				'source_ip',
				__( 'Source IP' ),
				source.source_ip_counts,
				( item ) => item.ip,
				false,
				count
			),
		];
	}, [ data, count ] );

	const onItemsChange = useCallback(
		( value ) => handleItemsChange( { target: { value } } ),
		[ handleItemsChange ]
	);

	return { sections, itemsOptions: ITEMS_OPTIONS, onItemsChange };
};
