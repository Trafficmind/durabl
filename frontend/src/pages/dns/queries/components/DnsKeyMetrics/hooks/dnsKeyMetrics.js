import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/utils';
import { trendBetween } from 'lib/trend';

const LABELS = {
	total_queries: __( 'Total queries' ),
	queries_per_second: __( 'Queries / s' ),
	unique_source_ips: __( 'Unique source IP addresses' ),
	datacenter_queries: __( 'Queries by data center' ),
};

// A tile's change against the window before it; none where it rounds to 0%.
const dnsTrend = ( current, previous ) =>
	trendBetween( current, previous, { dropSame: true } );

const seriesOf = ( points ) =>
	Array.isArray( points )
		? points.filter( ( point ) => point && typeof point === 'object' )
		: [];

/**
 * The four KPI tiles above the DNS Queries tab, derived from the
 * `dns-records/analytics/query-statistic` payload.
 *
 * The API field names are the whole contract: every tile falls back to `0`, so
 * a wrong or missing name renders an empty tile rather than an error. That is
 * how `datacenter_queries` — the datacenter count the panel had never sent —
 * sat at 0 next to three populated tiles. Keep this pure and keep its test
 * beside it (`test/dnsKeyMetrics.test.js`). Each `*_series` is the panel's
 * `{ period, value }` points for the tile's sparkline; a panel that predates
 * them omits the field, which reads as an empty series. Each `trend` compares
 * the tile with its `prev_*` field (see `lib/trend`).
 *
 * @param {Object} data `getDNSQueryStatistics` payload, `{}` before it lands.
 */
export const buildDnsKeyMetrics = ( data = {} ) => [
	{
		key: 'total_queries',
		icon: 'chart',
		label: LABELS.total_queries,
		placeholderVariant: 'rise',
		value: formatNumberShort( data.total_count_query ?? 0 ),
		trend: dnsTrend( data.total_count_query, data.prev_total_count_query ),
		series: seriesOf( data.total_count_query_series ),
	},
	{
		key: 'queries_per_second',
		icon: 'activity',
		label: LABELS.queries_per_second,
		placeholderVariant: 'hump',
		value: Number( data.average_queries_per_second ?? 0 ).toFixed( 2 ),
		trend: dnsTrend(
			data.average_queries_per_second,
			data.prev_average_queries_per_second
		),
		series: seriesOf( data.average_queries_per_second_series ),
	},
	{
		key: 'unique_source_ips',
		icon: 'globe',
		label: LABELS.unique_source_ips,
		placeholderVariant: 'ripple',
		value: formatNumberShort( data.unique_source_ips ?? 0 ),
		trend: dnsTrend( data.unique_source_ips, data.prev_unique_source_ips ),
		series: seriesOf( data.unique_source_ips_series ),
	},
	{
		key: 'datacenter_queries',
		icon: 'server',
		label: LABELS.datacenter_queries,
		placeholderVariant: 'valley',
		value: formatNumberShort( data.datacenter_queries ?? 0 ),
		trend: dnsTrend(
			data.datacenter_queries,
			data.prev_datacenter_queries
		),
		series: seriesOf( data.datacenter_queries_series ),
	},
];
