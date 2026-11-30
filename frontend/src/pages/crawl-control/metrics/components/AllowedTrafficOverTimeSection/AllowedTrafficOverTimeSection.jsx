import { __ } from 'lib/i18n';

import { AreaChartCard } from 'components/AreaChartCard';
import { HeaderSelect } from 'components/HeaderSelect';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import radius from '../../../common/cardRadius.module.css';
import { useAllowedTrafficOverTimeSection } from './hooks/useAllowedTrafficOverTimeSection';

import styles from './styles.module.css';

const METRIC_TABS = [
	{ key: 'requests', label: __( 'Requests' ) },
	{ key: 'bytes', label: __( 'Bytes' ) },
];

// Chart box height (Figma 9214:109100): the plot, a 12px gap and the 15px
// time labels, which ends the card 16px below them.
const CHART_HEIGHT = 268;

// Axis layout (Figma 9214:109100). The bottom margin leaves a 224px plot of
// five 56px rows, and the time labels sit 22px under the lowest grid line.
// The Y labels follow the app's axis style (`standardAxes`): right-aligned
// 12px before the plot, the widest one starting at the card content's edge —
// not Figma's left-aligned 29px column, which left short labels far from the
// plot. The first time label starts at the plot's left edge, the last ending
// at its right edge. No axis line and no tick marks: the lowest grid line is
// the baseline, so it is not drawn darker than the others.
const CHART_PROPS = {
	margin: { top: 8, right: 0, bottom: 6, left: 0 },
	YAxisTickCount: 5,
	XAxisTickMargin: 17,
	showXAxisLine: false,
	showXAxisTickMarks: false,
	anchorXAxisEdgeTicks: true,
};

const AllowedTrafficOverTimeSection = ( { filters, period } ) => {
	const {
		unavailable,
		source,
		setSource,
		sourceOptions,
		isRequestsMetricType,
		setMetricTypeToRequests,
		setMetricTypeToBytes,
		legend,
		chartData,
		seriesKeys,
		colorByLabel,
		chartFormatterType,
		formatCount,
		isEmpty,
	} = useAllowedTrafficOverTimeSection( { filters, period } );

	return (
		<AreaChartCard
			// 16px corners (Figma).
			className={ radius.card }
			unavailable={ unavailable }
			title={ __( 'Request activity' ) }
			subtitle={ __(
				'Track AI crawler requests over time by selected category'
			) }
			headClassName={ styles.head }
			titleContainerClassName={ styles.titleBlock }
			actionsClassName={ styles.actions }
			contentClassName={ styles.chartContent }
			persistentActions={
				<>
					<HeaderSelect
						className={ styles.sourceSelect }
						options={ sourceOptions }
						value={ source }
						onChange={ setSource }
					/>
					<HeaderSwitcher
						tabs={ METRIC_TABS }
						activeKey={
							isRequestsMetricType ? 'requests' : 'bytes'
						}
						onSelect={ ( key ) =>
							key === 'requests'
								? setMetricTypeToRequests()
								: setMetricTypeToBytes()
						}
						label={ __( 'Metric type' ) }
					/>
				</>
			}
			legend={ legend }
			legendFormatCount={ formatCount }
			isEmpty={ isEmpty }
			emptyTitle={ __( 'No crawler activity yet' ) }
			emptyDescription={ __(
				'AI crawler requests will appear when detected'
			) }
			height={ CHART_HEIGHT }
			data={ chartData }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ { ...CHART_PROPS, formatterType: chartFormatterType } }
		/>
	);
};

export default AllowedTrafficOverTimeSection;
