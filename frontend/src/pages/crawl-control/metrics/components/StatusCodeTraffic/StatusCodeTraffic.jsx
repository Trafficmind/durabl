import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/format';
import { AreaChartCard } from 'components/AreaChartCard';
import radius from '../../../common/cardRadius.module.css';
import { useStatusCodeTraffic } from './hooks/useStatusCodeTraffic';

import styles from './styles.module.css';

// Chart box height (Figma 9214:109837): the plot, a 12px gap and the 15px
// time labels, which ends the card 16px below them.
const CHART_HEIGHT = 268;

// Axis layout (Figma 9214:109837), the same as "Allowed requests over time"
// above this card. The bottom margin leaves a 224px plot of five 56px rows,
// and the time labels sit 22px under the lowest grid line. The Y labels
// follow the app's axis style (`standardAxes`): right-aligned 12px before the
// plot, the widest one starting at the card content's edge — not Figma's
// left-aligned 29px column, which left short labels far from the plot. The
// first time label starts at the plot's left edge, the last ending at its
// right edge. No axis line and no tick marks: the lowest grid line is the
// baseline, so it is not drawn darker than the others.
const CHART_PROPS = {
	margin: { top: 8, right: 0, bottom: 6, left: 0 },
	YAxisTickCount: 5,
	XAxisTickMargin: 17,
	showXAxisLine: false,
	showXAxisTickMarks: false,
	anchorXAxisEdgeTicks: true,
	formatterType: 'number',
};

const StatusCodeTraffic = ( { filters, period } ) => {
	const {
		legend,
		chartData,
		seriesKeys,
		colorByLabel,
		isEmpty,
		unavailable,
	} = useStatusCodeTraffic( { filters, period } );

	return (
		<AreaChartCard
			// 16px corners (Figma).
			className={ radius.card }
			unavailable={ unavailable }
			contentClassName={ styles.chartContent }
			title={ __( 'Status code distribution' ) }
			subtitle={ __(
				'View responses returned to AI crawlers during the selected period'
			) }
			legend={ legend }
			legendFormatCount={ formatNumberShort }
			isEmpty={ isEmpty }
			emptyTitle={ __( 'No status codes yet' ) }
			emptyDescription={ __(
				'Response status codes will appear when crawlers start making requests'
			) }
			height={ CHART_HEIGHT }
			data={ chartData }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ CHART_PROPS }
		/>
	);
};

export default StatusCodeTraffic;
