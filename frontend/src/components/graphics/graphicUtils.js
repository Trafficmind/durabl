import { formatBytes, formatMillisecondsFixed } from 'lib/utils';

// Round `value` to the nearest "nice" number: 1, 2, 5, or 10 times a power of
// ten (the standard Heckbert "nice numbers" step set).
const roundToNiceStep = ( value ) => {
	const magnitude = Math.pow( 10, Math.floor( Math.log10( value ) ) );
	const fraction = value / magnitude;

	let niceFraction;
	if ( fraction < 1.5 ) {
		niceFraction = 1;
	} else if ( fraction < 3 ) {
		niceFraction = 2;
	} else if ( fraction < 7 ) {
		niceFraction = 5;
	} else {
		niceFraction = 10;
	}

	return niceFraction * magnitude;
};

// Round `maxValue` up to a "nice" axis maximum: pick a nice step near
// `maxValue / intervalCount`, then extend to the smallest multiple of that
// step that still covers `maxValue`. Rounding the step (rather than always
// ceiling it) keeps the max close to the data even when it sits just above a
// round number — e.g. a data max of 41 lands on 50, not 80.
export const niceAxisMax = ( maxValue, intervalCount ) => {
	if ( ! ( maxValue > 0 ) ) {
		return intervalCount;
	}
	const step = roundToNiceStep( maxValue / intervalCount );
	return Math.ceil( maxValue / step ) * step;
};

// Evenly spaced axis ticks from 0 to a "nice" maximum that covers `maxValue`,
// on the same step `niceAxisMax` picks. Pass them as the axis `ticks` with
// `[ 0, ticks.at( -1 ) ]` as its domain: a fixed domain ending off a tick makes
// recharts draw that end as an extra line a few pixels above the top tick.
// Explicit ticks bypass the axis' `allowDecimals`, so a count axis passes
// `integer` to keep its step at 1 or more (no "0.5 requests" gridline).
export const niceAxisTicks = (
	maxValue,
	intervalCount,
	{ integer = false } = {}
) => {
	if ( ! ( maxValue > 0 ) ) {
		return [ 0, 1 ];
	}
	const niceStep = roundToNiceStep( maxValue / intervalCount );
	const step = integer ? Math.max( 1, niceStep ) : niceStep;
	// Rounded before the ceiling: 0.7 / 0.1 is 6.999…, which must stay 7.
	const count = Math.ceil( Number( ( maxValue / step ).toPrecision( 12 ) ) );
	// Each tick from its index, trimmed of float error (3 × 0.1 is 0.300…04).
	return Array.from( { length: count + 1 }, ( _, i ) =>
		Number( ( i * step ).toPrecision( 12 ) )
	);
};

// recharts XAxis `interval` that thins `count` category ticks down to about
// `targetTicks` evenly-spaced labels (0 = show every tick).
export const tickIntervalFor = ( count, targetTicks = 6 ) =>
	Math.max( 0, Math.ceil( count / targetTicks ) - 1 );

// True if any row has a positive value at any of `keys` — AreaChartGraphic/
// ColumnGraphic only treat an empty array as "no data", not one that's all
// zeros, so chart consumers must check this themselves before falling back
// to the shared NoData state. `rows` defaults to `[]` so a not-yet-loaded
// `undefined`/`null` query result reads as empty instead of throwing.
export const hasNonZeroValue = ( rows, keys ) =>
	( rows || [] ).some( ( row ) =>
		keys.some( ( key ) => ( row[ key ] ?? 0 ) > 0 )
	);

export const formatValue = (
	value,
	customValueFormatter,
	formatterType,
	precision = 2
) => {
	if ( customValueFormatter ) {
		return customValueFormatter( value );
	}

	switch ( formatterType ) {
		case 'bytes':
			return formatBytes( value );

		case 'shortNumber': {
			if ( value >= 1_000_000 ) {
				return `${ ( value / 1_000_000 ).toFixed( 2 ) }M`;
			}
			if ( value >= 1_000 ) {
				return `${ ( value / 1_000 ).toFixed( 2 ) }k`;
			}
			return value.toLocaleString();
		}

		case 'percent':
			return `${ Math.round( value ) }%`;

		// A duration in milliseconds, in the unit a legend or a KPI prints it
		// with ("233.73ms", "2.01s").
		case 'milliseconds':
			return formatMillisecondsFixed( value );

		case 'number':
		default:
			return value.toLocaleString( undefined, {
				maximumFractionDigits: precision,
			} );
	}
};

/**
 * Evenly-spaced X ticks with a fixed label count and both range endpoints
 * always shown. `round( i * T / K )` spreads any remainder across the middle
 * segments so no gap looks squeezed. Pass the resulting names to a recharts
 * axis via `ticks`.
 *
 * @param {Array}  points    chart points (uses `name` for the tick value)
 * @param {number} tickCount how many labels to render (chart-specific)
 */
export const evenAxisTicks = ( points, tickCount ) => {
	if ( ! Array.isArray( points ) || points.length < 2 || tickCount < 2 ) {
		return null;
	}
	const intervals = points.length - 1;
	const segments = Math.min( tickCount - 1, intervals );
	const ticks = [];
	for ( let i = 0; i <= segments; i++ ) {
		ticks.push( points[ Math.round( ( i * intervals ) / segments ) ].name );
	}
	return [ ...new Set( ticks ) ];
};

// Width of one character of an X label, in ems, rounded up from Inter's
// ("10:00 AM" is 53.5px at 12px).
const X_LABEL_EM_PER_CHAR = 0.6;

/**
 * An X label's width as an edge-anchored axis spaces its labels, before any
 * of them is drawn. The area chart and the column chart both read it, so the
 * two label the same points of one range (Analytics → Overview's Traffic
 * Activity switches between them).
 *
 * @param {string|number} text     the label as drawn
 * @param {number}        fontSize its font size in px
 * @return {number} the width in px
 */
export const estimateLabelWidth = ( text, fontSize ) =>
	String( text ).length * fontSize * X_LABEL_EM_PER_CHAR;

/**
 * The least space between two X labels, in px: the area chart's, and the
 * column chart's on an edge-anchored axis, for the same reason as
 * `estimateLabelWidth`.
 *
 * @param {boolean} isXlUp whether the viewport is at the `xl` breakpoint or wider
 * @return {number} the gap in px
 */
export const xLabelMinGap = ( isXlUp ) => ( isXlUp ? 16 : 28 );

/**
 * The points labelled on an X axis whose first label starts at the plot's
 * left edge and whose last label ends at its right edge (AreaChartGraphic's
 * `anchorXAxisEdgeTicks`): every `step`-th point from the first, on the
 * smallest step that keeps `minGap` between two labels, then the last point,
 * without the regular labels its label would run into. The step leaves room
 * for one and a half labels, because a label beside an edge-anchored one is
 * centred on its point, and grows by up to half when a larger one divides the
 * axis evenly, so the last label keeps the same spacing. Indexes, never
 * names: a 24-hour axis starts and ends on the same time of day, and a lookup
 * by name would lose one of them.
 *
 * @param {Object} args
 * @param {number} args.pointCount number of data points
 * @param {number} args.plotWidth  plot width in px; the first point is at 0,
 *                                 the last at `plotWidth`
 * @param {number} args.labelWidth width of the widest label in px
 * @param {number} args.minGap     least space between two labels in px
 * @return {number[]} the data indexes to label, ascending
 */
export const edgeAnchoredTickIndexes = ( {
	pointCount,
	plotWidth,
	labelWidth,
	minGap,
} ) => {
	if ( ! ( pointCount > 1 ) ) {
		return pointCount === 1 ? [ 0 ] : [];
	}
	const last = pointCount - 1;
	const pointGap = plotWidth / last;
	const minStep =
		pointGap > 0
			? Math.max(
					1,
					Math.ceil( ( 1.5 * labelWidth + minGap ) / pointGap )
			  )
			: last;
	let step = minStep;
	for ( let even = minStep; even <= minStep * 1.5; even++ ) {
		if ( last % even === 0 ) {
			step = even;
			break;
		}
	}
	const indexes = [];
	for ( let index = 0; index < last; index += step ) {
		indexes.push( index );
	}
	// The last label ends at the right edge, so it starts one label width
	// before it.
	const lastLabelStart = plotWidth - labelWidth;
	while (
		indexes.length > 1 &&
		indexes[ indexes.length - 1 ] * pointGap + labelWidth / 2 + minGap >
			lastLabelStart
	) {
		indexes.pop();
	}
	// Too narrow for both edge labels: the first one stays.
	if ( labelWidth + minGap > lastLabelStart ) {
		return indexes;
	}
	return [ ...indexes, last ];
};

/**
 * Whether an X label would come closer than `minGap` to the first point's
 * label when that one starts at the plot's left edge (AreaChartGraphic's
 * `anchorFirstXAxisTick`) rather than being centred on it: moved inward by
 * half its width, it can reach a neighbour the axis interval spaced for a
 * centred one, and that neighbour is the label to leave out.
 *
 * @param {Object} args
 * @param {number} args.dataIndex       the label's point
 * @param {number} args.pointCount      number of data points
 * @param {number} args.plotWidth       plot width in px; the first point is at
 *                                      0, the last at `plotWidth`
 * @param {number} args.firstLabelWidth width of the first point's label in px
 * @param {number} args.labelWidth      width of this label in px
 * @param {string} args.textAnchor      `middle` (centred on its point) or
 *                                      `end` (ending at it)
 * @param {number} args.minGap          least space between two labels in px
 * @return {boolean} true when the label is to be left out
 */
export const crowdsStartAnchoredLabel = ( {
	dataIndex,
	pointCount,
	plotWidth,
	firstLabelWidth,
	labelWidth,
	textAnchor,
	minGap,
} ) => {
	if ( ! ( pointCount > 1 ) || ! ( dataIndex > 0 ) ) {
		return false;
	}
	const x = ( dataIndex * plotWidth ) / ( pointCount - 1 );
	const start = textAnchor === 'end' ? x - labelWidth : x - labelWidth / 2;
	return start < firstLabelWidth + minGap;
};

/**
 * Whether an X label would come closer than `minGap` to the next label when
 * that one ends at its point (AreaChartGraphic's labels in the last stretch
 * of the plot) rather than being centred on it. The axis interval spaced the
 * next label as a centred one, and the final point's as no label at all,
 * since its text is left out of recharts' measuring; moved back by its width,
 * it can reach this one, which is the label to leave out. The first label is
 * never left out: one ending at its point that crowds the first label is
 * `crowdsStartAnchoredLabel`'s to leave out.
 *
 * @param {Object} args
 * @param {number} args.dataIndex      the label's point
 * @param {number} args.nextIndex      the next labelled point, whose label
 *                                     ends at it
 * @param {number} args.pointCount     number of data points
 * @param {number} args.plotWidth      plot width in px; the first point is at
 *                                     0, the last at `plotWidth`
 * @param {number} args.labelWidth     width of this label in px
 * @param {number} args.nextLabelWidth width of the next label in px
 * @param {string} args.textAnchor     `middle` (centred on its point) or
 *                                     `end` (ending at it)
 * @param {number} args.minGap         least space between two labels in px
 * @return {boolean} true when the label is to be left out
 */
export const crowdsEndAnchoredLabel = ( {
	dataIndex,
	nextIndex,
	pointCount,
	plotWidth,
	labelWidth,
	nextLabelWidth,
	textAnchor,
	minGap,
} ) => {
	if (
		! ( pointCount > 1 ) ||
		! ( dataIndex > 0 ) ||
		! ( nextIndex > dataIndex ) ||
		nextIndex > pointCount - 1
	) {
		return false;
	}
	const pointX = ( index ) => ( index * plotWidth ) / ( pointCount - 1 );
	const x = pointX( dataIndex );
	const end = textAnchor === 'end' ? x : x + labelWidth / 2;
	return end + minGap > pointX( nextIndex ) - nextLabelWidth;
};

/**
 * Whether a tooltip that may leave its chart sideways (`allowEscapeViewBox.x`)
 * belongs on the left of the point it is drawn for: on its right, the tooltip
 * would pass the viewport's right edge (the last KPI card of a row ends at the
 * screen's edge), and the point's left leaves it more room. Where neither side
 * fits, the side with more room wins, so the flip never makes the overflow
 * worse.
 *
 * @param {Object} args
 * @param {number} args.pointX        the active point's distance from the
 *                                    viewport's left edge in px
 * @param {number} args.offset        tooltip's distance from the point in px
 * @param {number} args.width         tooltip width in px
 * @param {number} args.viewportWidth viewport width in px, scrollbar excluded
 * @return {boolean} true when the tooltip is to open on the point's left
 */
export const tooltipPassesViewport = ( {
	pointX,
	offset,
	width,
	viewportWidth,
} ) =>
	pointX + offset + width > viewportWidth && pointX > viewportWidth - pointX;

/**
 * The value a chart's category X axis keys each point by: its position in the
 * data. Its `name` is its label, and two points may share one — a 24-hour
 * window starts and ends at the same time of day. recharts finds the hovered
 * point's row by the axis value (`findEntryInArray` on an 'axis' tooltip), so
 * keyed by `name` it found the window's first point for its last: the tooltip
 * showed the first point's figures and the active dot sat on the left edge.
 * Pass the returned function as the axis' `dataKey` and read the labels back
 * through `pointName()`.
 *
 * @param {Object[]} data the chart's rows
 * @return {Function} `( row ) => index`, for the axis' `dataKey`
 */
export const pointIndexKey = ( data ) => {
	const positions = new Map( data.map( ( row, index ) => [ row, index ] ) );
	return ( row ) => positions.get( row );
};

/**
 * The label of the point an axis value (from `pointIndexKey()`) names: its
 * row's `name`. Anything else is returned as it is.
 *
 * @param {Object[]} data  the chart's rows
 * @param {*}        value an axis value: a tick's, or the tooltip's `label`
 * @return {*} the point's name
 */
export const pointName = ( data, value ) =>
	Number.isInteger( value ) && data[ value ] ? data[ value ].name : value;

/**
 * Explicit ticks given by label, as the axis values of `pointIndexKey()`: each
 * the first point carrying that label after the previous tick's, so a window's
 * last point is found for a label its first point shares. A label no point
 * carries is left out.
 *
 * @param {Object[]} data  the chart's rows
 * @param {Array}    ticks the labels to draw a tick at, in axis order
 * @return {number[]} the points' positions
 */
export const tickIndexesByName = ( data, ticks ) => {
	const indexes = [];
	let from = 0;
	ticks.forEach( ( name ) => {
		const index = data.findIndex(
			( row, position ) => position >= from && row.name === name
		);
		if ( -1 !== index ) {
			indexes.push( index );
			from = index + 1;
		}
	} );
	return indexes;
};

/**
 * The labelled points of an axis without a label that repeats the one before
 * it. A 7-day axis shows each point's date alone (`formatAxisTickLabel`),
 * while its points are hours apart, so two labels in a row could read the
 * same day ("11.11 11.11 12.11 12.11"). The first of a run is kept; where the
 * run ends on the last labelled point, that one is kept instead, so an axis
 * anchored at both edges keeps its right-hand label — unless the run starts on
 * the first labelled point, which keeps the left-hand one.
 *
 * @param {number[]} indexes the labelled points, in axis order
 * @param {Function} labelAt `( index ) => string`, the label drawn at a point
 * @return {number[]} the points that keep their label
 */
export const distinctLabelIndexes = ( indexes, labelAt ) => {
	const kept = [];
	const last = indexes[ indexes.length - 1 ];
	indexes.forEach( ( index ) => {
		const previous = kept[ kept.length - 1 ];
		if (
			undefined === previous ||
			labelAt( previous ) !== labelAt( index )
		) {
			kept.push( index );
		} else if ( index === last && previous !== indexes[ 0 ] ) {
			kept[ kept.length - 1 ] = index;
		}
	} );
	return kept;
};
