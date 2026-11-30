import { __ } from 'lib/i18n';

import { AreaChartCard } from 'components/AreaChartCard';
import { axisTimeLabel, timeAxisTicks } from '../../formatAxis';
import { COLORS, chartAxisProps } from '../../tokens';
import { useAxisFontSize } from '../../hooks/useAxisFontSize';
import { useDynamicCacheTimeline } from './hooks/useDynamicCacheTimeline';

import styles from './styles.module.css';

// Figma: a 304px chart block (262px plot + the axis bands), which keeps the
// card level with Traffic source (16px legend + 16px gap + its 272px chart).
const CHART_HEIGHT = 304;

export const DynamicCacheTimeline = ( { period, basis } ) => {
	const { data, seriesName, unavailable } = useDynamicCacheTimeline( period );
	const axisFontSize = useAxisFontSize();

	// No legend: the hook has a single series and no per-series total.
	return (
		<AreaChartCard
			basis={ basis }
			className={ styles.card }
			unavailable={ unavailable }
			title={ __( 'Dynamic cache timeline' ) }
			legend={ [] }
			isEmpty={ data.length === 0 }
			emptyTitle={ __( 'No cache activity yet' ) }
			emptyDescription={ __(
				'Dynamic cache activity will appear as requests are served'
			) }
			height={ CHART_HEIGHT }
			data={ data }
			seriesKeys={ [ seriesName ] }
			colorByLabel={ { [ seriesName ]: COLORS.accent } }
			chartProps={ {
				formatterType: 'number',
				xTicks: timeAxisTicks( data, period, 6 ),
				xTickLabelFormatter: axisTimeLabel,
				...chartAxisProps( axisFontSize ),
				// Figma: 16px between the y labels and the plot (the shared
				// bundle gives 12). The x labels sit 16.5px under the plot at
				// AreaChartCard's own tick offset, as on the app's other
				// charts and Traffic source beside this card.
				margin: { top: 8, right: 0, bottom: 4 },
				dxYAxis: -8,
			} }
		/>
	);
};
