import { token } from 'lib/colors';
import { hasNonZeroValue } from './graphicUtils';

/*
 * The app's axis style, which a chart takes with `standardAxes`
 * (AreaChartGraphic, ColumnGraphic, AreaChartCard; components/CLAUDE.md):
 * the corner between the axes stays empty, the tick labels of a chart with
 * data take `text-chart-axis`, and the widest Y label starts on the card
 * title's line.
 */

// recharts' default tick margin: the gap between a tick's mark and its label.
const TICK_MARGIN = 2;

/**
 * The tick labels' colour: `text-chart-axis` while the chart draws data,
 * `text-secondary` over an all-zero series — the endpoints gap-fill every
 * period with zeros, so that is a chart with no data.
 *
 * @param {Array}    data       chart rows
 * @param {string[]} seriesKeys series drawn from them
 * @return {string} the colour's `var()`
 */
export const standardAxisTickColor = ( data, seriesKeys ) =>
	hasNonZeroValue( data, seriesKeys )
		? token( 'text-chart-axis' )
		: token( 'text-secondary' );

/**
 * The tick margin of a left Y axis whose right-aligned labels keep a chart's
 * `dx` gap to the plot. A `dx` moves the text but not the auto-sized axis, so
 * a negative one pushes the widest label past the axis' left edge, which is
 * the card's text line; as tick margin it widens the axis instead.
 *
 * @param {number} [dx] the chart's horizontal label offset
 * @return {number} the tick margin in px
 */
export const standardYTickMargin = ( dx = 0 ) =>
	Math.max( 0, TICK_MARGIN - dx );

let measureContext;

/**
 * A label's width in px as the axis draws it (Inter, 400); an estimate where
 * the canvas has no 2D context.
 *
 * @param {string} text     the label
 * @param {number} fontSize its font size in px
 * @return {number} the width in px
 */
export const measureLabelWidth = ( text, fontSize ) => {
	if ( undefined === measureContext ) {
		measureContext =
			document.createElement( 'canvas' ).getContext( '2d' ) ?? null;
	}
	if ( ! measureContext ) {
		return text.length * fontSize * 0.6;
	}
	measureContext.font = `400 ${ fontSize }px Inter, sans-serif`;
	return measureContext.measureText( text ).width;
};

/**
 * The X padding of a point-scale column chart: half a bar on each side, so
 * the outer bars run flush with the plot's edges and no empty band separates
 * the first one from the Y labels.
 *
 * @param {number} barSize the bars' width in px
 * @return {{left: number, right: number}} the padding
 */
export const standardColumnPadding = ( barSize ) => {
	const half = Math.ceil( barSize / 2 );
	return { left: half, right: half };
};

/**
 * Where a point-scale column chart draws an X label: centred on its bar,
 * except a first or last label wider than its bar, which would hang past the
 * plot's edge — under the Y labels on the left — and is anchored to the bar's
 * outer edge instead.
 *
 * @param {Object} args
 * @param {number} args.x          the bar's centre in px
 * @param {number} args.index      the bar's point
 * @param {number} args.pointCount number of points
 * @param {number} args.labelWidth the label's width in px
 * @param {number} args.barSize    the bars' width in px
 * @return {{x: number, textAnchor: string}} the label's anchor
 */
export const standardColumnTick = ( {
	x,
	index,
	pointCount,
	labelWidth,
	barSize,
} ) => {
	if ( labelWidth > barSize && 0 === index ) {
		return { x: x - barSize / 2, textAnchor: 'start' };
	}
	if ( labelWidth > barSize && pointCount - 1 === index ) {
		return { x: x + barSize / 2, textAnchor: 'end' };
	}
	return { x, textAnchor: 'middle' };
};
