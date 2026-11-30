import { ColumnGraphic } from 'components/graphics/ColumnGraphic';
import { ChartTooltip } from 'components/ChartTooltip';
import { ColumnChartPlaceholder } from 'components/ChartPlaceholder';
import { __ } from 'lib/i18n';
import { CHART_ACCENT } from 'lib/colors';
import { AnalyticsChartCard } from '../AnalyticsChartCard';
import { useScoreDistribution } from './hooks/useScoreDistribution';

const BAR_COLOR = CHART_ACCENT;

const COLOR_BY_LABEL = { count: BAR_COLOR };

// Level with Request activity beside it (Figma: both cards 440px): the card adds
// 114px of header and padding to the chart.
const CHART_HEIGHT = 326;
const PLACEHOLDER_HEIGHT = 332.5;

const renderTooltip = ( { active, payload, label } ) => {
	if ( ! active || ! payload || payload.length === 0 ) {
		return null;
	}
	return (
		<ChartTooltip
			title={ __( 'Bot Score' ) + ': ' + label }
			mutedTitle
			valueText={ payload[ 0 ]?.value }
		/>
	);
};

const ScoreDistribution = ( { analytics, unavailable } ) => {
	const { scoreDistributionData, hasScoreDistributionData } =
		useScoreDistribution( { analytics } );

	return (
		<AnalyticsChartCard
			title={ __( 'Bot score distribution' ) }
			subtitle={ __( 'Requests grouped by bot confidence score' ) }
		>
			{ hasScoreDistributionData ? (
				<ColumnGraphic
					data={ scoreDistributionData }
					seriesKeys={ [ 'count' ] }
					colorByLabel={ COLOR_BY_LABEL }
					formatterType="number"
					height={ CHART_HEIGHT }
					// Figma: 20px bars with fully rounded tops.
					barSize={ 20 }
					barRadius={ [ 10, 10, 0, 0 ] }
					scale="point"
					// The Y labels 4px further from the plot than the default
					// (`standardAxes` turns the offset into tick margin), as
					// Request activity beside it has them.
					dxYAxis={ -4 }
					// Every score bucket keeps its label (ColumnGraphic's
					// `standardAxes` note on the automatic interval).
					customTickInterval={ 0 }
					tooltipContent={ renderTooltip }
					hideCursor
					useCalculatedYDomain
					standardAxes
					XAxisFontSize={ 12 }
					XAxisTickMargin={ 12 }
					dyXAxis={ 2 }
					margin={ { top: 10, right: 0, bottom: 0 } }
				/>
			) : (
				<ColumnChartPlaceholder
					unavailable={ unavailable }
					height={ PLACEHOLDER_HEIGHT }
					title={ __( 'No bot score data yet' ) }
					description={ __(
						'Bot score distribution will appear here once requests are analyzed'
					) }
				/>
			) }
		</AnalyticsChartCard>
	);
};

export default ScoreDistribution;
