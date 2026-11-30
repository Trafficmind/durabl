import { __ } from 'lib/i18n';

import { NoData } from 'components/NoData';
import { AreaChartCard } from 'components/AreaChartCard';
import { useCoreWebVitalsTrend } from './hooks/useCoreWebVitalsTrend';

// Same 266px chart box as Visitor Sessions (Figma).
const CHART_HEIGHT = 266;

/**
 * Core Web Vitals Trend card (Figma 135:9881) — LCP percentiles over time,
 * on the shared AreaChartCard template.
 *
 * Its empty state is the centred "No data" of the other Core Web Vitals
 * cards in the chart's own 266px box, under the empty legend, so the card
 * keeps its height.
 * @param {Object}  props
 * @param {string}  props.period
 * @param {boolean} props.isInitialized
 */
export const CoreWebVitalsTrend = ( { period, isInitialized } ) => {
	const {
		unavailable,
		legend,
		hasData,
		dataForGraphic,
		seriesKeys,
		colorByLabel,
	} = useCoreWebVitalsTrend( { period, isInitialized } );

	return (
		<AreaChartCard
			unavailable={ unavailable }
			title={ __( 'Core Web Vitals trend' ) }
			subtitle={ __( 'Observe Core Web Vitals score changes over time' ) }
			legend={ legend }
			isEmpty={ ! hasData }
			height={ CHART_HEIGHT }
			data={ dataForGraphic }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ {
				// LCP percentiles: milliseconds, as the legend prints them.
				formatterType: 'milliseconds',
				customTickInterval: 3,
			} }
		>
			{ hasData ? null : (
				<NoData height={ CHART_HEIGHT } unavailable={ unavailable } />
			) }
		</AreaChartCard>
	);
};
