import { useMemo } from '@wordpress/element';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
	getVolumeByCountry,
	getRequestsOverTime,
	getUniqueUsersOverTime,
	getAttackAnalytics,
	getResponseSizeStatistics,
	getResponseSizeOverTime,
	getSecurityTraffic,
	getEventsStatisticsByAction,
	getChallengeSettings,
	updateChallengeSettings,
	getCacheDevModeStatus,
	setCacheDevModeStatus,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { usePageGate } from 'hooks/useFeatureGate';
import { TRAFFIC_ANALYTICS_SOURCES } from '../../constants';
import { lockedRead } from 'lib/premiumPreview';
import { buildPreviewDataTransfer } from './previewDataTransfer';

/**
 * Data layer for the Overview tab — TanStack query wrappers grouped by area.
 */

/**
 * Requests volume grouped by country.
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useRequestsByCountryApi = ( { period, isInitialized } ) => {
	const query = useQuery( {
		// Every country, not a top 10: Top Countries folds the rest into
		// "Other" and sums the total, both of which need the whole list. The
		// same unlimited read the Real-time HTTP map makes, so one key.
		queryKey: queryKeys.volumeByCountry( { period } ),
		queryFn: () => getVolumeByCountry( { period } ),
		enabled: isInitialized,
	} );

	return {
		data: Array.isArray( query.data ) ? query.data : [],
		unavailable: query.isError,
		refresh: query.refetch,
	};
};

/**
 * Unique-users and requests over-time series.
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useRequestAnalyticsApi = ( { period, isInitialized } ) => {
	const visitorsQuery = useQuery( {
		queryKey: queryKeys.uniqueUsersOverTime( { period } ),
		queryFn: () => getUniqueUsersOverTime( { period } ),
		enabled: isInitialized,
	} );

	const requestsQuery = useQuery( {
		queryKey: queryKeys.requestsOverTime( { period } ),
		queryFn: () => getRequestsOverTime( { period } ),
		enabled: isInitialized,
	} );

	return {
		visitorsData: Array.isArray( visitorsQuery.data )
			? visitorsQuery.data
			: [],
		requestsData: Array.isArray( requestsQuery.data )
			? requestsQuery.data
			: [],
		// Kept apart: the card draws one metric at a time, so only the read
		// behind the *selected* metric decides whether it has anything.
		visitorsUnavailable: visitorsQuery.isError,
		requestsUnavailable: requestsQuery.isError,
	};
};

/**
 * Attack analytics over time.
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useAttackAnalysisApi = ( { period, isInitialized } ) => {
	const query = useQuery( {
		queryKey: queryKeys.attackAnalytics( { period } ),
		queryFn: () => getAttackAnalytics( { period } ),
		enabled: !! isInitialized,
	} );

	return {
		rows: Array.isArray( query.data ) ? query.data : [],
		loading: query.isLoading,
		unavailable: query.isError,
	};
};

/**
 * Response size over time, split by WAF risk bucket — the Bandwidth chart, on any plan.
 * Each point carries `value` (the total) and the five buckets in bytes.
 *
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useBandwidthTotalApi = ( { period, isInitialized } ) => {
	const query = useQuery( {
		queryKey: queryKeys.responseSizeOverTime( { period } ),
		queryFn: () => getResponseSizeOverTime( { period } ),
		enabled: isInitialized,
	} );
	const values = Array.isArray( query.data ) ? query.data : [];

	return {
		values,
		total: values.reduce(
			( sum, point ) => sum + Number( point.value ?? 0 ),
			0
		),
		unavailable: query.isError,
	};
};

/**
 * Cached vs uncached split — the Bandwidth Saved card.
 *
 * The backend answers 402 on a plan without `caching`, so while locked the
 * query is off and a sample is shown instead.
 *
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useDataTransferAnalyticsApi = ( { period, isInitialized } ) => {
	const { enabled, preview } = usePageGate( 'caching' );
	const query = useQuery( {
		queryKey: queryKeys.responseSizeStats( { period } ),
		queryFn: () => getResponseSizeStatistics( { period } ),
		enabled: isInitialized && enabled,
	} );
	const previewData = useMemo(
		() => ( preview ? buildPreviewDataTransfer( period ) : null ),
		[ preview, period ]
	);
	const { data, isError } = lockedRead( previewData, query );

	return {
		unlocked: enabled,
		values: Array.isArray( data?.values ) ? data.values : [],
		totalCached: data?.total_cached ?? 0,
		totalUncached: data?.total_uncached ?? 0,
		unavailable: isError,
	};
};

/**
 * Security traffic for the active source filter (or per-action events when
 * the Action filter is selected).
 * @param root0
 * @param root0.filter
 * @param root0.period
 * @param root0.isInitialized
 */
export const useTrafficAnalysisApi = ( { filter, period, isInitialized } ) => {
	const isActionFilter = filter === TRAFFIC_ANALYTICS_SOURCES.ACTION;

	const query = useQuery( {
		queryKey: isActionFilter
			? queryKeys.eventsStatistics( { period } )
			: queryKeys.securityTraffic( { source: filter, period } ),
		queryFn: () =>
			isActionFilter
				? getEventsStatisticsByAction( { period } )
				: getSecurityTraffic( { source: filter, period } ),
		enabled: !! isInitialized,
	} );

	return {
		rows: Array.isArray( query.data ) ? query.data : [],
		loading: query.isLoading,
		unavailable: query.isError,
	};
};

// ── Mode cards: Under Attack Mode (global challenge) ──────────────────────
export const useUnderAttackQuery = () =>
	useQuery( {
		queryKey: queryKeys.challengeSettings(),
		queryFn: getChallengeSettings,
	} );

export const useUpdateUnderAttackMutation = () => {
	const qc = useQueryClient();
	const key = queryKeys.challengeSettings();
	return useMutation( {
		mutationFn: ( enabled ) => updateChallengeSettings( { enabled } ),
		// Optimistic: flip the toggle immediately, roll back on failure. No
		// refetch on settle — the optimistic value is the source of truth, so
		// reconciling would just fire a second request.
		onMutate: async ( enabled ) => {
			await qc.cancelQueries( { queryKey: key } );
			const previous = qc.getQueryData( key );
			qc.setQueryData( key, { ...( previous ?? {} ), enabled } );
			return { previous };
		},
		onError: ( _err, _enabled, ctx ) =>
			qc.setQueryData( key, ctx?.previous ),
	} );
};

// ── Mode cards: Development Mode (cache) ──────────────────────────────────
// `enabled` is the caching gate: the route is entitlement-gated
// (`CachingController`), so on a plan without it the read could only answer 402.
export const useDevModeQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.cacheDevMode(),
		queryFn: getCacheDevModeStatus,
		enabled,
		// Panel-proxied, and on an installation with no domain bound it answers
		// 409 "site not registered" every time — a standing configuration state,
		// not an outage, so the page banner would be pinned on for good and say
		// nothing about the cards below it. The card itself stays inert, which
		// is the report. (See `lib/queryErrors.js` for the opt-out.)
		meta: { skipErrorBanner: true },
	} );

export const useUpdateDevModeMutation = () => {
	const qc = useQueryClient();
	const key = queryKeys.cacheDevMode();
	return useMutation( {
		mutationFn: ( status ) => setCacheDevModeStatus( { status } ),
		onMutate: async ( status ) => {
			await qc.cancelQueries( { queryKey: key } );
			const previous = qc.getQueryData( key );
			qc.setQueryData( key, {
				...( previous ?? {} ),
				data: { ...( previous?.data ?? {} ), status },
			} );
			return { previous };
		},
		onError: ( _err, _status, ctx ) =>
			qc.setQueryData( key, ctx?.previous ),
	} );
};
