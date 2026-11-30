import { __ } from 'lib/i18n';
import { TrafficAnalyticsCard } from 'components/TrafficCards';
import { useRequestAnalytics } from './hooks/useRequestAnalytics';
import styles from './styles.module.css';

// The chart's floor: a 412 card (Figma) with a one-line subtitle — 16 padding
// + 47 header + 16 gap + 1 header divider + 16 gap + 300 chart + 16 padding.
// The card is not fixed at 412: a subtitle that wraps on a narrow screen makes
// it taller instead of squeezing the chart into the padding, and the chart
// fills a row that Top Countries beside it makes taller.
const CHART_HEIGHT = 300;

export const RequestAnalytics = ( { period, isInitialized = false } ) => {
	const {
		unavailable,
		metricKey,
		setMetricKey,
		metricOptions,
		activeLabel,
		areaData,
		seriesKeys,
		colorByLabel,
		tooltipDataMaps,
	} = useRequestAnalytics( { period, isInitialized } );

	return (
		<TrafficAnalyticsCard
			unavailable={ unavailable }
			data={ areaData }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			tooltipDataMaps={ tooltipDataMaps }
			metricKey={ metricKey }
			metricOptions={ metricOptions }
			activeLabel={ activeLabel }
			onMetricChange={ setMetricKey }
			standardAxes
			title={ __( 'Traffic analytics' ) }
			subtitle={ __( 'Track sessions and requests over time' ) }
			fillHeight
			chartHeight={ CHART_HEIGHT }
			className={ styles.card }
			emptyTitle={ __( 'No analytics yet' ) }
			emptyDescription={ __(
				'Sessions and requests will appear when visitors arrive'
			) }
		/>
	);
};
