import { __ } from 'lib/i18n';

import { HeaderSelect } from 'components/HeaderSelect';
import { AreaChartCard } from 'components/AreaChartCard';
import { ChartTooltip } from 'components/ChartTooltip';
import { useEventsSummary } from './hooks/useEventsSummary';

import styles from './styles.module.css';

// Figma: the 438px chart card (Crawl Control Status Code Distribution) —
// the same 266px chart as every full-width chart card.
const CHART_HEIGHT = 266;

// The scale (Figma 10595:231345), as Crawl Control's Status code distribution
// draws it: five value labels in the app's axis style (`standardAxes`),
// right-aligned 12px before the plot rather than Figma's left-aligned 29px
// column; the first time label at the plot's left edge, the last ending at
// its right edge; no axis line and no tick marks, so the lowest grid line is
// drawn like the others.
const CHART_PROPS = {
	margin: { top: 8, right: 0, bottom: 6, left: 0 },
	YAxisTickCount: 5,
	XAxisTickMargin: 17,
	showXAxisLine: false,
	showXAxisTickMarks: false,
	anchorXAxisEdgeTicks: true,
	formatterType: 'number',
};

// "+N More"'s sum as the legend writes its own figures: the whole count.
const formatLegendSum = ( total ) => String( total );

/**
 * Activity report (Events tab, Figma 10595:231335) — security actions over time as an area chart,
 * broken down by the dimension chosen in the header select, with a stacked
 * legend showing per-series totals. Mirrors the redesigned trend cards.
 * @param {Object} props
 * @param {string} props.period page-level selected period.
 */
const EventsSummary = ( { period } ) => {
	const {
		unavailable,
		source,
		setSource,
		sourceOptions,
		seriesKeys,
		dataForGraphic,
		colorByLabel,
		nameByKey,
		legend,
		isEmpty,
	} = useEventsSummary( { period } );

	const renderTooltip = ( { active, payload, label } ) => {
		if ( ! active || ! payload?.length ) {
			return null;
		}
		return (
			<ChartTooltip
				title={ label }
				mutedTitle
				rows={ payload.map( ( entry ) => ( {
					color: colorByLabel[ entry.dataKey ] ?? entry.color,
					text: `${ nameByKey[ entry.dataKey ] ?? entry.dataKey } ${
						entry.value
					}`,
				} ) ) }
			/>
		);
	};

	return (
		<AreaChartCard
			unavailable={ unavailable }
			title={ __( 'Activity report' ) }
			subtitle={ __(
				'Track security actions applied to incoming requests'
			) }
			persistentActions={
				<HeaderSelect
					className={ styles.sourceSelect }
					compact
					options={ sourceOptions }
					value={ source }
					onChange={ setSource }
				/>
			}
			legend={ legend }
			legendFormatCount={ formatLegendSum }
			isEmpty={ isEmpty }
			emptyTitle={ __( 'No security actions yet' ) }
			emptyDescription={ __(
				'Blocks and challenges will appear here when the firewall acts on traffic'
			) }
			height={ CHART_HEIGHT }
			data={ dataForGraphic }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ {
				...CHART_PROPS,
				tooltipContent: renderTooltip,
			} }
		/>
	);
};

export default EventsSummary;
