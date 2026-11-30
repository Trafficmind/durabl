import { previewSeries, previewDistribution } from 'lib/premiumPreview';
import { PREVIEW_HOSTS } from 'lib/previewConstants';
import { QUERIES_KEY } from '../constants';

/**
 * Sample payloads for a locked DNS Queries tab — the analytics overview lists,
 * the global datacenter map, the traffic-breakdown KPI cards, the counters and
 * the per-tab query breakdown.
 *
 * Only ever rendered behind the blurred upsell overlay; see `lib/premiumPreview`.
 */

const TOTAL_QUERIES = 1_284_600;

// The panel's own `info` shape: `country` is the English name and
// `country_code` the ISO code the map and flags key by. A sample that put the
// code in `country` once hid a live map that showed every country as Unknown.
const DATACENTERS = [
	{
		code: 'pdns-de-dus',
		city: 'Dusseldorf',
		country: 'Germany',
		country_code: 'DE',
	},
	{
		code: 'pdns-us-ny',
		city: 'New York',
		country: 'United States',
		country_code: 'US',
	},
	{
		code: 'pdns-uk-lon',
		city: 'London',
		country: 'United Kingdom',
		country_code: 'GB',
	},
	{
		code: 'pdns-fr-par',
		city: 'Paris',
		country: 'France',
		country_code: 'FR',
	},
	{
		code: 'pdns-sg-sg',
		city: 'Singapore',
		country: 'Singapore',
		country_code: 'SG',
	},
	{
		code: 'pdns-br-sp',
		city: 'São Paulo',
		country: 'Brazil',
		country_code: 'BR',
	},
	{
		code: 'pdns-jp-tk',
		city: 'Tokyo',
		country: 'Japan',
		country_code: 'JP',
	},
	{
		code: 'pdns-au-sy',
		city: 'Sydney',
		country: 'Australia',
		country_code: 'AU',
	},
];

// What `query-datacenter` names a series: the panel's "City, Country".
const DATACENTER_SERIES = DATACENTERS.map(
	( dc ) => `${ dc.city }, ${ dc.country }`
);

const DOMAINS = PREVIEW_HOSTS.slice( 0, 5 );

const RECORD_TYPES = [ 'A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS' ];
const SOURCE_IPS = [
	'203.0.113.42',
	'198.51.100.17',
	'192.0.2.88',
	'203.0.113.155',
	'198.51.100.203',
];

// `toItems` picks the first string field that isn't count/value/period/total
// as the row name, so each of these needs exactly one such field.
const named = ( key, labels, total ) =>
	previewDistribution( labels, total ).map( ( { label, value } ) => ( {
		[ key ]: label,
		count: value,
	} ) );

/**
 * `getDNSQueriesStatistics` envelope — everything the Queries tab reads off
 * `analyticsData`.
 */
export const buildPreviewDnsAnalytics = () => ( {
	data: {
		record_type_counts: named( 'type', RECORD_TYPES, TOTAL_QUERIES ),
		dns_records: named( 'matched_domain', DOMAINS, TOTAL_QUERIES ),
		domains: named( 'domain', DOMAINS, TOTAL_QUERIES ),
		source_ip_counts: named( 'ip', SOURCE_IPS, TOTAL_QUERIES ),
		datacenter_counts: previewDistribution(
			DATACENTERS.map( ( dc ) => dc.code ),
			TOTAL_QUERIES
		).map( ( { value }, index ) => ( {
			count: value,
			info: DATACENTERS[ index ],
		} ) ),
		transport_protocol: named(
			'protocol',
			[ 'UDP', 'TCP', 'DoH', 'DoT' ],
			TOTAL_QUERIES
		),
		ip_version_counts: named(
			'version',
			[ 'IPv4', 'IPv6' ],
			TOTAL_QUERIES
		),
		response_code: named(
			'code',
			[ 'NOERROR', 'NXDOMAIN', 'SERVFAIL', 'REFUSED' ],
			TOTAL_QUERIES
		),
	},
} );

/**
 * `getDNSQueryStatistics` envelope — the singleton counter tiles. Field names
 * matter: `useDnsKeyMetrics` reads `total_count_query` / `average_queries_per_second`
 * / `unique_source_ips` / `datacenter_queries` — not the more obvious
 * `total_queries` / `queries_per_second` a first pass at this used, which left
 * three of the four tiles reading their `?? 0` fallback.
 *
 * The `*_series` fields use the shape `buildDnsKeyMetrics` expects, one
 * `{ period, value }` point per chart bucket. A payload without them reads as
 * an empty series (the decorative placeholder).
 *
 * @param {string} period selected range key (e.g. '24h').
 */
export const buildPreviewDnsQueryStatistics = ( period ) => ( {
	data: {
		total_count_query: TOTAL_QUERIES,
		average_queries_per_second: 14.9,
		unique_source_ips: 38_412,
		datacenter_queries: DATACENTERS.length,
		// The window before the period, so the locked preview shows the change
		// badges too (one tile unchanged, which draws none). Left out for 30d,
		// as the panel does.
		...( period === '30d'
			? {}
			: {
					prev_total_count_query: Math.round( TOTAL_QUERIES / 1.18 ),
					prev_average_queries_per_second: 15.6,
					prev_unique_source_ips: 36_900,
					prev_datacenter_queries: DATACENTERS.length,
			  } ),
		total_count_query_series: previewSeries( period, {
			min: 8_000,
			max: 62_000,
			seed: 51,
		} ),
		average_queries_per_second_series: previewSeries( period, {
			min: 8,
			max: 22,
			seed: 52,
		} ),
		unique_source_ips_series: previewSeries( period, {
			min: 900,
			max: 2_400,
			seed: 53,
		} ),
		datacenter_queries_series: previewSeries( period, {
			min: 1,
			max: DATACENTERS.length,
			seed: 54,
		} ),
	},
} );

// Unlike `buildPreviewDnsAnalytics`'s flat `{ field, count }` rows, this
// query's consumer (`useDnsTrafficAnalytics` → `transformDnsTabsData`) pivots
// a TIME SERIES per label: one row per label, `items: [{ period, count }]`,
// which it groups into `{ name, [label]: count }` chart points. A flat count
// (no `items`, no time buckets) silently produces zero chart points — the
// same bug class the value-aware emptiness checks exist to catch, just one
// query layer removed from where those checks actually run.
const namedSeries = ( key, labels, period, seed ) =>
	labels.map( ( label, index ) => ( {
		[ key ]: label,
		items: previewSeries( period, {
			min: 20,
			max: Math.max(
				40,
				Math.round( TOTAL_QUERIES / labels.length / 20 )
			),
			seed: seed + index,
		} ).map( ( { period: p, value } ) => ( { period: p, count: value } ) ),
	} ) );

/**
 * Per-tab breakdown envelope. The label field differs per tab, matching the
 * `itemNameKey` each tab's config declares (`constants.js` `DNS_QUERIES_TABS`).
 *
 * @param {string} type   one of `QUERIES_KEY`.
 * @param {string} period selected range key (e.g. '24h') — the chart's x-axis.
 */
export const buildPreviewDnsBreakdown = ( type, period ) => {
	const byType = {
		[ QUERIES_KEY.QUERY_NAME ]: namedSeries( 'domain', DOMAINS, period, 1 ),
		[ QUERIES_KEY.QUERY_TYPE ]: namedSeries(
			'query_type',
			RECORD_TYPES,
			period,
			10
		),
		[ QUERIES_KEY.RESPONSE_CODE ]: namedSeries(
			'response_code',
			[ 'NOERROR', 'NXDOMAIN', 'SERVFAIL', 'REFUSED' ],
			period,
			20
		),
		[ QUERIES_KEY.SOURCE_IP ]: namedSeries(
			'source_ip',
			SOURCE_IPS,
			period,
			30
		),
		[ QUERIES_KEY.DATACENTER ]: namedSeries(
			'datacenter',
			DATACENTER_SERIES,
			period,
			40
		),
	};

	return { data: byType[ type ] ?? [] };
};
