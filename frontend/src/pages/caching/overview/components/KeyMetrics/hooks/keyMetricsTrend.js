import { TREND_DIRECTION } from 'constants/trends';

const sum = ( values ) => values.reduce( ( acc, n ) => acc + n, 0 );

/**
 * Trend of a Key Metrics series in the shape `components/TrendBadge` reads:
 * the second half of the window against the first half, as a whole percent.
 *
 * Returns null when there is no baseline to compare against (fewer than two
 * points, or a first half that sums to zero), so the tile shows no badge
 * instead of a misleading 0% or an infinite one.
 *
 * @param {number[]} values series values in time order
 * @return {?{direction: string, percent: number}} the trend, or null
 */
export const keyMetricsTrend = ( values ) => {
	if ( values.length < 2 ) {
		return null;
	}
	const mid = Math.floor( values.length / 2 );
	const first = sum( values.slice( 0, mid ) );
	if ( first <= 0 ) {
		return null;
	}
	const second = sum( values.slice( mid ) );
	const percent = Math.round( ( ( second - first ) / first ) * 100 );

	if ( percent === 0 ) {
		return { direction: TREND_DIRECTION.SAME, percent: 0 };
	}

	return {
		direction: percent > 0 ? TREND_DIRECTION.UP : TREND_DIRECTION.DOWN,
		percent: Math.abs( percent ),
	};
};

/**
 * Whether a tile draws the decorative "no data" curve instead of its sparkline:
 * every bucket of the count series is zero.
 *
 * @param {Array<{value: number}>} series the sparkline points
 * @return {boolean} whether to draw the placeholder
 */
export const sparkIsEmpty = ( series ) =>
	! series.some( ( point ) => Number( point.value ) > 0 );
