import { __ } from 'lib/i18n';

import { AreaChartCard } from 'components/AreaChartCard';
import { HeaderSelect } from 'components/HeaderSelect';
import { useTrafficDistribution } from './hooks/useTrafficDistribution';

import styles from './styles.module.css';

// Card 447px tall (Figma), level with Visitors online: 16 padding + 47 header
// + 16 gap + 1 divider + 16 gap + 43 stacked legend + 16 gap + 276 chart + 16
// padding.
const CHART_HEIGHT = 276;

export const TrafficDistribution = ( {
	period,
	metric,
	isInitialized = false,
} ) => {
	const {
		unavailable,
		dimension,
		setDimension,
		dimensionOptions,
		areaData,
		seriesKeys,
		colorByLabel,
		getSeriesName,
		legend,
		formatCount,
		formatterType,
		yAxis,
		isEmpty,
	} = useTrafficDistribution( { period, metric, isInitialized } );

	return (
		<AreaChartCard
			unavailable={ unavailable }
			className={ styles.card }
			title={ __( 'Request distribution' ) }
			subtitle={ __(
				'Break down incoming requests by the selected category'
			) }
			persistentActions={
				<HeaderSelect
					options={ dimensionOptions }
					value={ dimension }
					onChange={ setDimension }
				/>
			}
			legend={ legend }
			legendFormatCount={ formatCount }
			isEmpty={ isEmpty }
			emptyTitle={ __( 'No traffic data yet' ) }
			emptyDescription={ __(
				'Traffic statistics will appear when your site receives requests'
			) }
			height={ CHART_HEIGHT }
			data={ areaData }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ {
				getTooltipName: getSeriesName,
				formatterType,
				...( yAxis && {
					yTicks: yAxis.ticks,
					yDomain: yAxis.domain,
					yTickFormatter: yAxis.formatter,
				} ),
			} }
		/>
	);
};
