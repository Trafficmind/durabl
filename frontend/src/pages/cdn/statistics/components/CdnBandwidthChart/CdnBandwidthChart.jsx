import { __ } from 'lib/i18n';
import { token } from 'lib/colors';

import { AreaChartCard } from 'components/AreaChartCard';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { CHART } from '../CdnActivityChart/chart';

import chartStyles from '../../Statistics/styles.module.css';

const CHART_HEIGHT = 247;
const SERIES_NAME = __( 'Bandwidth saved' );

/**
 * "Bandwidth" (Figma 3337:14549): single saved-bandwidth area series on the
 * shared faint grid / secondary axis text, bytes on the Y axis.
 * @param root0
 * @param root0.data
 * @param root0.unavailable
 */
export const CdnBandwidthChart = ( { data = [], unavailable } ) => {
	const points = data.map( ( point ) => ( {
		name: point.name,
		[ SERIES_NAME ]: point.value,
	} ) );
	// `data` is a gap-filled per-bucket series (always populated with
	// zero-value rows), so `points.length === 0` never reflects a real empty
	// state — check whether any bucket actually carries a value instead.
	const isEmpty = ! hasNonZeroValue( points, [ SERIES_NAME ] );

	return (
		<AreaChartCard
			className={ chartStyles.chartCard }
			contentClassName={ chartStyles.chartContent }
			unavailable={ unavailable }
			title={ __( 'Bandwidth' ) }
			subtitle={ __(
				'Monitor CDN bandwidth usage during the selected period'
			) }
			legendValues={ false }
			legend={ [
				{
					key: 'saved',
					color: CHART.accent,
					text: SERIES_NAME,
				},
			] }
			isEmpty={ isEmpty }
			emptyTitle={ __( 'No bandwidth data yet' ) }
			emptyDescription={ __(
				'Bandwidth usage will appear when the CDN serves traffic'
			) }
			height={ CHART_HEIGHT }
			data={ points }
			seriesKeys={ [ SERIES_NAME ] }
			colorByLabel={ { [ SERIES_NAME ]: CHART.accent } }
			standardAxes
			chartProps={ {
				formatterType: 'bytes',
				margin: { top: 7.5, right: 0, bottom: 4.5 },
				YAxisTickCount: 5,
				XAxisTickDy: 5,
				strokeWidth: 1,
				gradientOpacity: 0.2,
				fillOpacity: 1,
				gradientFadeColor: token( 'bg-card' ),
				strokeGlow: true,
				strokeLinecap: 'round',
				anchorXAxisEdgeTicks: true,
				XAxisFontSize: CHART.axisFontSize,
				YAxisFontSize: CHART.axisFontSize,
				gridColor: CHART.gridColor,
				showXAxisLine: false,
				showXAxisTickMarks: false,
			} }
		/>
	);
};
