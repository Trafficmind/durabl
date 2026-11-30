import { useQuery, keepPreviousData } from '@tanstack/react-query';
import {
	getThreatsTypesStatistics,
	getThreatsTopStatistics,
	getThreatsByBrowserStatistics,
	getThreatsByCountryStatistics,
} from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * Data layer for the Security Events tab — TanStack query wrappers grouped by area.
 */

/**
 * Threat-type statistics for the period.
 * @param root0
 * @param root0.period
 */
export const useSecurityAnalyticsApi = ( { period } ) => {
	const threatsQuery = useQuery( {
		queryKey: queryKeys.threatTypes( { period } ),
		queryFn: () => getThreatsTypesStatistics( { period } ),
	} );

	return {
		dataThreats: threatsQuery.data || {},
		unavailable: threatsQuery.isError,
	};
};

/**
 * Top threats statistics (count / blocked / requests / country / type /
 * browser). `requests` is every request of the window — the denominator every
 * "share of traffic" on the tab divides by.
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useTopThreatsApi = ( { period, isInitialized } ) => {
	const query = useQuery( {
		queryKey: queryKeys.threatsTop( { period } ),
		queryFn: () => getThreatsTopStatistics( { period } ),
		enabled: !! isInitialized,
	} );

	return {
		data: query.data,
		unavailable: query.isError,
	};
};

/**
 * Threats broken down by browser for the period. Returns rows of
 * `{ label, value, percentage }` (browser token, count, share %).
 * @param root0
 * @param root0.period
 * @param root0.limit  Max rows to request from the API. Omitted means unlimited.
 */
export const useThreatsByBrowserApi = ( { period, limit } = {} ) => {
	const query = useQuery( {
		queryKey: queryKeys.threatsByBrowser( { period, limit } ),
		queryFn: () => getThreatsByBrowserStatistics( { period, limit } ),
	} );

	return {
		data: Array.isArray( query.data ) ? query.data : [],
		unavailable: query.isError,
	};
};

/**
 * Threats broken down by country for the period. Returns rows of
 * `{ label, percentage, value, total_users }` (country code, share %, threat
 * count, unique visitors). Per-country request totals are not exposed here.
 * @param root0
 * @param root0.period
 * @param root0.limit  Max rows to request from the API. Omitted means unlimited.
 */
export const useThreatsByCountryApi = ( { period, limit } = {} ) => {
	const query = useQuery( {
		queryKey: queryKeys.threatsByCountry( { period, limit } ),
		queryFn: () => getThreatsByCountryStatistics( { period, limit } ),
		// v5: hold the previous period's rows while the new one loads (v4's
		// `keepPreviousData: true` is a no-op here).
		placeholderData: keepPreviousData,
	} );

	return {
		data: Array.isArray( query.data ) ? query.data : [],
		unavailable: query.isError,
		isLoading: query.isLoading,
		isFetching: query.isFetching,
	};
};
