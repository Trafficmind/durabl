import classNames from 'classnames';
import { token } from 'lib/colors';
import { PageCard } from 'components/PageCard';
import { ChartLegend } from 'components/ChartLegend';
import { AreaChartGraphic } from 'components/graphics/AreaChartGraphic';
import { AreaChartPlaceholder } from 'components/ChartPlaceholder';

import styles from './styles.module.css';

// The axis styling every titled area chart shares (Figma): 12px secondary
// ticks, six Y ticks, no hover cursor.
const CHART_DEFAULTS = {
	margin: { top: 8, left: 15, right: 0 },
	YAxisTickCount: 6,
	XAxisFontSize: 12,
	YAxisFontSize: 12,
	dxYAxis: -4,
	XAxisTickDy: 2,
	XAxisTickMargin: 12,
	hideCursor: true,
};

/**
 * The one template for a titled chart card (Figma): header (title, subtitle,
 * controls), the full-width line, a stacked legend — each series over its
 * figure, six shown (fewer on a row too narrow for them) and the rest behind
 * "+N More" — and the area chart, or
 * its placeholder at the same height while empty.
 *
 * Every PageCard prop (title, subtitle, persistentActions, unavailable, …)
 * passes through. `children` replaces the default chart for a card that
 * draws something else in the same frame (Traffic Activity's bar view).
 *
 * @param {Object}   props
 * @param {Array}    props.legend              stacked legend items
 *                                             `{ key, color, text, value }`
 * @param {number}   [props.legendMaxItems]    shown before "+N More" (6)
 * @param {Function} [props.legendFormatCount] formats the "+N More" sum, for
 *                                             legend items carrying a `count`
 * @param {boolean}  [props.legendValues]      the legend carries figures (true):
 *                                             while empty it keeps their line, so
 *                                             the card is as tall empty as with
 *                                             data; false for a figure-less legend
 * @param {boolean}  props.isEmpty             draw the placeholder
 * @param {string}   props.emptyTitle          placeholder headline
 * @param {string}   props.emptyDescription    placeholder line
 * @param {Object}   [props.emptyProps]        extra placeholder props (axes)
 * @param {number}   [props.height]            chart box height (266)
 * @param {number}   [props.fillHeight]        instead of `height`: the chart takes
 *                                             whatever height the card is
 *                                             stretched to, this the floor (a
 *                                             card level with a neighbour whose
 *                                             height depends on its content)
 * @param {Array}    props.data                chart rows
 * @param {Array}    props.seriesKeys          series to draw
 * @param {Object}   props.colorByLabel        series → colour
 * @param {boolean}  [props.standardAxes]      the app's axis style
 *                                             (AreaChartGraphic's)
 * @param {Object}   [props.chartProps]        AreaChartGraphic overrides
 * @param {Node}     [props.children]          replaces the default chart
 * @param            props.contentClassName
 */
export const AreaChartCard = ( {
	legend = [],
	legendMaxItems = 6,
	legendFormatCount,
	legendValues = true,
	isEmpty,
	emptyTitle,
	emptyDescription,
	emptyProps,
	height = 266,
	fillHeight,
	data,
	seriesKeys,
	colorByLabel,
	standardAxes = false,
	chartProps,
	contentClassName,
	children,
	...cardProps
} ) => {
	const fill = fillHeight !== undefined;

	const renderChart = () => {
		if ( children ) {
			return children;
		}
		if ( isEmpty ) {
			return (
				<AreaChartPlaceholder
					unavailable={ cardProps.unavailable }
					title={ emptyTitle }
					description={ emptyDescription }
					height={ fill ? undefined : height }
					{ ...emptyProps }
				/>
			);
		}
		return (
			<AreaChartGraphic
				data={ data }
				seriesKeys={ seriesKeys }
				colorByLabel={ colorByLabel }
				height={ fill ? '100%' : height }
				XAxisTickColor={ token( 'text-secondary' ) }
				YAxisTickColor={ token( 'text-secondary' ) }
				{ ...CHART_DEFAULTS }
				standardAxes={ standardAxes }
				{ ...chartProps }
			/>
		);
	};

	return (
		<PageCard
			{ ...cardProps }
			contentClassName={ classNames(
				styles.content,
				fill && styles.contentFill,
				contentClassName
			) }
		>
			<ChartLegend
				items={ legend }
				isEmpty={ isEmpty }
				stacked
				maxItems={ legendMaxItems }
				formatCount={ legendFormatCount }
				reserveValueLine={ legendValues }
			/>
			{ fill ? (
				// The fill is absolutely positioned so the chart's 100% height
				// resolves against a laid-out box; as a flex child it would
				// resolve against an indefinite one and collapse.
				<div
					className={ classNames(
						styles.chartWrap,
						styles.chartFill
					) }
					style={ { minHeight: fillHeight } }
				>
					<div className={ styles.chartFillInner }>
						{ renderChart() }
					</div>
				</div>
			) : (
				<div className={ styles.chartWrap }>{ renderChart() }</div>
			) }
		</PageCard>
	);
};
