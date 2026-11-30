import { __ } from 'lib/i18n';

import { AreaChartCard } from 'components/AreaChartCard';
import { ColumnGraphic } from 'components/graphics/ColumnGraphic';
import { ColumnChartPlaceholder } from 'components/ChartPlaceholder';
import { HeaderSelect } from 'components/HeaderSelect';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import { ChartTooltip } from 'components/ChartTooltip';
import { useTrafficActivity, VIEWS } from './hooks/useTrafficActivity';

import styles from './styles.module.css';

// Figma 8726:90430: the 323px plot plus the 12px gap and the 15px axis row.
const CHART_HEIGHT = 350;

// Decorative axis labels for the empty-state placeholders (Figma 173:10022 /
// 173:10075) — a 2-day time span across the bottom.
const PLACEHOLDER_X_AXIS = [
	'00:00',
	'04:00',
	'08:00',
	'12:00',
	'16:00',
	'20:00',
	'00:00',
	'04:00',
];
const NETWORK_Y_AXIS = [ '20', '16', '12', '8', '4', '0' ];

// Bar tooltip: time heading + a colored row per verdict category.
const AttackTooltip = ( { active, payload } ) => {
	if ( ! active || ! payload?.length ) {
		return null;
	}
	const point = payload[ 0 ].payload;
	return (
		<ChartTooltip
			title={ point.name }
			mutedTitle
			rows={ point.breakdown.map( ( row ) => ( {
				color: row.color,
				text: `${ row.count } ${ row.text }`,
			} ) ) }
		/>
	);
};

export const TrafficActivity = ( { period, isInitialized = false } ) => {
	const {
		unavailable,
		view,
		setView,
		title,
		subtitle,
		chartType,
		showSource,
		source,
		setSource,
		sourceOptions,
		legend,
		isEmpty,
		areaData,
		seriesKeys,
		colorByLabel,
		getSeriesName,
		barData,
		barXKey,
		barXTickFormatter,
	} = useTrafficActivity( { period, isInitialized } );

	const isNetwork = chartType === 'area';

	const emptyTitle = __( 'No HTTP requests yet' );
	const emptyDescription = __(
		'Traffic events will appear here when available'
	);

	// The Attack Timeline is a bar chart in the same frame: it is passed as
	// the card's chart, the Network Flow uses the card's own area chart.
	const attackChart = isEmpty ? (
		<ColumnChartPlaceholder
			unavailable={ unavailable }
			title={ emptyTitle }
			description={ emptyDescription }
			xAxisLabels={ PLACEHOLDER_X_AXIS }
			height={ CHART_HEIGHT }
		/>
	) : (
		<ColumnGraphic
			data={ barData }
			seriesKeys={ [ 'value' ] }
			xDataKey={ barXKey }
			XAxisTickFormatter={ barXTickFormatter }
			cellColorKey="color"
			formatterType="number"
			height={ CHART_HEIGHT }
			barSize={ 20 }
			barRadius={ [ 8, 8, 0, 0 ] }
			scale="point"
			margin={ { top: 8, right: 0 } }
			XAxisFontSize={ 12 }
			dxYAxis={ -4 }
			XAxisTickMargin={ 4 }
			standardAxes
			hideCursor
			tooltipContent={ AttackTooltip }
		/>
	);

	return (
		<AreaChartCard
			unavailable={ unavailable }
			title={ title }
			subtitle={ subtitle }
			headClassName={ styles.head }
			persistentActions={
				<div className={ styles.actions }>
					{ showSource && (
						<HeaderSelect
							options={ sourceOptions }
							value={ source }
							onChange={ setSource }
						/>
					) }
					<HeaderSwitcher
						tabs={ [
							{
								key: VIEWS.NETWORK,
								label: __( 'Network Flow' ),
							},
							{
								key: VIEWS.ATTACK,
								label: __( 'Attack Timeline' ),
							},
						] }
						activeKey={ view }
						onSelect={ setView }
						label={ __( 'Traffic view' ) }
					/>
				</div>
			}
			legend={ legend }
			isEmpty={ isEmpty }
			emptyTitle={ emptyTitle }
			emptyDescription={ emptyDescription }
			emptyProps={ {
				yAxisLabels: NETWORK_Y_AXIS,
				xAxisLabels: PLACEHOLDER_X_AXIS,
			} }
			height={ CHART_HEIGHT }
			data={ areaData }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ {
				getTooltipName: getSeriesName,
				formatterType: 'number',
			} }
		>
			{ isNetwork ? null : attackChart }
		</AreaChartCard>
	);
};
