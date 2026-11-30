import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { AreaChartGraphic } from 'components/graphics/AreaChartGraphic';
import { AreaChartPlaceholder } from 'components/ChartPlaceholder';
import { HeaderSelect } from 'components/HeaderSelect';
import { ChartTooltip } from 'components/ChartTooltip';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { PageCard } from 'components/PageCard';
import { token } from 'lib/colors';
import styles from './styles.module.css';

export const TrafficAnalyticsCard = ( {
	data,
	seriesKeys,
	colorByLabel,
	tooltipDataMaps,
	metricKey,
	metricOptions,
	activeLabel,
	onMetricChange,
	xAxisInterval,
	title = __( 'Traffic Analytics' ),
	subtitle = __( 'Sessions & requests' ),
	height,
	chartHeight = 177,
	// Grow the chart into whatever height the card is stretched to (the
	// Dashboard, where Top Countries beside it sets the row) instead of
	// holding `chartHeight`, which is then the chart's floor.
	fillHeight = false,
	emptyTitle,
	unavailable,
	emptyDescription,
	// The app's axis style (AreaChartGraphic's `standardAxes`).
	standardAxes = false,
	className,
} ) => {
	// The endpoint gap-fills every period with zeros, so an all-zero series is
	// "no data". Blank the data here — in the shared card, not each page's hook
	// — so every consumer trips the chart's "No data available" state instead
	// of drawing a flat baseline.
	const hasData = hasNonZeroValue( data, seriesKeys );
	const chartData = hasData ? data : [];
	const showPlaceholder = !! emptyTitle && ! hasData;
	const chartBox = fillHeight ? '100%' : chartHeight;

	const chart = showPlaceholder ? (
		<AreaChartPlaceholder
			unavailable={ unavailable }
			title={ emptyTitle }
			description={ emptyDescription }
			height={ chartBox }
		/>
	) : (
		<AreaChartGraphic
			data={ chartData }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			tooltipDataMaps={ tooltipDataMaps }
			formatterType="number"
			height={ chartBox }
			margin={ { top: 8, left: 4, right: 0 } }
			YAxisTickCount={ 6 }
			XAxisFontSize={ 12 }
			YAxisFontSize={ 12 }
			showEveryTickNumber={ xAxisInterval }
			XAxisTickColor={ token( 'text-secondary' ) }
			YAxisTickColor={ token( 'text-secondary' ) }
			XAxisTickDy={ 2 }
			XAxisTickMargin={ 12 }
			standardAxes={ standardAxes }
			hoverMarker
			tooltipContent={ ( { active, payload, label } ) =>
				active && payload?.length ? (
					<ChartTooltip
						mutedTitle
						title={ label }
						valueText={ `${ payload[ 0 ].value } ${ activeLabel }` }
					/>
				) : null
			}
		/>
	);

	return (
		<PageCard
			unavailable={ unavailable }
			className={ classNames( styles.card, className ) }
			style={ height ? { height } : undefined }
			title={ title }
			subtitle={ subtitle }
			contentClassName={ styles.chartWrap }
			headClassName={ styles.cardHeader }
			actionsClassName={ styles.actions }
			persistentActions={
				<HeaderSelect
					options={ metricOptions.map( ( option ) => ( {
						value: option.key,
						label: option.label,
					} ) ) }
					value={ metricKey }
					onChange={ onMetricChange }
				/>
			}
		>
			{ fillHeight ? (
				<div
					className={ styles.fillArea }
					style={ { minHeight: chartHeight } }
				>
					<div className={ styles.fillInner }>{ chart }</div>
				</div>
			) : (
				chart
			) }
		</PageCard>
	);
};
