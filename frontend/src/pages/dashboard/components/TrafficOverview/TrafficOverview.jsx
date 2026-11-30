import { __ } from 'lib/i18n';

import { TrafficAnalyticsCard } from 'components/TrafficCards';
import { TopCountries } from 'components/TopCountries';
import { useTrafficOverview } from './hooks/useTrafficOverview';
import { PageContainer } from 'components/PageContainer';

import styles from './styles.module.css';

export const TrafficOverview = ( { period } ) => {
	const {
		metricKey,
		setMetricKey,
		metricOptions,
		activeLabel,
		areaData,
		seriesKeys,
		colorByLabel,
		tooltipDataMaps,
		xAxisInterval,
		countries,
		countriesLoading,
		countryConsent,
		trafficUnavailable,
		countriesUnavailable,
		latency,
		cdnHref,
		cdnHighlight,
	} = useTrafficOverview( { period } );

	return (
		<PageContainer align="stretch" wrap="wrap">
			<TrafficAnalyticsCard
				className={ styles.card }
				title={ __( 'Traffic analytics' ) }
				subtitle={ __(
					'Track visitor sessions and requests over time'
				) }
				data={ areaData }
				seriesKeys={ seriesKeys }
				colorByLabel={ colorByLabel }
				tooltipDataMaps={ tooltipDataMaps }
				metricKey={ metricKey }
				metricOptions={ metricOptions }
				activeLabel={ activeLabel }
				onMetricChange={ setMetricKey }
				xAxisInterval={ xAxisInterval }
				unavailable={ trafficUnavailable }
				fillHeight
				standardAxes
				emptyTitle={ __( 'No traffic data yet' ) }
				emptyDescription={ __(
					'Trends will appear when your site receives traffic'
				) }
			/>

			<TopCountries
				className={ styles.card }
				title={ __( 'Top countries' ) }
				rows={ countries.rows }
				other={ countries.other }
				totalText={ null }
				max={ countries.max }
				unavailable={ countriesUnavailable }
				isLoading={ countriesLoading }
				emptyTitle={ countryConsent?.title }
				emptyDescription={ countryConsent?.description }
				latency={ latency }
				valueLabel={ __( 'Sessions' ) }
				cdnHref={ cdnHref }
				cdnHighlight={ cdnHighlight }
			/>
		</PageContainer>
	);
};
