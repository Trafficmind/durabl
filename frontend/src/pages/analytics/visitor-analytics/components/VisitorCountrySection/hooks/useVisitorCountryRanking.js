import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatMillisecondsFixed, formatShortCount } from 'lib/format';
import { useCountryReportsConsent } from 'hooks/useCountryReportsConsent';
import { buildTopCountries } from 'components/TopCountries';
import {
	useCountryStatisticApi,
	useLoadTimeByCountryApi,
} from '../../../hooks/useVisitorAnalyticsApi';

const METRIC_VISITS = 'visits';
const METRIC_LOAD = 'page_load_time';

// Each string in its own `__()` call: Terser folds `cond ? __( a ) : __( b )`
// into `__( cond ? a : b )`, which no extractor can read.
const TOTAL_VISITS = __( 'Total visits' );
const TOTAL_PAGE_VIEWS = __( 'Total page views' );

/**
 * Country Ranking view-model, shaped for the Top Countries card. Page-load
 * ranks countries by average load time (ms) from the load-time endpoint — a
 * ranking of averages, so no "Other" row and no total; visits/page-views rank
 * by request count.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {string}  [root0.metric]      'visits' | 'page_views' | 'page_load_time'
 * @param {boolean} root0.isInitialized
 */
export const useVisitorCountryRanking = ( {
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
	const countryConsent = useCountryReportsConsent();

	const countries = useMemo(
		() =>
			buildTopCountries(
				data.map( ( stat ) => ( {
					code: stat.country,
					value: isLoad ? stat.load_time : stat.count,
				} ) ),
				{
					formatValue: isLoad
						? formatMillisecondsFixed
						: formatShortCount,
					additive: ! isLoad,
				}
			),
		[ data, isLoad ]
	);

	return {
		// Only the read behind the selected metric is drawn here.
		unavailable: isLoad ? loadDown : countryDown,
		...countries,
		totalLabel: metric === METRIC_VISITS ? TOTAL_VISITS : TOTAL_PAGE_VIEWS,
		// Feeds the map's empty state too: both cards draw the same reads.
		countryConsent,
	};
};
