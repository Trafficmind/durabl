import { useMemo } from '@wordpress/element';
import { formatBytes, formatShortCount } from 'lib/format';
import { useCountryReportsConsent } from 'hooks/useCountryReportsConsent';
import { buildTopCountries } from 'components/TopCountries';
import { METRIC_CONFIG, TRAFFIC_METRICS } from '../../../../constants';
import { useVolumeByCountryApi } from '../../../hooks/useRealTimeHttpApi';

/**
 * Top Countries view-model: the busiest countries for the selected metric,
 * the rest as "Other", and the total under a label that names the metric.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {string}  root0.metric
 * @param {boolean} root0.isInitialized
 */
export const useTrafficByCountry = ( { period, metric, isInitialized } ) => {
	const metricConfig =
		METRIC_CONFIG[ metric ] ?? METRIC_CONFIG[ TRAFFIC_METRICS.REQUESTS ];

	const { data, unavailable, isLoading } = useVolumeByCountryApi( {
		period,
		metric,
		isInitialized,
	} );
	const countryConsent = useCountryReportsConsent();

	const countries = useMemo(
		() =>
			buildTopCountries(
				data.map( ( stat ) => ( {
					code: stat.label,
					value: stat.value,
				} ) ),
				{
					// One decimal ("23.2K"), as on the Dashboard card.
					formatValue:
						metric === TRAFFIC_METRICS.DATA_TRANSFER
							? formatBytes
							: formatShortCount,
				}
			),
		[ data, metric ]
	);

	return {
		unavailable,
		isLoading,
		// Feeds the map's empty state too: both cards draw this one read.
		countryConsent,
		totalLabel: metricConfig.countryTotalLabel,
		...countries,
	};
};
