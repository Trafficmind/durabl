import { useMemo } from '@wordpress/element';
import { useAppContext } from 'providers/AppProvider';
import { getCountryName } from 'lib/countries';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { METRIC_CONFIG, TRAFFIC_METRICS } from '../../../../constants';
import { useVolumeByCountryApi } from '../../../hooks/useRealTimeHttpApi';

/**
 * Global Traffic Map view-model. Reuses the shared volume-by-country query and
 * shapes it for the MapChart.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {string}  root0.metric
 * @param {boolean} root0.isInitialized
 */
export const useTrafficMap = ( { period, metric, isInitialized } ) => {
	const { getThemeColor } = useAppContext();
	const metricConfig =
		METRIC_CONFIG[ metric ] ?? METRIC_CONFIG[ TRAFFIC_METRICS.REQUESTS ];

	const { data, unavailable } = useVolumeByCountryApi( {
		period,
		metric,
		isInitialized,
	} );

	const chartData = useMemo(
		() =>
			data.map( ( stat ) => ( {
				value: stat.value,
				name: getCountryName( stat.label ),
			} ) ),
		[ data ]
	);

	const maxValue = useMemo(
		() => Math.max( ...chartData.map( ( country ) => country.value ), 0 ),
		[ chartData ]
	);

	// Value-aware, not existence-only: the query can return rows for every
	// known country at 0, which would otherwise read as "has data".
	const hasData = hasNonZeroValue( chartData, [ 'value' ] );

	return {
		unavailable,
		getThemeColor,
		formatDisplayValue: metricConfig.formatDisplayValue,
		chartData,
		maxValue,
		// The underlying query keeps the prior period's data while refetching
		// (keepPreviousData), so `hasData` alone is enough: true immediately on
		// first mount (no data yet → empty state, no flash of the "populated"
		// look) and stays true across a period switch until the new period's
		// result actually lands.
		hasData,
		isEmpty: ! hasData,
	};
};
