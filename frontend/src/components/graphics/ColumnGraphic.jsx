import { useAppContext } from 'providers/AppProvider';
import {
	Bar,
	CartesianGrid,
	Cell,
	ComposedChart,
	Text,
	Tooltip,
	XAxis,
	ReferenceLine,
} from 'recharts';
import { valueLabel } from 'lib/mappings';
import { token } from 'lib/colors';
import { SmartTooltip, SmartYAxis } from './AreaChartGraphic';
import {
	edgeAnchoredTickIndexes,
	estimateLabelWidth,
	niceAxisTicks,
	xLabelMinGap,
} from './graphicUtils';
import {
	standardAxisTickColor,
	measureLabelWidth,
	standardColumnPadding,
	standardColumnTick,
	standardYTickMargin,
} from './standardAxes';
import { useTooltipHover } from './useTooltipHover';
import { NoData } from 'components/NoData';
import useMediaQuery from 'lib/useMediaQuery';

const DEFAULT_PALETTE = [ 'primary', 'success', 'info', 'warning', 'danger' ];

// recharts' default tick size and tick margin, for the X tick marks drawn
// beside their labels on an edge-anchored axis.
const X_TICK_SIZE = 6;
const X_TICK_MARGIN = 2;

export const ColumnGraphic = ( {
	unavailable,
	data,
	seriesKeys: propSeriesKeys,
	palette = DEFAULT_PALETTE,
	formatterType = 'number',
	height = 300,
	showEveryTickNumber = null,
	customTickInterval = null,
	getTooltipName,
	orientation = 'left',
	cursorColor = token( 'border-neutral-high' ),
	// Grid + axis/baseline colour (overridable; Figma uses a fainter tone).
	gridColor = token( 'border-neutral-low' ),
	cursorWidth,
	isDashedCursor = false,
	isDashedGrid = false,
	useCalculatedYDomain = false,
	margin,
	dxXAxis = 0,
	dxYAxis = 0,
	dyXAxis,
	dyYAxis,
	axisLine = false,
	barSize = 24,
	colorByLabel,
	// Optional: colour each bar individually from this key on the data point
	// (single-series charts only). Overrides the per-series fill.
	cellColorKey = null,
	hideXAxis = false,
	hideYAxis = false,
	showGrid = true,
	showReferenceLine = true,
	// Optional dashed vertical marker at one x category (e.g. a threshold),
	// with an optional label above it.
	referenceX = null,
	referenceXLabel,
	referenceXColor = token( 'border-neutral-high' ),
	// Draw the X-axis baseline. Off → the CartesianGrid's 0-line is the only
	// bottom line, so it matches the other grid lines (no darker "main line").
	showXAxisLine = true,
	minPointSizeForZero = 0,
	tooltipContent,
	XAxisTickColor = token( 'text-primary' ),
	YAxisTickColor = token( 'text-primary' ),
	// The app's axis style (`standardAxes.js`): no left margin, so the widest
	// right-aligned Y label starts on the card title's line (`dxYAxis` turns
	// into tick margin), and the tick labels take `text-chart-axis` while the
	// chart draws data, over the tick colours above. On a point scale the outer
	// bars run flush with the plot's edges (`xAxisPadding` is not used) and an
	// end label wider than its bar is anchored to the bar's outer edge, so it
	// stays clear of the Y labels. recharts' automatic interval still tests the
	// end labels centred, finds them past the edges and thins the axis out, so
	// a categorical axis — every bucket labelled — passes
	// `customTickInterval={ 0 }`. With no interval of the caller's own, a
	// point-scale axis is edge-anchored instead, as the area chart's: the
	// labels `edgeAnchoredTickIndexes` picks, spaced by the area chart's label
	// estimate and gap, so the two charts label the same points of one range
	// (Analytics → Overview's Traffic Activity switches between them).
	standardAxes = false,
	XAxisFontSize = 11,
	YAxisFontSize = 12,
	barRadius = [ 0, 0, 0, 0 ],
	hideCursor = false,
	XAxisTickMargin,
	// X-axis scale + pixel padding. Pass scale="point" with
	// xAxisPadding={{ left: barSize/2, right: barSize/2 }} to pin the first
	// and last bars flush to the plot edges (no band-centering gap).
	scale,
	xAxisPadding,
	// X-axis category key + label formatter. Default to the human-readable
	// `name`, but a time series whose labels can repeat across a full-day
	// window (e.g. 08:00 at both ends) MUST key the axis off a unique field
	// (a timestamp) — with scale="point" a duplicated category collapses the
	// d3 scale and the bars stop rendering. Format the unique key for display.
	xDataKey = 'name',
	XAxisTickFormatter = ( value ) => value,
} ) => {
	const { getThemeColor } = useAppContext();
	const hover = useTooltipHover();
	const isXlUp = useMediaQuery( 'xl' );
	const isMdDown = ! useMediaQuery( 'md' );
	const dataLength = data?.length ?? 0;
	const resolvedXAxisInterval =
		typeof customTickInterval === 'number'
			? customTickInterval
			: typeof showEveryTickNumber === 'number' && showEveryTickNumber > 0
			? Math.max( 0, showEveryTickNumber )
			: 'equidistantPreserveStart';
	const minTickGap = isXlUp ? 12 : 28;

	const DEFAULT_MARGIN = {
		top: isXlUp ? 20 : 15,
		right: isXlUp ? 28 : 15,
		left: isXlUp ? 20 : 15,
		bottom: isXlUp ? -9 : -2,
	};

	const mergedMargin = {
		...DEFAULT_MARGIN,
		...( margin || {} ),
		...( standardAxes && { left: 0 } ),
	};

	const seriesKeys =
		propSeriesKeys && propSeriesKeys.length > 0
			? propSeriesKeys
			: dataLength > 0
			? Object.keys( data[ 0 ] ).filter(
					( key ) =>
						key !== 'name' &&
						key !== 'timestamp' &&
						key !== 'sortTime' &&
						key !== 'Total'
			  )
			: [];

	if ( dataLength === 0 || seriesKeys.length === 0 ) {
		return <NoData height={ height } unavailable={ unavailable } />;
	}

	const maxValue = Math.max(
		...data.flatMap( ( item ) =>
			seriesKeys.map( ( key ) => Number( item[ key ] ?? 0 ) )
		)
	);

	// 10% headroom over the tallest bar, rounded up to a tick so the top of the
	// domain is a labelled grid line rather than a second line just above one.
	const yTicks = useCalculatedYDomain
		? niceAxisTicks( maxValue * ( 100 / 90 ), 5, { integer: true } )
		: undefined;
	const yDomain = yTicks
		? [ 0, yTicks[ yTicks.length - 1 ] ]
		: [ 'auto', 'auto' ];

	const standardTickColor = standardAxes
		? standardAxisTickColor( data, seriesKeys )
		: null;
	const standardYTicks = standardAxes && orientation === 'left';
	const standardColumns = standardAxes && scale === 'point';
	const xPadding = standardColumns
		? standardColumnPadding( barSize )
		: xAxisPadding;
	// Edge-anchored: recharts lays out a tick at every point and the renderer
	// keeps the ones `edgeAnchoredTickIndexes` picks. The set depends on the
	// plot width, which only the tick renderer receives, so it is built on the
	// first tick of each width. The axis' own width is that plot width, as on
	// the area chart: the first label starts at the axis' left edge and the
	// last ends at its right one (`standardColumnTick`), which is where the
	// helper puts them, and the bars between sit no further out than it
	// assumes.
	const anchorEdges =
		standardColumns &&
		typeof resolvedXAxisInterval !== 'number' &&
		dataLength > 1;
	const xLabelWidth = anchorEdges
		? data.reduce(
				( longest, row ) =>
					Math.max(
						longest,
						estimateLabelWidth(
							XAxisTickFormatter( row[ xDataKey ] ),
							XAxisFontSize
						)
					),
				0
		  )
		: 0;
	let anchoredTicks = null;
	const isAnchoredTick = ( plotWidth, index ) => {
		if ( anchoredTicks?.plotWidth !== plotWidth ) {
			anchoredTicks = {
				plotWidth,
				indexes: new Set(
					edgeAnchoredTickIndexes( {
						pointCount: dataLength,
						plotWidth,
						labelWidth: xLabelWidth,
						minGap: xLabelMinGap( isXlUp ),
					} )
				),
			};
		}
		return anchoredTicks.indexes.has( index );
	};
	const xTickStyle = {
		fill: standardTickColor ?? XAxisTickColor,
		fontSize: XAxisFontSize,
		fontWeight: 400,
		fontFamily: 'Inter, sans-serif',
		dx: dxXAxis,
		dy: dyXAxis ?? ( isXlUp ? 2 : 10 ),
	};
	// recharts' tick position (`x`, `y`, `verticalAnchor`) with the label
	// anchored as `standardColumnTick` says; `payload.index` is the point.
	// The label keeps recharts' `className`: recharts reads the labels' font
	// size from that node to space them, and without it thins them out.
	const renderStandardXTick = ( {
		className,
		x,
		y,
		verticalAnchor,
		payload,
		width,
	} ) => {
		if ( anchorEdges && ! isAnchoredTick( width, payload?.index ) ) {
			return null;
		}
		const label = String( XAxisTickFormatter( payload?.value ) );
		const anchor = standardColumnTick( {
			x,
			index: payload?.index,
			pointCount: dataLength,
			labelWidth: measureLabelWidth( label, XAxisFontSize ),
			barSize,
		} );
		const text = (
			<Text
				{ ...xTickStyle }
				className={ className }
				x={ anchor.x }
				y={ y }
				verticalAnchor={ verticalAnchor }
				textAnchor={ anchor.textAnchor }
			>
				{ label }
			</Text>
		);
		if ( ! anchorEdges ) {
			return text;
		}
		// recharts would draw a mark at every point; drawn here, a mark goes
		// with its label, on its bar's centre. `y` is the label's: the mark
		// ends the tick margin above it.
		const markEnd = y - ( XAxisTickMargin ?? X_TICK_MARGIN );
		return (
			<g>
				<line
					x1={ x }
					x2={ x }
					y1={ markEnd - X_TICK_SIZE }
					y2={ markEnd }
					stroke={ gridColor }
				/>
				{ text }
			</g>
		);
	};

	return (
		<ComposedChart
			{ ...hover.chartProps }
			data={ data }
			margin={ mergedMargin }
			style={ {
				height,
				width: '100%',
			} }
			responsive
			// recharts v3 makes the svg a Tab stop by default; on a chart whose
			// tooltip follows the pointer it is a stop with nothing to do, as on
			// every other chart (`AreaChartGraphic`).
			accessibilityLayer={ false }
		>
			{ showGrid && (
				<CartesianGrid
					horizontal={ true }
					vertical={ false }
					stroke={ gridColor }
					yAxisId="left"
					strokeDasharray={ isDashedGrid ? '3 3' : undefined }
				/>
			) }
			{ showReferenceLine && (
				<ReferenceLine
					y={ 0 }
					stroke={ gridColor }
					strokeWidth={ 1 }
					yAxisId="left"
				/>
			) }

			{ referenceX !== null && (
				<ReferenceLine
					x={ referenceX }
					yAxisId="left"
					stroke={ referenceXColor }
					strokeWidth={ 1 }
					strokeDasharray="4 4"
					ifOverflow="extendDomain"
					label={
						referenceXLabel
							? {
									value: referenceXLabel,
									position: 'top',
									fill: token( 'text-secondary' ),
									fontSize: 11,
							  }
							: undefined
					}
				/>
			) }

			<XAxis
				hide={ hideXAxis }
				dataKey={ xDataKey }
				interval={ anchorEdges ? 0 : resolvedXAxisInterval }
				minTickGap={ minTickGap }
				tickFormatter={ XAxisTickFormatter }
				tick={ standardColumns ? renderStandardXTick : xTickStyle }
				tickLine={ anchorEdges ? false : { stroke: gridColor } }
				axisLine={ showXAxisLine ? { stroke: gridColor } : false }
				height={ 30 }
				{ ...( XAxisTickMargin !== undefined && {
					tickMargin: XAxisTickMargin,
				} ) }
				{ ...( scale && { scale } ) }
				{ ...( xPadding && { padding: xPadding } ) }
			/>

			<SmartYAxis
				hide={ hideYAxis }
				yAxisId="left"
				orientation={ orientation }
				formatterType={ formatterType }
				showAxisLine={ axisLine }
				tickCount={ 8 }
				dx={ standardYTicks ? 0 : dxYAxis }
				{ ...( standardYTicks && {
					tickMargin: standardYTickMargin( dxYAxis ),
				} ) }
				allowDecimals={ false }
				textAnchor={ orientation === 'left' ? 'end' : 'start' }
				domain={ yDomain }
				{ ...( yTicks && { ticks: yTicks } ) }
				// Every calculated tick keeps its label: `preserveStart` drops
				// one whose label overhangs the plot, which is always the top
				// tick here, as the domain ends on it.
				interval={ yTicks ? 0 : 'preserveStart' }
				dy={ dyYAxis }
				fill={ standardTickColor ?? YAxisTickColor }
				fontSize={ YAxisFontSize }
			/>

			<Tooltip
				{ ...hover.tooltipProps }
				isAnimationActive={ false }
				cursor={
					hideCursor
						? false
						: isDashedCursor
						? {
								stroke: cursorColor,
								strokeWidth: 1,
								strokeDasharray: '3 3',
						  }
						: {
								stroke: cursorColor,
								strokeWidth:
									cursorWidth ??
									( isXlUp ? 24 : isMdDown ? 12 : 14 ),
								opacity: 0.25,
						  }
				}
				content={
					tooltipContent ||
					( ( { active, payload, label } ) => (
						<SmartTooltip
							active={ active }
							payload={ payload }
							label={ label }
							formatterType={ formatterType }
							palette={ palette }
							getThemeColor={ getThemeColor }
							getTooltipName={ getTooltipName }
						/>
					) )
				}
			/>
			{ seriesKeys.map( ( key, idx ) => {
				const color =
					colorByLabel?.[ key ] ||
					getThemeColor( palette[ idx % palette.length ] );
				return (
					<Bar
						key={ key }
						yAxisId="left"
						dataKey={ key }
						stackId="a"
						fill={ color }
						name={ valueLabel( key ) }
						isAnimationActive={ false }
						barSize={ barSize }
						radius={ barRadius }
						minPointSize={ ( value ) =>
							Number( value ) === 0 ? minPointSizeForZero : 0
						}
					>
						{ cellColorKey &&
							data.map( ( entry, i ) => (
								<Cell
									key={ `cell-${ i }` }
									fill={ entry[ cellColorKey ] }
								/>
							) ) }
					</Bar>
				);
			} ) }
		</ComposedChart>
	);
};
