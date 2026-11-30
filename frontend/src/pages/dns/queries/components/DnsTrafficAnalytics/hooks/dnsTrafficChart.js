import { formatNumberShort } from 'lib/utils';
import { niceAxisMax } from 'components/graphics/graphicUtils';
import { CHART_COLORS } from '../../../chartConfig';

const Y_INTERVALS = 5;
const Y_HEADROOM = 1.1;

const sum = ( arr ) => arr.reduce( ( acc, n ) => acc + n, 0 );

// While no series is in (loading, empty, a failed read, every switch of the
// type select), the stacked legend keeps a row of blank entries in the series
// colours, so the card is as tall as it will be once the read lands rather than
// growing a legend row then (components/CLAUDE.md, Loading vs. empty).
export const EMPTY_LEGEND = CHART_COLORS.map( ( color, index ) => ( {
	key: `empty-${ index }`,
	color,
	text: '',
} ) );

const yScale = ( data, seriesKeys ) => {
	const dataMax = data.reduce(
		( max, point ) =>
			seriesKeys.reduce(
				( m, key ) => Math.max( m, point[ key ] || 0 ),
				max
			),
		0
	);
	const niceMax = niceAxisMax( dataMax, Y_INTERVALS );
	const yTicks = Array.from( { length: Y_INTERVALS + 1 }, ( _, i ) =>
		Math.round( ( niceMax * i ) / Y_INTERVALS )
	);
	return { yTicks, yDomain: [ 0, Math.round( niceMax * Y_HEADROOM ) ] };
};

/**
 * Everything the Traffic analytics card draws from one breakdown read: the
 * series colours, the stacked legend (every series over its total, busiest
 * first; `EMPTY_LEGEND` while there is none) and the Y scale.
 *
 * @param {Array}      data       chart rows, one per time bucket
 * @param {string[]}   seriesKeys the series the rows carry
 * @param {Array|null} xTicks     X-axis labels to show
 */
export const deriveChart = ( data, seriesKeys, xTicks ) => {
	const colorByLabel = Object.fromEntries(
		seriesKeys.map( ( name, i ) => [
			name,
			CHART_COLORS[ i % CHART_COLORS.length ],
		] )
	);
	const legend = seriesKeys
		.map( ( name ) => ( {
			name,
			total: sum( data.map( ( point ) => point[ name ] || 0 ) ),
		} ) )
		.sort( ( a, b ) => b.total - a.total )
		.map( ( { name, total } ) => ( {
			key: name,
			color: colorByLabel[ name ],
			text: name,
			value: formatNumberShort( total ),
			// The raw total, so "+N More" shows the sum of the series it
			// hides (ChartLegend).
			count: total,
		} ) );

	return {
		data,
		seriesKeys,
		colorByLabel,
		xTicks,
		legend: legend.length ? legend : EMPTY_LEGEND,
		...yScale( data, seriesKeys ),
	};
};
