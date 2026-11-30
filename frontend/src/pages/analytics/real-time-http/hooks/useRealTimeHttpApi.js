import {
	useQuery,
	useQueryClient,
	keepPreviousData,
} from '@tanstack/react-query';
import {
	getTrafficOverTime,
	getVolumeBySource,
	getTrafficOnline,
	getVolumeByCountry,
	getUniqueUsersTotal,
	getUniqueUsersOverTime,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { ONLINE_REFRESH_MS } from 'lib/onlineChart';

/**
 * Data layer for the Real-time HTTP tab — TanStack query wrappers grouped by area.
 */

/**
 * Traffic over time for a single metric/source. Used by the KPI cards (all
 * metric totals) and Traffic Distribution (per-dimension series).
 * @param root0
 * @param root0.period
 * @param root0.metric
 * @param root0.source
 * @param root0.isInitialized
 */
export const useTrafficOverTimeApi = ( {
	period,
	metric,
	source,
	isInitialized = true,
} ) => {
	const query = useQuery( {
		queryKey: queryKeys.volumeOverTime( { period, metric, source } ),
		queryFn: () => getTrafficOverTime( { period, metric, source } ),
		enabled: !! isInitialized,
	} );

	return {
		data: query.data && typeof query.data === 'object' ? query.data : null,
		unavailable: query.isError,
	};
};

/**
 * Distinct visitors for the Users card: the window total with the previous
 * window's (`prev_total` is null where none is kept) and the per-interval series.
 * Distinct counts do not add up, so the total is never derived from the series.
 * `unavailable` follows the total's read (failed, or unknown): the series only
 * draws the sparkline.
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useUniqueUsersApi = ( { period, isInitialized = true } ) => {
	const total = useQuery( {
		queryKey: queryKeys.uniqueUsersTotal( { period } ),
		queryFn: () => getUniqueUsersTotal( { period } ),
		enabled: !! isInitialized,
	} );
	const series = useQuery( {
		queryKey: queryKeys.uniqueUsersOverTime( { period } ),
		queryFn: () => getUniqueUsersOverTime( { period } ),
		enabled: !! isInitialized,
	} );

	// `total: null` is the local source saying it cannot count visitors (its log
	// omits ordinary requests): unknown, so it reads like a failed read.
	const answered =
		total.data &&
		typeof total.data === 'object' &&
		null !== total.data.total;

	return {
		total: answered ? total.data : null,
		series: Array.isArray( series.data ) ? series.data : [],
		unavailable: total.isError || ( !! total.data && ! answered ),
	};
};

/**
 * Live "online now" traffic — headline count + per-minute requests chart,
 * polled on an interval.
 * @param root0
 * @param root0.isInitialized
 */
export const useDomainOnlineWidgetApi = ( { isInitialized = true } = {} ) => {
	const query = useQuery( {
		queryKey: queryKeys.trafficOnline(),
		queryFn: () => getTrafficOnline(),
		enabled: isInitialized,
		refetchInterval: ONLINE_REFRESH_MS,
	} );

	// `isLoading` (not `isFetching`) — true only before the very first result
	// ever arrives, not on every interval poll — so the card can hold off on
	// its "no data" empty state during that first load instead of flashing it
	// right before real rows land.
	return {
		data: query.data,
		isLoading: query.isLoading,
		unavailable: query.isError,
	};
};

/**
 * Top-N traffic breakdown per source dimension (countries, hosts, paths,
 * browsers, status codes, …) for the Traffic Breakdown block. Returns the
 * bare `{ <source>: [{ label, total }] }` object keyed by dimension.
 * @param root0
 * @param root0.period
 * @param root0.metric
 * @param root0.isInitialized
 */
export const useVolumeBySourceApi = ( {
	period,
	metric,
	isInitialized = true,
} ) => {
	const query = useQuery( {
		queryKey: queryKeys.volumeBySource( { period, metric } ),
		queryFn: () => getVolumeBySource( { period, metric } ),
		enabled: !! isInitialized,
		placeholderData: keepPreviousData,
	} );

	return {
		data: query.data && typeof query.data === 'object' ? query.data : {},
		isLoading: query.isLoading,
		isFetching: query.isFetching,
		unavailable: query.isError,
		// The query holds an answer — a failed refetch keeps the last one — so
		// the card can keep its header controls (PageCard `hasData`).
		hasData: undefined !== query.data,
	};
};

/**
 * Traffic volume by country for a single metric, with a guarded refresh.
 * @param root0
 * @param root0.period
 * @param root0.metric
 * @param root0.isInitialized
 */
export const useVolumeByCountryApi = ( { period, metric, isInitialized } ) => {
	const queryClient = useQueryClient();
	const queryKey = queryKeys.volumeByCountry( { period, metric } );

	const query = useQuery( {
		queryKey,
		queryFn: () => getVolumeByCountry( { period, metric } ),
		enabled: !! isInitialized,
		// Keep the prior period's data while refetching so the map doesn't flash
		// to an empty base map on every period change.
		placeholderData: keepPreviousData,
	} );

	return {
		// Stable array so consumers can `.map`/`.length` before the first fetch
		// resolves (the endpoint returns a bare `[{ label, value }]` list).
		data: Array.isArray( query.data ) ? query.data : [],
		isLoading: query.isLoading,
		isFetching: query.isFetching,
		unavailable: query.isError,
		refresh: () => {
			if ( query.isFetching ) {
				return;
			}
			queryClient.invalidateQueries( { queryKey } );
		},
	};
};
