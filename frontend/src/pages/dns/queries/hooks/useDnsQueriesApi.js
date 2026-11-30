import { useQuery } from '@tanstack/react-query';
import {
	getDNSQueriesStatistics,
	getDNSQueryStatistics,
	getDNSQueryName,
	getDNSQueryType,
	getDNSQueryResponseCode,
	getDNSQuerySourceIP,
	getDNSQueryDatacenter,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { usePageGate } from 'hooks/useFeatureGate';
import { QUERIES_KEY } from '../constants';
import {
	buildPreviewDnsAnalytics,
	buildPreviewDnsQueryStatistics,
	buildPreviewDnsBreakdown,
} from './previewDnsQueries';

const EMPTY_ARRAY = [];

/**
 * Data layer for the DNS Queries tab — TanStack query wrappers grouped by area.
 *
 * While the page is locked every query is disabled, so each hands its
 * consumers a sample payload through `placeholderData` instead of leaving the
 * lists, map and counters empty (see `lib/premiumPreview`).
 */

/**
 * Comprehensive DNS analytics overview (record-type counts, top domains, etc.).
 * Pure TanStack wrapper.
 * @param root0
 * @param root0.period
 * @param root0.items
 */
export const useDnsQueriesApi = ( { period, items } ) => {
	const { enabled, preview } = usePageGate( 'dns' );
	const query = useQuery( {
		queryKey: queryKeys.dnsQueriesStatistics( { period, items } ),
		queryFn: () => getDNSQueriesStatistics( { period, items } ),
		select: ( response ) => response?.data ?? {},
		enabled,
		placeholderData: preview ? buildPreviewDnsAnalytics : undefined,
	} );

	return {
		analyticsData: query.data ?? {},
		unavailable: query.isError,
	};
};

/**
 * Singleton DNS-query counters (total queries, avg /s, unique source IPs,
 * unique serving datacenters).
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useDnsQueryStatisticsQuery = ( { period, isInitialized } ) => {
	const { enabled: allowed, preview } = usePageGate( 'dns' );
	const query = useQuery( {
		queryKey: queryKeys.dnsQueryStatistics( { period } ),
		queryFn: () => getDNSQueryStatistics( { period } ),
		enabled: !! isInitialized && allowed,
		select: ( response ) => response?.data ?? {},
		placeholderData: preview
			? () => buildPreviewDnsQueryStatistics( period )
			: undefined,
	} );

	return {
		data: query.data ?? {},
		isError: query.isError,
		error: query.error,
	};
};

const BREAKDOWN_FETCHERS = {
	[ QUERIES_KEY.QUERY_NAME ]: getDNSQueryName,
	[ QUERIES_KEY.QUERY_TYPE ]: getDNSQueryType,
	[ QUERIES_KEY.RESPONSE_CODE ]: getDNSQueryResponseCode,
	[ QUERIES_KEY.SOURCE_IP ]: getDNSQuerySourceIP,
	[ QUERIES_KEY.DATACENTER ]: getDNSQueryDatacenter,
};

/**
 * Per-tab query breakdown (name / type / response code / source IP / datacenter).
 * The API function is selected by the active tab `type`.
 * @param root0
 * @param root0.type
 * @param root0.period
 * @param root0.isInitialized
 */
export const useDnsQueryBreakdownQuery = ( {
	type,
	period,
	isInitialized,
} ) => {
	const fetchFn = BREAKDOWN_FETCHERS[ type ];
	const { enabled: allowed, preview } = usePageGate( 'dns' );

	const query = useQuery( {
		queryKey: queryKeys.dnsQueryBreakdown( { type, period } ),
		queryFn: () => fetchFn( { period } ),
		enabled: !! isInitialized && !! fetchFn && allowed,
		placeholderData: preview
			? () => buildPreviewDnsBreakdown( type, period )
			: undefined,
	} );

	return {
		data: Array.isArray( query.data?.data ) ? query.data.data : EMPTY_ARRAY,
		isLoading: query.isLoading,
		isError: query.isError,
	};
};
