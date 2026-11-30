import { __ } from 'lib/i18n';

import { AreaChartCard } from 'components/AreaChartCard';
import { HeaderSelect } from 'components/HeaderSelect';
import { axisTimeLabel, timeAxisTicks } from '../../formatAxis';
import { chartAxisProps } from '../../tokens';
import { useAxisFontSize } from '../../hooks/useAxisFontSize';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { useActivityOverview } from './hooks/useActivityOverview';

import styles from './styles.module.css';

// Figma's chart frame: the 224px plot plus its time-label row.
const CHART_HEIGHT = 268;

export const ActivityOverview = ( { period, viewMode } ) => {
	const {
		unavailable,
		hasData,
		dimension,
		setDimension,
		options,
		data,
		seriesKeys,
		colorByLabel,
		legend,
		formatCount,
		formatterType,
		getTooltipName,
	} = useActivityOverview( period, viewMode );
	const axisFontSize = useAxisFontSize();

	// An all-zero series is "no data" — the endpoint gap-fills every period with
	// zeros, which would otherwise draw a flat baseline instead of the
	// empty-state placeholder.
	const isEmpty = ! hasNonZeroValue( data, seriesKeys );

	return (
		<AreaChartCard
			className={ styles.card }
			unavailable={ unavailable }
			hasData={ hasData }
			title={ __( 'Activity overview' ) }
			subtitle={ __(
				'Track requests served from the edge and origin over time'
			) }
			actions={
				<HeaderSelect
					hug
					options={ options }
					value={ dimension }
					onChange={ setDimension }
				/>
			}
			legend={ legend }
			legendFormatCount={ formatCount }
			isEmpty={ isEmpty }
			emptyTitle={ __( 'No cache activity yet' ) }
			emptyDescription={ __(
				'Traffic served by Trafficmind and your origin will appear here'
			) }
			height={ CHART_HEIGHT }
			data={ data }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			chartProps={ {
				getTooltipName,
				formatterType,
				// A 6px bottom margin and a 16px tick margin keep the plot at
				// 224px; the time labels' tops sit 22px under its bottom line,
				// their baseline at 33.5px (Figma).
				margin: { top: 8, right: 0, bottom: 6 },
				XAxisTickMargin: 16,
				XAxisTickDy: 3,
				xTicks: timeAxisTicks( data, period, 7 ),
				xTickLabelFormatter: axisTimeLabel,
				// 1px lines over a 20% fill (Figma).
				strokeWidth: 1,
				gradientOpacity: 0.2,
				...chartAxisProps( axisFontSize ),
			} }
		/>
	);
};
