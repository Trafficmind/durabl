import {
	ResponsiveContainer,
	BarChart,
	Bar,
	XAxis,
	YAxis,
	CartesianGrid,
	Tooltip,
	Rectangle,
} from 'recharts';
import { __ } from 'lib/i18n';
import { formatAxisTickLabel } from 'lib/dates';

import { AreaChartCard } from 'components/AreaChartCard';
import { ColumnChartPlaceholder } from 'components/ChartPlaceholder';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { standardAxisTickColor } from 'components/graphics/standardAxes';
import { CHART, SERIES, ActivityTooltip, activityAxis } from './chart';

import chartStyles from '../../Statistics/styles.module.css';

const CHART_HEIGHT = 247;
const BAR_RADIUS = 8;
const STACK_ORDER = [ 'deletes', 'uploads', 'refresh' ];

/**
 * "Activity over time" (Figma 3337:14477): one stacked bar per bucket for
 * uploads, refreshes and deletions, on the shared faint grid / secondary axis
 * text. Only the top segment of a bar is rounded.
 * @param root0
 * @param root0.data
 * @param root0.unavailable
 */
export const CdnActivityChart = ( { data = [], unavailable } ) => {
	// `data` is a gap-filled per-bucket series (always populated with
	// zero-value rows), so `data.length === 0` never reflects a real empty
	// state — check whether any bucket actually carries a value instead.
	const isEmpty = ! hasNonZeroValue(
		data,
		SERIES.map( ( series ) => series.key )
	);

	// Label every point on short series (7d has 7 buckets — thinning to 6
	// would skip one date and leave uneven gaps); thin only dense series.
	const { rows, ticks, labelAt } = activityAxis(
		data,
		data.length <= 8 ? data.length : 6
	);

	// Figma-width bars on short series, slimmer on dense ones. With
	// scale="point" a bar centres on its point, so half a bar of edge padding
	// pins the outer bars flush to the plot edges.
	const barSize = data.length <= 8 ? 20 : 8;
	// The app's axis style (`standardAxes`), drawn by hand like the bars: the
	// Y labels start at the card's text line (no left margin, right-aligned)
	// and the first X label at the plot's left edge; the colour is the shared
	// one.
	const tickColor = standardAxisTickColor(
		rows,
		SERIES.map( ( series ) => series.key )
	);
	const edgePad = Math.ceil( barSize / 2 );

	const stacked = STACK_ORDER.map( ( key ) =>
		SERIES.find( ( series ) => series.key === key )
	);
	const topKey = ( row ) =>
		[ ...stacked ].reverse().find( ( series ) => row?.[ series.key ] )?.key;

	const renderSegment = ( key ) => ( props ) => (
		<Rectangle
			{ ...props }
			radius={
				topKey( props.payload ) === key
					? [ BAR_RADIUS, BAR_RADIUS, 0, 0 ]
					: 0
			}
		/>
	);

	// Recharts centres tick labels on their category; anchor the endpoint
	// labels inward so the plot can run edge-to-edge without clipping them
	// (same treatment as the shared AreaChartGraphic), lined up with the outer
	// edge of their bar rather than its centre.
	const renderTick = ( tickProps ) => {
		const value = tickProps.payload?.value;
		const isFirst = 0 === value;
		const isLast = data.length - 1 === value;
		let x = tickProps.x;
		if ( isFirst ) {
			x -= barSize / 2;
		} else if ( isLast ) {
			x += barSize / 2;
		}
		return (
			<text
				x={ x }
				y={ tickProps.y }
				dy={ CHART.axisFontSize * 0.71 }
				fill={ tickColor }
				fontSize={ CHART.axisFontSize }
				fontWeight={ 400 }
				textAnchor={
					( isLast && 'end' ) || ( isFirst && 'start' ) || 'middle'
				}
			>
				{ formatAxisTickLabel( labelAt( value ) ) }
			</text>
		);
	};

	// The bars are drawn by hand (stacked, edge-flush), so they replace the
	// card's own area chart; the header and legend come from AreaChartCard.
	return (
		<AreaChartCard
			className={ chartStyles.chartCard }
			contentClassName={ chartStyles.chartContent }
			unavailable={ unavailable }
			title={ __( 'Activity over time' ) }
			subtitle={ __(
				'Track uploads, refreshes and deletions over time'
			) }
			// Stacked legend items without a figure: the series carry no
			// totals here.
			legendValues={ false }
			legend={ SERIES.map( ( series ) => ( {
				key: series.key,
				color: series.color,
				text: series.label,
			} ) ) }
			isEmpty={ isEmpty }
		>
			{ isEmpty ? (
				<ColumnChartPlaceholder
					unavailable={ unavailable }
					title={ __( 'No CDN activity yet' ) }
					description={ __(
						'Uploads, refreshes and deletions will appear after files synchronize'
					) }
					height={ CHART_HEIGHT }
				/>
			) : (
				<ResponsiveContainer width="100%" height={ CHART_HEIGHT }>
					<BarChart
						data={ rows }
						margin={ { top: 7.5, right: 0, left: 0, bottom: 4.5 } }
						accessibilityLayer={ false }
					>
						<CartesianGrid
							vertical={ false }
							stroke={ CHART.gridColor }
						/>
						<XAxis
							dataKey="index"
							scale="point"
							padding={ {
								left: edgePad,
								right: edgePad,
							} }
							ticks={ ticks ?? undefined }
							interval={ 0 }
							tickLine={ false }
							axisLine={ false }
							tickMargin={ 17 }
							tick={ renderTick }
						/>
						<YAxis
							width="auto"
							allowDecimals={ false }
							tickCount={ 5 }
							tickMargin={ 6 }
							tickLine={ false }
							axisLine={ false }
							tick={ {
								fontSize: CHART.axisFontSize,
								fill: tickColor,
							} }
							domain={ [ 0, 'auto' ] }
						/>
						<Tooltip
							cursor={ false }
							isAnimationActive={ false }
							content={ <ActivityTooltip /> }
						/>
						{ stacked.map( ( s ) => (
							<Bar
								key={ s.key }
								dataKey={ s.key }
								name={ s.label }
								fill={ s.color }
								barSize={ barSize }
								stackId="activity"
								shape={ renderSegment( s.key ) }
								isAnimationActive={ false }
							/>
						) ) }
					</BarChart>
				</ResponsiveContainer>
			) }
		</AreaChartCard>
	);
};
