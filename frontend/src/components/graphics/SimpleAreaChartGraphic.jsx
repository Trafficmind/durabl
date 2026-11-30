import { useId, useMemo } from '@wordpress/element';
import { useAppContext } from 'providers/AppProvider';
import { Area, AreaChart, Tooltip, YAxis, XAxis } from 'recharts';
import { formatNumberShort, token } from 'lib/utils';
import { useTooltipHover } from './useTooltipHover';
import { renderContent, TooltipEdgeProbe } from './TooltipEdgeProbe';
import { pointIndexKey, pointName } from './graphicUtils';

// The tooltip's distance from the point it is drawn for, in px.
const TOOLTIP_OFFSET = 10;

const CustomTooltip = ( {
	active,
	payload,
	label,
	formatterType,
	tooltipLabel,
	isTooltipVisible,
	showLabel = true,
} ) => {
	if ( ! isTooltipVisible || ! active || ! payload?.length ) {
		return null;
	}

	const value = payload[ 0 ]?.value ?? 0;

	return (
		<div
			style={ {
				transform: 'translate(0, calc(-100% - 12px))',
				background: token( 'bg-card' ),
				border: 'none',
				borderRadius: 4,
				padding: '7px 10px',
				boxShadow: 'var( --tmc-shadow-popover )',
				fontSize: 15,
				lineHeight: 1.4,
				color: token( 'text-secondary' ),
				whiteSpace: 'nowrap',
			} }
		>
			{ showLabel && <div style={ { marginBottom: 4 } }>{ label }</div> }
			<div>
				{ tooltipLabel }:{ ' ' }
				{ formatterType === 'number'
					? formatNumberShort( Number( value || 0 ) )
					: value }
			</div>
		</div>
	);
};

export const SimpleAreaChartGraphic = ( {
	data,
	seriesKeys: propSeriesKeys,
	height = 32,
	width = '100%',
	needGradient = true,
	formatterType,
	tooltipLabel = 'Requests',
	toolTipProps = {},
	showTooltip = false,
	tooltipContent,
	color: colorProp,
} ) => {
	const { getThemeColor } = useAppContext();
	const hover = useTooltipHover();
	// Only a tooltip allowed to leave the chart sideways needs its side picked
	// at the viewport's edge, and TooltipEdgeProbe then places it itself: one
	// kept inside the chart is turned at the chart's edge by recharts.
	const escapesX = toolTipProps.allowEscapeViewBox?.x === true;
	const gradientId = useId();
	const color = colorProp || getThemeColor( 'primary' );
	const dataLength = data?.length ?? 0;

	const seriesKeys = useMemo( () => {
		if ( propSeriesKeys && propSeriesKeys.length > 0 ) {
			return propSeriesKeys;
		}

		if ( dataLength > 0 ) {
			return Object.keys( data[ 0 ] ).filter(
				( key ) =>
					key !== 'name' &&
					key !== 'period' &&
					key !== 'timestamp' &&
					key !== 'sortTime'
			);
		}

		return [];
	}, [ propSeriesKeys, data, dataLength ] );

	const maxValue = useMemo( () => {
		if ( ! dataLength || ! seriesKeys.length ) {
			return 0;
		}

		return data.reduce( ( acc, item ) => {
			const localMax = seriesKeys.reduce( ( innerAcc, key ) => {
				const value = Number( item?.[ key ] || 0 );
				return value > innerAcc ? value : innerAcc;
			}, 0 );

			return localMax > acc ? localMax : acc;
		}, 0 );
	}, [ data, dataLength, seriesKeys ] );

	const yMax = maxValue > 0 ? maxValue * 1.15 : 1;

	// No data → still draw a flat baseline (a zero series) rather than an empty
	// box, so a "0" card reads as a chart at rest instead of looking broken.
	// Its two points' names are internal-only, never real timestamps, so the
	// tooltip suppresses its label line for this fallback (see showLabel).
	const hasData = dataLength > 0 && seriesKeys.length > 0;
	const chartData = useMemo(
		() =>
			hasData
				? data
				: [
						{ name: '__flat-start__', flat: 0 },
						{ name: '__flat-end__', flat: 0 },
				  ],
		[ hasData, data ]
	);
	const renderKeys = hasData ? seriesKeys : [ 'flat' ];

	// The hidden X axis keys each point by its position (`pointIndexKey`): a
	// 24-hour sparkline starts and ends at the same time of day, and keyed by
	// the name the last point's tooltip showed the first one's figure. The
	// tooltip still gets the point's name as its `label`.
	const xKey = useMemo( () => pointIndexKey( chartData ), [ chartData ] );
	const tooltip = tooltipContent || (
		<CustomTooltip
			isTooltipVisible={ true }
			formatterType={ formatterType }
			tooltipLabel={ tooltipLabel }
			showLabel={ hasData }
		/>
	);
	const content = ( tooltipProps ) =>
		renderContent( tooltip, {
			...tooltipProps,
			label: pointName( chartData, tooltipProps.label ),
		} );

	return (
		<div style={ { height, width } }>
			{ /* Native-responsive AreaChart (recharts `responsive` prop) rather
			   than a ResponsiveContainer: the container measures its size with
			   a JS ResizeObserver that never re-runs for the print paint, so a
			   wrapped sparkline keeps its wide on-screen pixel size and drops
			   out of the narrower print card. `responsive` lets recharts size
			   the SVG from CSS + its viewBox, so it scales correctly in print
			   — matching AreaChartGraphic, which prints reliably for the same
			   reason. */ }
			<AreaChart
				{ ...hover.chartProps }
				responsive
				// Stretch to fill the box rather than the default "meet"
				// letterbox. recharts' responsive mode drives the SVG viewBox
				// from a ResizeObserver that can't re-run for the print paint,
				// so the viewBox keeps the on-screen width while the SVG box
				// takes the print width — with "meet" that leaves whitespace on
				// the right (Safari). "none" fills the card in every browser and
				// is a no-op on screen, where the viewBox always equals the box.
				preserveAspectRatio="none"
				style={ {
					width: '100%',
					height,
					maxWidth: '100%',
					maxHeight: height,
				} }
				data={ chartData }
				// recharts v3 makes the SVG focusable (tabIndex + role)
				// by default for keyboard a11y, which draws the browser's
				// native focus ring on click — this is a decorative
				// sparkline with its own hover tooltip, not a keyboard-
				// navigable widget, so opt out at the source.
				accessibilityLayer={ false }
				margin={ {
					top: 8,
					right: 0,
					left: 0,
					bottom: 2,
				} }
			>
				{ needGradient && (
					<defs>
						{ renderKeys.map( ( key, idx ) => (
							<linearGradient
								key={ key }
								id={ `${ gradientId }-gradient-${ idx }` }
								x1="0"
								y1="0"
								x2="0"
								y2="1"
							>
								<stop
									offset="0%"
									stopColor={ color }
									stopOpacity={ 0.35 }
								/>
								<stop
									offset="100%"
									stopColor={ color }
									stopOpacity={ 0 }
								/>
							</linearGradient>
						) ) }
					</defs>
				) }

				<XAxis hide dataKey={ xKey } />
				<YAxis hide domain={ [ 0, yMax ] } />

				{ showTooltip && (
					<Tooltip
						{ ...hover.tooltipProps }
						cursor={ false }
						offset={ TOOLTIP_OFFSET }
						isAnimationActive={ false }
						animationDuration={ 0 }
						allowEscapeViewBox={ { x: false, y: true } }
						wrapperStyle={ {
							pointerEvents: 'none',
							zIndex: 20,
						} }
						content={
							escapesX ? (
								<TooltipEdgeProbe tooltipContent={ content } />
							) : (
								content
							)
						}
						{ ...toolTipProps }
					/>
				) }

				{ renderKeys.map( ( key, idx ) => (
					<Area
						key={ key }
						type="monotone"
						dataKey={ key }
						baseValue={ 0 }
						stroke={ color }
						strokeWidth={ 2 }
						fill={
							needGradient
								? `url(#${ gradientId }-gradient-${ idx })`
								: 'transparent'
						}
						dot={ false }
						activeDot={ false }
						isAnimationActive={ false }
					/>
				) ) }
			</AreaChart>
		</div>
	);
};
