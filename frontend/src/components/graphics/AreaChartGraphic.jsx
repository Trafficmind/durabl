import { useId, useMemo } from '@wordpress/element';
import { useAppContext } from 'providers/AppProvider';
import {
	Area,
	AreaChart,
	CartesianGrid,
	Tooltip,
	XAxis,
	YAxis,
} from 'recharts';
import {
	formatBytes,
	formatMillisecondsFixed,
	formatNumberShort,
	token,
} from 'lib/utils';
import { formatAxisTickLabel } from 'lib/dates';
import dataMaps, { valueLabel } from 'lib/mappings';
import {
	crowdsEndAnchoredLabel,
	crowdsStartAnchoredLabel,
	distinctLabelIndexes,
	edgeAnchoredTickIndexes,
	estimateLabelWidth,
	formatValue,
	pointIndexKey,
	pointName,
	tickIndexesByName,
	xLabelMinGap,
} from './graphicUtils';
import { standardAxisTickColor, standardYTickMargin } from './standardAxes';
import { NoData } from 'components/NoData';
import { HoverMarker } from './HoverMarker';
import { renderContent } from './TooltipEdgeProbe';
import { useTooltipHover } from './useTooltipHover';
import styles from './AreaChartGraphic.module.css';
import useMediaQuery from 'lib/useMediaQuery';

// Share of the axis past which an x label is anchored to its end rather than
// centred: about half a label's width on a typical chart, so a centred label
// there would run past the plot's right edge and be clipped.
const NEAR_RIGHT_EDGE = 0.95;

// recharts' default tick size and tick margin, for the X tick marks drawn
// beside their labels (`anchorFirstXAxisTick`, `anchorXAxisEdgeTicks`).
const X_TICK_SIZE = 6;
const X_TICK_MARGIN = 2;

const DEFAULT_PALETTE = [
	'primary',
	'success',
	'info',
	'warning',
	'danger',
	'indigo',
	'purple',
	'pink',
	'orange',
	'teal',
];

export const AreaChartGraphic = ( {
	unavailable,
	data,
	seriesKeys: propSeriesKeys,
	palette = DEFAULT_PALETTE,
	formatterType,
	height = 300,
	width = '100%',
	tooltipDataMaps = dataMaps,
	colorByLabel,
	needGradient = true,
	needTooltip = true,
	tooltipContent,
	customTickInterval = null,
	xTicks = null,
	showEveryTickNumber = null,
	getTooltipName,
	margin,
	YAxisTickCount = 6,
	orientation = 'left',
	showVerticalGrid = false,
	showHorizontalGrid = true,
	YAxisFontSize,
	XAxisFontSize,
	XAxisTickColor = token( 'text-primary' ),
	YAxisTickColor = token( 'text-primary' ),
	// The app's axis style (`standardAxes.js`): no left margin, so the widest
	// right-aligned Y label starts on the card title's line (`dxYAxis` turns
	// into tick margin); the first X label starts at the plot's left edge
	// (`anchorFirstXAxisTick`); the tick labels take `text-chart-axis` while
	// the chart draws data, over the tick colours above.
	standardAxes = false,
	// Grid + axis line colour (overridable per chart; Figma uses a fainter tone).
	gridColor = token( 'border-neutral-low' ),
	// Default hover cursor is the thin dashed guide, not the wide opacity band
	// (the band read as an unwanted "shadow"). Charts opt into hiding it with
	// `hideCursor`; the wide-band branch is kept only for explicit opt-in.
	isDashedCursor = true,
	cursorWidth,
	cursorColor = token( 'border-neutral-high' ),
	hideXAxis = false,
	hideYAxis = false,
	hideCursor = false,
	// The hovered point as a hollow dot with a line fading to the axis, in
	// place of the cursor (Analytics design, Traffic Analytics).
	hoverMarker = false,
	// Draw the X-axis baseline. Off → the CartesianGrid's 0-line is the only
	// bottom line, so it matches the other grid lines (no darker "main line").
	showXAxisLine = true,
	// Draw the 6px X-axis tick marks under the labels. Off → no marks.
	showXAxisTickMarks = true,
	// Start the first X label at the plot's left edge and end the last one
	// at its right edge, the labels between centred on their points and
	// chosen by data index, on a step that leaves the moved edge labels room,
	// so they are evenly spaced and none overlaps (graphicUtils
	// `edgeAnchoredTickIndexes`). Not with `xTicks`; it overrides
	// `customTickInterval` and `showEveryTickNumber`. recharts then lays out
	// a tick at every point, so the tick marks are drawn with the labels.
	anchorXAxisEdgeTicks = false,
	// Start the first point's X label at the plot's left edge instead of
	// centring it there, so it does not run under the Y labels and the corner
	// between the two axes stays empty. With no interval of the caller's own
	// (`customTickInterval`, `showEveryTickNumber`) the axis is edge-anchored
	// instead, as `anchorXAxisEdgeTicks`: recharts' automatic interval spaces
	// its labels as centred ones, so the neighbours of the moved edge labels
	// had to go, and each end showed a gap of two steps. With one, the labels
	// keep that interval, less one the moved first label would crowd
	// (graphicUtils `crowdsStartAnchoredLabel`), whose tick mark goes with
	// it; the last one already ends at the right edge, and a label it would
	// crowd is left out the same way (`crowdsEndAnchoredLabel`). Not with
	// `xTicks`; `anchorXAxisEdgeTicks` starts it already.
	anchorFirstXAxisTick = false,
	// Gap between the chart area and the X-axis tick labels.
	XAxisTickMargin,
	// Vertical offset of the X-axis tick text. Defaults to a larger value on
	// smaller screens; pass a fixed number to keep labels from being pushed
	// out of a fixed-height card (clipped).
	XAxisTickDy,
	// Horizontal offset of the Y-axis tick text. Negative values push the
	// digits left, away from the plot (gap between numbers and the graphic).
	dxYAxis = 0,
	// Opt-in series animation (default off, matching every existing caller).
	// Callers whose data updates in place — stable length + stable keys — can
	// enable a smooth tween between updates instead of a hard snap.
	isAnimationActive = false,
	animationDuration = 300,
	animationEasing = 'ease',
	// Display-only transform for X-axis tick labels. Category values must stay
	// unique for recharts to place ticks, but the rendered text may drop the
	// disambiguating part (e.g. "12.07 20:00" → "20:00"); tooltips keep the
	// full value.
	xTickLabelFormatter,
	// Line interpolation for the areas. Default 'monotone' (no overshoot);
	// pass 'natural' for a softer, continuously-curving spline.
	curveType = 'monotone',
	// Top-stop opacity of the area fill gradient (fades to 0 at the baseline).
	gradientOpacity = 0.35,
	// The line's colour when it differs from the series' fill colour.
	strokeColor = null,
	strokeWidth = 2,
	gradientFadeColor = null,
	strokeGlow = false,
	strokeLinecap,
	fillOpacity,
	// Y-axis scale. Default anchors the baseline at 0 and lets recharts pick the
	// max
	yDomain = [ 0, 'auto' ],
	// Explicit Y-axis tick values — pair with a padded yDomain to keep clean
	// tick labels while the scale extends past the last one.
	yTicks,
	// Y-axis tick label formatter, in place of the `formatterType` one (e.g.
	// bare numbers in one shared unit). Tooltips keep `formatterType`.
	yTickFormatter,
} ) => {
	const chartId = useId().replace( /:/g, '' );
	const { getThemeColor } = useAppContext();
	const hover = useTooltipHover();
	// The X axis keys each point by its position, its label read back from its
	// `name` (`pointIndexKey`): a 24-hour window's first and last points share
	// a time of day, and keyed by it the last one's tooltip showed the first.
	const xKey = useMemo( () => pointIndexKey( data ?? [] ), [ data ] );
	const xTickIndexes = useMemo(
		() => ( xTicks ? tickIndexesByName( data ?? [], xTicks ) : null ),
		[ data, xTicks ]
	);
	const isXlUp = useMediaQuery( 'xl' );
	const isMdDown = ! useMediaQuery( 'md' );
	const dataLength = data?.length ?? 0;

	const DEFAULT_MARGIN = {
		top: isXlUp ? 25 : 15,
		right: isXlUp ? 28 : 15,
		left: isXlUp ? 20 : 15,
		bottom: 0,
	};

	const mergedMargin = {
		...DEFAULT_MARGIN,
		...( margin || {} ),
		...( standardAxes && { left: 0 } ),
	};
	const resolvedXAxisInterval =
		typeof customTickInterval === 'number'
			? customTickInterval
			: typeof showEveryTickNumber === 'number' && showEveryTickNumber > 0
			? Math.max( 0, showEveryTickNumber )
			: 'equidistantPreserveStart';
	const minTickGap = xLabelMinGap( isXlUp );

	const seriesKeys =
		propSeriesKeys && propSeriesKeys.length > 0
			? propSeriesKeys
			: dataLength > 0
			? Object.keys( data[ 0 ] ).filter(
					( key ) =>
						key !== 'name' &&
						key !== 'timestamp' &&
						key !== 'sortTime'
			  )
			: [];

	if ( dataLength === 0 || seriesKeys.length === 0 ) {
		return (
			<NoData
				height={ isXlUp ? height : undefined }
				unavailable={ unavailable }
			/>
		);
	}

	const xTickFontSize = XAxisFontSize ?? ( isXlUp ? 10 : 11 );
	const formatXTick = xTickLabelFormatter ?? formatAxisTickLabel;
	const anchorStart = anchorFirstXAxisTick || standardAxes;
	const anchorEdges =
		( anchorXAxisEdgeTicks ||
			( anchorStart && typeof resolvedXAxisInterval !== 'number' ) ) &&
		! xTicks &&
		dataLength > 1;
	const anchorFirst =
		anchorStart && ! xTicks && ! anchorEdges && dataLength > 1;
	const drawXTickMarksWithLabels =
		( anchorFirst || anchorEdges ) && showXAxisTickMarks;
	const standardTickColor = standardAxes
		? standardAxisTickColor( data, seriesKeys )
		: null;
	const xTickColor = standardTickColor ?? XAxisTickColor;
	const yTickColor = standardTickColor ?? YAxisTickColor;
	// Right-aligned labels on a standard left axis: the gap `dxYAxis` asked
	// for becomes tick margin, so the widest label keeps it and still starts
	// at the axis' left edge.
	const standardYTicks = standardAxes && orientation === 'left';
	// `anchorXAxisEdgeTicks` spaces its labels by the longest one before any
	// of them is drawn.
	const estimateXLabelWidth = ( value ) =>
		estimateLabelWidth( formatXTick( value ), xTickFontSize );
	// A point in the last stretch of the plot, whose label ends at it.
	const endsNearRightEdge = ( index ) =>
		index >= 0 && index / ( dataLength - 1 ) > NEAR_RIGHT_EDGE;
	const firstXLabelWidth = anchorFirst
		? estimateXLabelWidth( data[ 0 ].name )
		: 0;
	// Explicit ticks on the app's axis style: the first one's label starts at
	// its point when, centred there, it would run past the plot's left edge
	// under the Y labels. Its point is the first row carrying its name, which
	// the first tick is.
	const firstXTickIndex =
		standardAxes && xTickIndexes?.length && dataLength > 1
			? xTickIndexes[ 0 ]
			: -1;
	const firstXTickOverhangs = ( plotWidth ) =>
		firstXTickIndex >= 0 &&
		( firstXTickIndex * plotWidth ) / ( dataLength - 1 ) <
			estimateXLabelWidth( xTicks[ 0 ] ) / 2;

	// Edge-anchored labels are spaced by the longest one; the set depends on
	// the plot width, which only the tick renderer receives, so it is built
	// on the first tick of each width.
	const xLabelWidth = anchorEdges
		? data.reduce(
				( longest, row ) =>
					Math.max( longest, estimateXLabelWidth( row.name ) ),
				0
		  )
		: 0;
	// The label a point gets on the axis.
	const xLabelAt = ( index ) => formatXTick( data[ index ]?.name );
	let anchoredTicks = null;
	const isAnchoredTick = ( plotWidth, dataIndex ) => {
		if ( anchoredTicks?.plotWidth !== plotWidth ) {
			anchoredTicks = {
				plotWidth,
				// A label repeating the one before it is left out: a 7-day
				// axis labels points hours apart with their date alone.
				indexes: new Set(
					distinctLabelIndexes(
						edgeAnchoredTickIndexes( {
							pointCount: dataLength,
							plotWidth,
							labelWidth: xLabelWidth,
							minGap: minTickGap,
						} ),
						xLabelAt
					)
				),
			};
		}
		return anchoredTicks.indexes.has( dataIndex );
	};

	return (
		<AreaChart
			{ ...hover.chartProps }
			className={ styles.chart }
			margin={ mergedMargin }
			style={ {
				width,
				height,
				maxWidth: width,
				maxHeight: height,
			} }
			responsive
			data={ data }
			// recharts v3 makes the SVG focusable (tabIndex + role) by
			// default for keyboard a11y, which draws the browser's native
			// focus ring on click. Opt out at the source rather than
			// fighting it with CSS.
			accessibilityLayer={ false }
		>
			<defs>
				{ seriesKeys.map( ( key, idx ) => {
					const color = colorByLabel
						? colorByLabel[ key ]
						: getThemeColor( palette[ idx % palette.length ] );
					return (
						<linearGradient
							key={ `grad-${ key }-${ idx }` }
							id={ `${ chartId }-gradient-${ idx }` }
							x1="0"
							y1="0"
							x2="0"
							y2="1"
						>
							<stop
								offset="0%"
								stopColor={ color }
								stopOpacity={ gradientOpacity }
							/>
							<stop
								offset="100%"
								stopColor={ gradientFadeColor ?? color }
								stopOpacity={ 0 }
							/>
						</linearGradient>
					);
				} ) }
				{ strokeGlow &&
					seriesKeys.map( ( key, idx ) => (
						<filter
							key={ `glow-${ key }-${ idx }` }
							id={ `${ chartId }-glow-${ idx }` }
							x="-10%"
							y="-10%"
							width="120%"
							height="120%"
						>
							<feDropShadow
								dx="0"
								dy="0"
								stdDeviation="1.7223"
								floodColor={
									colorByLabel
										? colorByLabel[ key ]
										: getThemeColor(
												palette[ idx % palette.length ]
										  )
								}
								floodOpacity="0.12"
							/>
						</filter>
					) ) }
			</defs>

			{ showVerticalGrid && (
				<CartesianGrid
					vertical={ true }
					horizontal={ false }
					stroke={ gridColor }
					strokeDasharray="3 3"
				/>
			) }

			{ showHorizontalGrid && (
				<CartesianGrid
					vertical={ false }
					horizontal={ true }
					stroke={ gridColor }
				/>
			) }

			<XAxis
				hide={ hideXAxis }
				dataKey={ xKey }
				ticks={ xTickIndexes ?? undefined }
				interval={ xTicks || anchorEdges ? 0 : resolvedXAxisInterval }
				minTickGap={ minTickGap }
				// What recharts measures to thin the axis; the renderer below
				// draws the text. The final point's label measures as empty so
				// an interval that lands on it keeps it, which a centred label
				// on the plot's edge would fail; the renderer ends it at its
				// point, and `crowdsEndAnchoredLabel` clears the one before.
				tickFormatter={ ( value, index ) => {
					if ( index === 0 || xTicks ) {
						return pointName( data, value );
					}
					if ( value === dataLength - 1 ) {
						return '';
					}
					return pointName( data, value );
				} }
				tick={ ( tickProps ) => {
					// The tick's own position in the data, not a lookup by label:
					// a 24-hour axis starts and ends on the same time of day, and
					// a name lookup would find the first one.
					const dataIndex =
						dataLength > 1 &&
						Number.isInteger( tickProps.payload?.index )
							? tickProps.payload.index
							: -1;
					// The point the tick stands at (the axis value). Explicit
					// ticks number their `index` among themselves, so they are
					// matched by this.
					const tickPoint = tickProps.payload?.value;
					// With explicit ticks that end on the final point, its label
					// sits on the plot's right edge — anchor it inward instead
					// of padding the chart with an empty right margin. A last
					// tick inside the plot stays centred on its point.
					const isFirst =
						( xTickIndexes &&
							tickPoint === xTickIndexes[ 0 ] &&
							( 0 === xTickIndexes[ 0 ] ||
								firstXTickOverhangs( tickProps.width ) ) ) ||
						( anchorFirst && dataIndex === 0 );
					// The same holds for a thinned axis whose step lands on or
					// just before the final point (the 30-minute and 6-hour
					// ranges): centred in the last stretch of the plot, half the
					// label runs past its edge and is clipped.
					// `width` is the axis' own, the plot width.
					if (
						anchorEdges &&
						! isAnchoredTick( tickProps.width, dataIndex )
					) {
						return null;
					}
					const isLast =
						( xTickIndexes &&
							tickPoint ===
								xTickIndexes[ xTickIndexes.length - 1 ] &&
							xTickIndexes[ xTickIndexes.length - 1 ] ===
								dataLength - 1 ) ||
						endsNearRightEdge( dataIndex );
					const textAnchor = anchorEdges
						? ( dataIndex === 0 && 'start' ) ||
						  ( dataIndex === dataLength - 1 && 'end' ) ||
						  'middle'
						: ( isLast && 'end' ) ||
						  ( isFirst && 'start' ) ||
						  'middle';
					const tickName = pointName( data, tickPoint );
					// recharts labels every `step`-th point from the first, on
					// its equidistant and numeric intervals alike, and
					// `index` is the label's place among the ones it keeps.
					const step =
						tickProps.index > 0 ? dataIndex / tickProps.index : 0;
					// On recharts' own step a label repeating the one before
					// it is left out too (a 7-day axis, see `isAnchoredTick`).
					if (
						! anchorEdges &&
						! xTicks &&
						Number.isInteger( step ) &&
						step > 0 &&
						xLabelAt( dataIndex - step ) === formatXTick( tickName )
					) {
						return null;
					}
					const labelWidth = estimateXLabelWidth( tickName );
					const nextIndex = dataIndex + step;
					if (
						anchorFirst &&
						( crowdsStartAnchoredLabel( {
							dataIndex,
							pointCount: dataLength,
							plotWidth: tickProps.width,
							firstLabelWidth: firstXLabelWidth,
							labelWidth,
							textAnchor,
							minGap: minTickGap,
						} ) ||
							( Number.isInteger( step ) &&
								step > 0 &&
								nextIndex < dataLength &&
								endsNearRightEdge( nextIndex ) &&
								crowdsEndAnchoredLabel( {
									dataIndex,
									nextIndex,
									pointCount: dataLength,
									plotWidth: tickProps.width,
									labelWidth,
									nextLabelWidth: estimateXLabelWidth(
										data[ nextIndex ]?.name
									),
									textAnchor,
									minGap: minTickGap,
								} ) ) )
					) {
						return null;
					}
					const fontSize = xTickFontSize;
					// Raw <text> lacks recharts' Text baseline shift
					// (~0.71em) — reapply it so the labels sit where the
					// default ticks do and the axis band has no slack.
					const dy =
						( XAxisTickDy ?? ( isXlUp ? 2 : 10 ) ) +
						fontSize * 0.71;
					const label = (
						<text
							x={ tickProps.x }
							y={ tickProps.y }
							dx={ 0 }
							dy={ dy }
							fill={ xTickColor }
							fontSize={ fontSize }
							fontWeight={ 400 }
							fontFamily="Inter, sans-serif"
							textAnchor={ textAnchor }
						>
							{ formatXTick( tickName ) }
						</text>
					);
					if ( ! drawXTickMarksWithLabels ) {
						return label;
					}
					// recharts draws a mark for every tick it keeps, the ones
					// whose label is left out above included; drawn here, a
					// mark goes with its label. `y` is the label's: the mark
					// ends the tick margin above it.
					const markEnd =
						tickProps.y - ( XAxisTickMargin ?? X_TICK_MARGIN );
					return (
						<g>
							<line
								x1={ tickProps.x }
								x2={ tickProps.x }
								y1={ markEnd - X_TICK_SIZE }
								y2={ markEnd }
								stroke={ gridColor }
							/>
							{ label }
						</g>
					);
				} }
				tickLine={
					showXAxisTickMarks &&
					! anchorEdges &&
					! drawXTickMarksWithLabels
						? { stroke: gridColor }
						: false
				}
				stroke={ gridColor }
				axisLine={ showXAxisLine ? { stroke: gridColor } : false }
				{ ...( XAxisTickMargin !== undefined && {
					tickMargin: XAxisTickMargin,
				} ) }
			/>

			<SmartYAxis
				hide={ hideYAxis }
				formatterType={ formatterType }
				customFormatter={ yTickFormatter }
				tickCount={ YAxisTickCount }
				orientation={ orientation }
				textAnchor={ orientation === 'left' ? 'end' : 'start' }
				fontSize={ YAxisFontSize ?? 12 }
				fill={ yTickColor }
				dx={ standardYTicks ? 0 : dxYAxis }
				{ ...( standardYTicks && {
					tickMargin: standardYTickMargin( dxYAxis ),
				} ) }
				domain={ yDomain }
				ticks={ yTicks }
				// A caller's own ticks are drawn every one, as `ColumnGraphic`
				// draws them: recharts' default thinning dropped one of a nice
				// 20-step axis in a short card (Overview's Bandwidth: 120 → 160).
				{ ...( yTicks && { interval: 0 } ) }
			/>

			{ needTooltip && (
				<Tooltip
					{ ...hover.tooltipProps }
					isAnimationActive={ false }
					cursor={
						hideCursor || hoverMarker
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
										( isXlUp ? 24 : isMdDown ? 16 : 20 ),
									opacity: 0.25,
							  }
					}
					// The tooltip's `label` is the point's axis value: its name
					// goes to the content instead.
					content={ ( tooltipProps ) => {
						const props = {
							...tooltipProps,
							label: pointName( data, tooltipProps.label ),
						};
						return tooltipContent ? (
							renderContent( tooltipContent, props )
						) : (
							<SmartTooltip
								active={ props.active }
								payload={ props.payload }
								label={ props.label }
								formatterType={ formatterType }
								palette={ palette }
								getThemeColor={ getThemeColor }
								tooltipDataMaps={ tooltipDataMaps }
								colorByLabel={ colorByLabel }
								getTooltipName={ getTooltipName }
							/>
						);
					} }
				/>
			) }

			{ seriesKeys.map( ( key, idx ) => {
				const color = colorByLabel
					? colorByLabel[ key ]
					: getThemeColor( palette[ idx % palette.length ] );

				return (
					<Area
						key={ key }
						type={ curveType }
						dataKey={ key }
						name={ key }
						baseValue={ 0 }
						stroke={ strokeColor ?? color }
						strokeWidth={ strokeWidth }
						strokeLinecap={ strokeLinecap }
						fillOpacity={ fillOpacity }
						{ ...( strokeGlow && {
							filter: `url(#${ chartId }-glow-${ idx })`,
						} ) }
						fill={
							needGradient
								? `url(#${ chartId }-gradient-${ idx })`
								: 'transparent'
						}
						dot={ false }
						{ ...( hoverMarker && {
							activeDot: <HoverMarker markerColor={ color } />,
						} ) }
						// recharts v3 layering: the x-axis (CartesianAxis)
						// defaults to zIndex 500 and Area to 100, so the axis
						// line paints over the baseline. Lift the Area above the
						// axis so a flat 0 series hides the x-axis line under it,
						// while the axis stays visible elsewhere.
						zIndex={ 600 }
						isAnimationActive={ isAnimationActive }
						animationDuration={ animationDuration }
						animationEasing={ animationEasing }
					/>
				);
			} ) }
		</AreaChart>
	);
};

export const SmartYAxis = ( {
	formatterType = 'bytes',
	customFormatter,
	tickCount = 6,
	allowDecimals = true,
	fontSize = 12,
	fill = token( 'text-primary' ),
	textAnchor = 'end',
	dx = 0,
	showTickLine = false,
	showAxisLine = false,
	orientation = 'left',
	...rest
} ) => {
	const getFormatter = () => {
		if ( customFormatter ) {
			return customFormatter;
		}

		switch ( formatterType ) {
			case 'bytes':
				return ( v ) => formatBytes( v );
			case 'shortNumber':
				return ( v ) => formatNumberShort( v );
			case 'percent':
				return ( v ) => `${ Math.round( v ) }%`;
			case 'milliseconds':
				return ( v ) => formatMillisecondsFixed( v );
			case 'number':
			default:
				return ( v ) => formatNumberShort( v );
		}
	};

	const tickStyle = {
		fill,
		dx,
		fontSize,
		textAnchor,
		fontWeight: 400,
		fontFamily: 'Inter, sans-serif',
	};

	return (
		<YAxis
			width="auto"
			tickCount={ tickCount }
			allowDecimals={ allowDecimals }
			tickFormatter={ ( value, index, ...args ) => {
				const formatter = getFormatter();
				const formatted = formatter( value );

				if (
					index > 0 &&
					formatted ===
						formatter( args[ 0 ]?.payload?.[ index - 1 ]?.value )
				) {
					return '';
				}
				return formatted;
			} }
			tick={ tickStyle }
			tickLine={ showTickLine }
			axisLine={ showAxisLine }
			orientation={ orientation }
			{ ...rest }
		/>
	);
};

export const SmartTooltip = ( {
	active,
	payload,
	label,
	formatterType = 'bytes',
	customValueFormatter,
	precision = 2,
	palette,
	getThemeColor,
	labelFormatter = ( l ) => String( l ),
	tooltipDataMaps = dataMaps,
	colorByLabel,
	getTooltipName,
} ) => {
	if ( ! active || ! payload || payload.length === 0 ) {
		return null;
	}

	return (
		<div
			style={ {
				backgroundColor: token( 'bg-card' ),
				borderRadius: '4px',
				padding: '8px 12px',
				boxShadow: 'var( --tmc-shadow-popover )',
				fontSize: '12px',
				lineHeight: '1.5',
				pointerEvents: 'none',
				whiteSpace: 'nowrap',
				minWidth: '140px',
			} }
		>
			<div
				style={ {
					fontWeight: 600,
					marginBottom: 6,
					color: token( 'text-primary' ),
				} }
			>
				{ labelFormatter( label ) }
			</div>

			{ payload.map( ( entry, idx ) => {
				const color = colorByLabel
					? colorByLabel[ entry.name ]
					: getThemeColor( palette[ idx % palette.length ] );

				return (
					<div
						key={ entry.name || idx }
						style={ {
							display: 'flex',
							alignItems: 'center',
							gap: 8,
							marginBottom: idx < payload.length - 1 ? 4 : 0,
						} }
					>
						<div
							style={ {
								width: 10,
								height: 10,
								borderRadius: '50%',
								backgroundColor: color,
							} }
						/>
						<span style={ { color: token( 'text-primary' ) } }>
							{ ( getTooltipName?.( label ) === label
								? null
								: getTooltipName?.( label ) ) ||
								getTooltipName?.( entry.name ) ||
								getTooltipName?.( entry.dataKey ) ||
								tooltipDataMaps[ entry.name ] ||
								valueLabel( entry.name ) }
							:{ ' ' }
							<strong>
								{ formatValue(
									entry.value,
									customValueFormatter,
									formatterType,
									precision
								) }
							</strong>
						</span>
					</div>
				);
			} ) }
		</div>
	);
};
