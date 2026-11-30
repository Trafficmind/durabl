import { useQuery } from '@tanstack/react-query';
import {
	getCdnStatistics,
	getRequestsOverTime,
	getSecurityEventsSampled,
	getTrafficOnline,
	getTrafficOverTime,
	getUniqueUsersOverTime,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { ONLINE_REFRESH_MS } from 'lib/onlineChart';

/**
 * Data layer for the Dashboard — TanStack wrappers around the shared traffic
 * endpoints the Real-time HTTP tab also uses (no dedicated dashboard endpoint).
 */

/**
 * Traffic over time. The response carries `total_data` keyed by every metric
 * (requests / data_transfer / page_views / …), each `{ total, prev_total,
 * data: [{ value }] }`, so a single request feeds the Requests / Bandwidth /
 * Page views KPI cards. `metric`/`source` only affect the (unused here) detailed
 * series, so they're fixed defaults.
 * @param root0
 * @param root0.period selected range key (e.g. '24h')
 */
export const useTrafficStatsQuery = ( { period } ) =>
	useQuery( {
		queryKey: queryKeys.volumeOverTime( {
			period,
			metric: 'requests',
			source: 'all',
		} ),
		queryFn: () =>
			getTrafficOverTime( {
				period,
				metric: 'requests',
				source: 'all',
			} ),
	} );

/**
 * Live "online now" count + per-minute requests chart, polled on an interval
 * (same query key as the Real-time HTTP "Visitors Online Right Now" widget, so
 * TanStack serves both cards from one request).
 */
export const useOnlineNowQuery = () =>
	useQuery( {
		queryKey: queryKeys.trafficOnline(),
		queryFn: () => getTrafficOnline(),
		refetchInterval: ONLINE_REFRESH_MS,
	} );

/**
 * Unique-visitors-over-time series ("Sessions" in the Traffic Analytics chart).
 * @param root0
 * @param root0.period selected range key (e.g. '24h')
 */
export const useSessionsSeriesQuery = ( { period } ) =>
	useQuery( {
		queryKey: queryKeys.uniqueUsersOverTime( { period } ),
		queryFn: () => getUniqueUsersOverTime( { period } ),
	} );

/**
 * Requests-over-time series ("Requests" in the Traffic Analytics chart).
 * @param root0
 * @param root0.period selected range key (e.g. '24h')
 */
export const useRequestsSeriesQuery = ( { period } ) =>
	useQuery( {
		queryKey: queryKeys.requestsOverTime( { period } ),
		queryFn: () => getRequestsOverTime( { period } ),
	} );

/**
 * CDN statistics of the installation's CDN storage over the selected period
 * (no bound zone needed). Feeds both the
 * CdnOverview and CdnActivity cards (TanStack dedupes the shared query key, so
 * the two consumers fire a single request). Unwraps the `{ data }` envelope.
 * `enabled` defaults true for every other consumer; the dashboard's CDN
 * section passes its feature gate through so an unlicensed site doesn't fire
 * a request the backend would 402 anyway.
 *
 * Deliberately a distinct name (not `useCdnStatisticsQuery`) from the CDN
 * page's own hook of that name (`cdn/statistics/hooks/useCdnStatisticsApi`):
 * both read the same `cdnStatistics` query key, but this one unwraps `{data}`
 * via `select` while the page's has no `select` and injects a full-page
 * preview fixture — adding `select` here to "match" would silently zero every
 * CDN KPI this card reads.
 * @param root0
 * @param root0.period  selected range key (e.g. '24h')
 * @param root0.enabled whether the query may run.
 */
export const useDashboardCdnStatisticsQuery = ( { period, enabled = true } ) =>
	useQuery( {
		queryKey: queryKeys.cdnStatistics( { period } ),
		queryFn: () => getCdnStatistics( { period } ),
		select: ( response ) => response?.data ?? null,
		enabled,
	} );

/**
 * The latest sampled security events, newest first, for the Firewall Events
 * card. Re-read on the Online Now cadence, since the card says it is live. Its
 * own params (one page of `limit` rows), so it never shares an entry with a
 * page of the WAF Events tab's table.
 * @param root0
 * @param root0.period selected range key (e.g. '24h')
 * @param root0.limit  rows to read
 */
export const useFirewallEventsQuery = ( { period, limit } ) =>
	useQuery( {
		queryKey: queryKeys.securityEventsSampled( {
			_start: 0,
			_end: limit,
			period,
		} ),
		queryFn: () =>
			getSecurityEventsSampled( { _start: 0, _end: limit, period } ),
		refetchInterval: ONLINE_REFRESH_MS,
	} );
