import { http } from './http';

const R = '/dns/analytics';

/**
 * Comprehensive DNS analytics overview (record-type counts, top domains,
 * source-IP counts, datacenter splits, response-code mix). `items` is the
 * top-N cap forwarded as `limit`.
 * @param root0
 * @param root0.period
 * @param root0.items
 */
export const getDNSQueriesStatistics = ( { period = '24h', items = 5 } = {} ) =>
	http
		.get( `${ R }/request`, {
			period,
			limit: Number( items ) || 5,
		} )
		.then( ( data ) => ( { data } ) );

/**
 * Singleton DNS-query counters: total queries, avg /s, unique source IPs,
 * and unique serving datacenters.
 * @param root0
 * @param root0.period
 */
export const getDNSQueryStatistics = ( { period = '24h' } = {} ) =>
	http
		.get( `${ R }/query-statistic`, { period } )
		.then( ( data ) => ( { data } ) );

// No zone among the params: the panel buckets by the site's, which the backend adds
// to every outgoing call (see Client\SiteTimeZone).
const tabFetcher =
	( segment ) =>
	( { period = '24h' } = {} ) =>
		http
			.get( `${ R }/${ segment }`, { period } )
			.then( ( data ) => ( { data } ) );

export const getDNSQueryName = tabFetcher( 'query-name' );
export const getDNSQueryType = tabFetcher( 'query-type' );
export const getDNSQueryResponseCode = tabFetcher( 'query-response-code' );
export const getDNSQuerySourceIP = tabFetcher( 'query-source-ip' );
export const getDNSQueryDatacenter = tabFetcher( 'query-datacenter' );
