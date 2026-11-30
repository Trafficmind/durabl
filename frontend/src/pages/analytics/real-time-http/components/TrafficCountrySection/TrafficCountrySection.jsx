import { __ } from 'lib/i18n';

import { CountryTrafficSection } from 'components/CountryTrafficSection';
import { useTrafficMap } from './hooks/useTrafficMap';
import { useTrafficByCountry } from './hooks/useTrafficByCountry';

/**
 * Real-time HTTP country section: Traffic map + Top Countries, built on the
 * shared CountryTrafficSection. Keeps the two existing data hooks (both read
 * the shared volume-by-country query, deduped by react-query).
 * @param root0
 * @param root0.period
 * @param root0.metric
 * @param root0.isInitialized
 */
export const TrafficCountrySection = ( {
	period,
	metric,
	isInitialized = false,
} ) => {
	const map = useTrafficMap( { period, metric, isInitialized } );
	const top = useTrafficByCountry( { period, metric, isInitialized } );

	return (
		<CountryTrafficSection
			map={ {
				title: __( 'Traffic map' ),
				subtitle: __( 'Track requests by visitor country' ),
				chartData: map.chartData,
				maxValue: map.maxValue,
				formatValue: map.formatDisplayValue,
				isEmpty: map.isEmpty,
				unavailable: map.unavailable,
				emptyTitle: top.countryConsent?.title,
				emptyDescription: top.countryConsent?.description,
			} }
			countries={ {
				title: __( 'Top countries' ),
				subtitle: __( 'View the countries sending the most requests' ),
				totalLabel: top.totalLabel,
				rows: map.hasData ? top.rows : [],
				other: top.other,
				totalText: top.totalText,
				max: top.max,
				unavailable: top.unavailable,
				isLoading: top.isLoading,
				emptyTitle:
					top.countryConsent?.title ?? __( 'No traffic data yet' ),
				emptyDescription:
					top.countryConsent?.description ??
					__(
						'Traffic statistics will appear when your site receives requests'
					),
			} }
		/>
	);
};
