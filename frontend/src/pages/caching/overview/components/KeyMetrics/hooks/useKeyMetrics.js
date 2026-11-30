import { useMemo } from '@wordpress/element';
import { useCachePerformanceQuery } from '../../../hooks/useCacheOverviewApi';
import { keyMetricsTrend } from './keyMetricsTrend';

const sum = ( arr ) => arr.reduce( ( acc, n ) => acc + n, 0 );

/**
 * Key Metrics KPIs (Requests, Data transfer): totals, sparkline series and a
 * period-over-period trend badge for each.
 * @param period
 */
export const useKeyMetrics = ( period ) => {
	const query = useCachePerformanceQuery( { period } );

	const values = useMemo(
		() => query.data?.data?.total ?? [],
		[ query.data ]
	);

	return useMemo( () => {
		const requestSeries = values.map( ( v ) => ( {
			period: v.period,
			value: ( v.cached || 0 ) + ( v.uncached || 0 ),
		} ) );
		const transferSeries = values.map( ( v ) => ( {
			period: v.period,
			value: ( v.cached_bytes || 0 ) + ( v.uncached_bytes || 0 ),
		} ) );

		return {
			isLoading: query.isLoading,
			totalRequests: sum( requestSeries.map( ( p ) => p.value ) ),
			totalBytes: sum( transferSeries.map( ( p ) => p.value ) ),
			requestSeries,
			transferSeries,
			requestTrend: keyMetricsTrend(
				requestSeries.map( ( p ) => p.value )
			),
			transferTrend: keyMetricsTrend(
				transferSeries.map( ( p ) => p.value )
			),
		};
	}, [ values, query.isLoading ] );
};
