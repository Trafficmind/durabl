import { useQuery, keepPreviousData } from '@tanstack/react-query';
import {
	getTotalPageStatistic,
	getPageLoadSummary,
	getAllWebVitalsStatistics,
	getUniqueCountriesAndIPs,
	getResponseSizeOverTime,
	getStatisticCLSValues,
	getStatisticINPValues,
	getWebStatisticCountryWithPageLoad,
	getWebStatisticsWithPageLoad,
	getLCPPercentiles,
	getLCPByElements,
	getWebAnalyticsStatisticMapCountry,
	getWebAnalyticsStatistics,
	getWebAnalyticsStatisticReferer,
	getWebAnalyticsStatisticHost,
	getWebAnalyticsStatisticCountry,
	getWebAnalyticsStatisticPath,
	getWebAnalyticsStatisticBrowser,
} from '@api';
import { queryKeys } from 'lib/queryKeys';

// Visitor Sessions chart: one endpoint per groupable dimension. Each returns
// `[{ <dimension>: label, items: [{ period, count }] }]`.
const SESSION_DIMENSION_FN = {
	referer: getWebAnalyticsStatisticReferer,
	host: getWebAnalyticsStatisticHost,
	country: getWebAnalyticsStatisticCountry,
	path: getWebAnalyticsStatisticPath,
	browser: getWebAnalyticsStatisticBrowser,
};

/**
 * Data layer for the Visitor Analytics tab — TanStack query wrappers grouped by area.
 */

/**
 * Summary metrics for the tab: visits/views totals, page-load summary and all
 * web-vitals statistics.
 *
 * The data-collection flag is deliberately absent from this hook, which every mount of the
 * tab runs: it is the network's setting, so its toggle lives in `DataCollectionToggle` with
 * a query of its own that only a `canManageNetwork()` screen mounts.
 * @param root0
 * @param root0.period
 */
export const useVisitorAnalyticsApi = ( { period } ) => {
	const visitsQuery = useQuery( {
		queryKey: queryKeys.totalPageStats( {
			period,
			isVisitStatistic: true,
		} ),
		queryFn: () =>
			getTotalPageStatistic( {
				period,
				isVisitStatistic: true,
			} ),
	} );

	const viewsQuery = useQuery( {
		queryKey: queryKeys.totalPageStats( {
			period,
		} ),
		queryFn: () => getTotalPageStatistic( { period } ),
	} );

	const pageLoadQuery = useQuery( {
		queryKey: queryKeys.pageLoadSummary( {
			period,
		} ),
		queryFn: () => getPageLoadSummary( { period } ),
	} );

	const vitalsQuery = useQuery( {
		queryKey: queryKeys.allWebVitals( { period } ),
		queryFn: () => getAllWebVitalsStatistics( { period } ),
	} );

	return {
		visitsData: visitsQuery.data,
		viewsData: viewsQuery.data,
		pageLoadData: pageLoadQuery.data,
		vitalsData: vitalsQuery.data,
		isLoading: visitsQuery.isLoading || viewsQuery.isLoading,
	};
};

/**
 * Unique countries and IPs, plus total bandwidth, for the period.
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useAllTabApi = ( { period, isInitialized } ) => {
	const query = useQuery( {
		queryKey: queryKeys.uniqueCountriesIPs( { period } ),
		queryFn: () => getUniqueCountriesAndIPs( { period } ),
		enabled: !! isInitialized,
	} );

	const responseSizeQuery = useQuery( {
		queryKey: queryKeys.responseSizeOverTime( { period } ),
		queryFn: () => getResponseSizeOverTime( { period } ),
		enabled: !! isInitialized,
	} );

	const bandwidth = Array.isArray( responseSizeQuery.data )
		? responseSizeQuery.data.reduce(
				( sum, point ) => sum + Number( point.value ?? 0 ),
				0
		  )
		: 0;

	return {
		unavailable: query.isError,
		data: query.data,
		bandwidth,
	};
};

/**
 * CLS values for the active type/items selection.
 * @param root0
 * @param root0.period
 * @param root0.items
 * @param root0.type
 * @param root0.isInitialized
 */
export const useCLSTabsApi = ( { period, items, type, isInitialized } ) => {
	const query = useQuery( {
		queryKey: queryKeys.clsValues( { period, items, type } ),
		queryFn: () => getStatisticCLSValues( { period, items, type } ),
		enabled: !! isInitialized,
	} );

	return {
		data: query.data ?? [],
		isLoading: query.isLoading,
		unavailable: query.isError,
	};
};

/**
 * INP values for the active type/items selection.
 * @param root0
 * @param root0.period
 * @param root0.items
 * @param root0.type
 * @param root0.isInitialized
 */
export const useINPTabsApi = ( { period, items, type, isInitialized } ) => {
	const query = useQuery( {
		queryKey: queryKeys.inpValues( { period, items, type } ),
		queryFn: () => getStatisticINPValues( { period, items, type } ),
		enabled: !! isInitialized,
	} );

	return {
		data: query.data ?? [],
		isLoading: query.isLoading,
		unavailable: query.isError,
	};
};

/**
 * Core Web Vitals distribution across all metrics — backs the summary card.
 * @param root0
 * @param root0.period
 * @param root0.items
 * @param root0.isInitialized
 */
export const useCoreWebVitalsSummaryApi = ( {
	period,
	items,
	isInitialized,
} ) => {
	const query = useQuery( {
		queryKey: queryKeys.allWebVitals( { period, items } ),
		queryFn: () => getAllWebVitalsStatistics( { period, items } ),
		enabled: !! isInitialized,
	} );

	return {
		data: query.data,
		isLoading: query.isLoading,
		unavailable: query.isError,
	};
};

/**
 * Load time by country (map).
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const useLoadTimeByCountryApi = ( {
	period,
	isInitialized = false,
} ) => {
	const query = useQuery( {
		queryKey: queryKeys.loadTimeByCountry( { period } ),
		queryFn: () => getWebStatisticCountryWithPageLoad( { period } ),
		enabled: isInitialized,
		// Keep the prior period's data while refetching so the map/ranking don't
		// flash empty on every period change.
		placeholderData: keepPreviousData,
	} );

	return {
		unavailable: query.isError,
		data: query.data ?? [],
		isLoading: query.isLoading,
		isFetching: query.isFetching,
		refetch: query.refetch,
	};
};

/**
 * Page-load web statistics for the active items count.
 * @param root0
 * @param root0.period
 * @param root0.items
 * @param root0.isInitialized
 */
export const useLoadTimePageStatisticApi = ( {
	period,
	items,
	isInitialized,
} ) => {
	const query = useQuery( {
		queryKey: queryKeys.webStatisticsWithPageLoad( {
			period,
			items,
		} ),
		queryFn: () => getWebStatisticsWithPageLoad( { period, items } ),
		enabled: !! isInitialized,
	} );

	return {
		data: query.data ?? {},
		isLoading: query.isLoading,
		unavailable: query.isError,
		// The query holds an answer — a failed refetch keeps the last one — so
		// the card can keep its header controls (PageCard `hasData`).
		hasData: undefined !== query.data,
	};
};

/**
 * LCP percentiles over time. Period only — the route takes no row count.
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const usePercentilesLCPGraphApi = ( { period, isInitialized } ) => {
	const query = useQuery( {
		queryKey: queryKeys.lcpPercentiles( { period } ),
		queryFn: () => getLCPPercentiles( { period } ),
		enabled: !! isInitialized,
	} );

	return {
		data: query.data ?? [],
		isLoading: query.isLoading,
		unavailable: query.isError,
	};
};

/**
 * Top LCP elements (most-frequent Largest Contentful Paint candidates).
 * @param root0
 * @param root0.period
 * @param root0.items
 * @param root0.isInitialized
 */
export const useLCPElementsApi = ( { period, items, isInitialized } ) => {
	const query = useQuery( {
		queryKey: queryKeys.lcpElements( { period, items } ),
		queryFn: () => getLCPByElements( { period, items } ),
		enabled: !! isInitialized,
	} );

	return {
		data: query.data ?? [],
		isLoading: query.isLoading,
		unavailable: query.isError,
	};
};

/**
 * Per-country web-analytics statistics (map/ranking).
 * @param root0
 * @param root0.period
 * @param root0.isVisitStatistic true → visits, false → page views
 * @param root0.isInitialized
 */
export const useCountryStatisticApi = ( {
	period,
	isVisitStatistic = false,
	isInitialized = false,
} ) => {
	const keyParams = isVisitStatistic
		? { period, isVisitStatistic: true }
		: { period };

	const query = useQuery( {
		queryKey: queryKeys.webStatMapCountry( keyParams ),
		queryFn: () => getWebAnalyticsStatisticMapCountry( keyParams ),
		enabled: isInitialized,
		// Keep the prior period's data while refetching so the map/ranking don't
		// flash empty on every period change.
		placeholderData: keepPreviousData,
	} );

	return {
		unavailable: query.isError,
		data: query.data ?? [],
		isLoading: query.isLoading,
		isFetching: query.isFetching,
		refetch: query.refetch,
	};
};

/**
 * Web-analytics statistics (per-dimension totals: referers, hosts, browsers,
 * paths, operating systems, device types) for the active items count.
 * @param root0
 * @param root0.period
 * @param root0.items
 * @param root0.isVisitStatistic true → visits, false → page views
 * @param root0.isInitialized
 */
export const usePageStatisticApi = ( {
	period,
	items,
	isVisitStatistic = false,
	isInitialized,
} ) => {
	const keyParams = isVisitStatistic
		? { period, items, isVisitStatistic: true }
		: { period, items };

	const query = useQuery( {
		queryKey: queryKeys.webStatistics( keyParams ),
		queryFn: () => getWebAnalyticsStatistics( keyParams ),
		enabled: !! isInitialized,
	} );

	return {
		data: query.data ?? {},
		isLoading: query.isLoading,
		unavailable: query.isError,
		// The query holds an answer — a failed refetch keeps the last one — so
		// the card can keep its header controls (PageCard `hasData`).
		hasData: undefined !== query.data,
	};
};

/**
 * Visitor sessions grouped by the selected dimension, as a per-value time
 * series. Returns `[{ <dimension>: label, items: [{ period, count }] }]`.
 * @param root0
 * @param root0.period
 * @param root0.dimension        'referer' | 'host' | 'country' | 'path' | 'browser'
 * @param root0.isVisitStatistic true → visits breakdown, false → page-views breakdown
 * @param root0.isInitialized
 */
export const useVisitorSessionsApi = ( {
	period,
	dimension,
	isVisitStatistic = true,
	isInitialized,
} ) => {
	const fetcher =
		SESSION_DIMENSION_FN[ dimension ] ?? SESSION_DIMENSION_FN.referer;

	const query = useQuery( {
		queryKey: queryKeys.visitorSessions( {
			period,
			dimension,
			isVisitStatistic,
		} ),
		queryFn: () =>
			fetcher( {
				period,
				// Match the legacy pages: visits send the flag, page views omit it.
				...( isVisitStatistic ? { isVisitStatistic: true } : {} ),
			} ),
		enabled: !! isInitialized,
		// v5: keep the prior period's data on screen while the new one loads
		// (v4's `keepPreviousData: true` is a no-op here).
		placeholderData: keepPreviousData,
	} );

	return { data: Array.isArray( query.data ) ? query.data : [] };
};

/**
 * Total visits/views over time (single series) — the "All fields" Visitor
 * Sessions view. Shares the totals query key so it reuses the summary hook's
 * cache (visits key carries the flag; page views omit it, matching the summary).
 * @param root0
 * @param root0.period
 * @param root0.isVisitStatistic true → total visits, false → total page views
 * @param root0.isInitialized
 */
export const useVisitsOverTimeApi = ( {
	period,
	isVisitStatistic = true,
	isInitialized,
} ) => {
	const keyParams = isVisitStatistic
		? { period, isVisitStatistic: true }
		: { period };

	const query = useQuery( {
		queryKey: queryKeys.totalPageStats( keyParams ),
		queryFn: () => getTotalPageStatistic( keyParams ),
		enabled: !! isInitialized,
		// v5: keep the prior period's data on screen while the new one loads
		// (v4's `keepPreviousData: true` is a no-op here).
		placeholderData: keepPreviousData,
	} );

	return {
		data: Array.isArray( query.data?.items ) ? query.data.items : [],
		unavailable: query.isError,
	};
};

/**
 * Page-load timing phases over time — the "Page load time" Visitor Sessions
 * view. Returns `[{ time_type, items: [{ period, count }] }]`; shares the
 * page-load-summary key with the tab's summary hook.
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const usePageLoadOverTimeApi = ( { period, isInitialized } ) => {
	const query = useQuery( {
		queryKey: queryKeys.pageLoadSummary( { period } ),
		queryFn: () => getPageLoadSummary( { period } ),
		enabled: !! isInitialized,
		// v5: keep the prior period's data on screen while the new one loads
		// (v4's `keepPreviousData: true` is a no-op here).
		placeholderData: keepPreviousData,
	} );

	return {
		data: Array.isArray( query.data ) ? query.data : [],
		unavailable: query.isError,
	};
};
