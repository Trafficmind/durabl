import { useMemo } from '@wordpress/element';
import { getCountryName } from 'lib/countries';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import {
	useCountryStatisticApi,
	useLoadTimeByCountryApi,
} from '../../../hooks/useVisitorAnalyticsApi';

const METRIC_VISITS = 'visits';
const METRIC_LOAD = 'page_load_time';

/**
 * Traffic Map view-model. Reuses the per-country visitor totals and shapes them
 * for the MapChart (mirrors the Real-time HTTP Traffic Map, visitor data).
 * Page-load reads the load-time-by-country endpoint (carries a `load_time`
 * measure); visits/page-views share one endpoint, toggled by flag. The map
 * itself colours by request count in every mode.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {string}  [root0.metric]      'visits' | 'page_views' | 'page_load_time'
 * @param {boolean} root0.isInitialized
 */
export const useVisitorTrafficMap = ( {
	period,
	metric = METRIC_VISITS,
	isInitialized = true,
} ) => {
	const isLoad = metric === METRIC_LOAD;

	const { data: countryData, unavailable: countryDown } =
		useCountryStatisticApi( {
			period,
			isVisitStatistic: metric === METRIC_VISITS,
			isInitialized: isInitialized && ! isLoad,
		} );
	const { data: loadData, unavailable: loadDown } = useLoadTimeByCountryApi( {
		period,
		isInitialized: isInitialized && isLoad,
	} );

	const data = isLoad ? loadData : countryData;

	const chartData = useMemo(
		() =>
			data.map( ( stat ) => ( {
				value: stat.count,
				name: getCountryName( stat.country ) || stat.country,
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
		// Only the read behind the selected metric is drawn here.
		unavailable: isLoad ? loadDown : countryDown,
		chartData,
		maxValue,
		// Both underlying queries keep the prior period's data while refetching
		// (keepPreviousData), so `hasData` alone is enough: true immediately on
		// first mount (no data yet → empty state, no flash of the "populated"
		// look) and stays true across a period/metric switch until the new
		// result actually lands.
		hasData,
		isEmpty: ! hasData,
	};
};
