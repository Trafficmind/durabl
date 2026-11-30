import dayjs from 'dayjs';
import { evenAxisTicks } from 'components/graphics/graphicUtils';

export { evenAxisTicks };

// The label step, in minutes, of each intraday range: about six labels on
// round clock times (Figma's 24-hour axis: 00:00, 04:00 … 20:00).
const CLOCK_TICK_STEP = { '30m': 5, '6h': 60, '12h': 120, '24h': 240 };

/**
 * X ticks on round clock times: the points whose local time of day is a
 * multiple of `stepMinutes`. A fixed label count spread over 24 hourly
 * buckets lands on uneven hours (00:00, 05:00, 09:00, 14:00 …), as 23 gaps
 * divide by no count of labels between 3 and 23. Null when fewer than two
 * points fall on the step.
 *
 * @param {Array}  points      chart points with `sortTime` and `name`
 * @param {number} stepMinutes the label step
 * @return {?Array} the tick names
 */
export const clockAxisTicks = ( points, stepMinutes ) => {
	if ( ! Array.isArray( points ) || ! stepMinutes ) {
		return null;
	}
	const ticks = points
		.filter( ( point ) => {
			const time = dayjs( point.sortTime );
			return (
				0 === time.second() &&
				0 === ( time.hour() * 60 + time.minute() ) % stepMinutes
			);
		} )
		.map( ( point ) => point.name );
	return ticks.length >= 2 ? ticks : null;
};

/**
 * The X ticks of a caching time chart: round clock times on the intraday
 * ranges, else `count` labels spread evenly with both ends shown.
 *
 * @param {Array}  points chart points with `sortTime` and `name`
 * @param {string} period selected range key
 * @param {number} count  label count for the other ranges
 * @return {?Array} the tick names
 */
export const timeAxisTicks = ( points, period, count ) =>
	clockAxisTicks( points, CLOCK_TICK_STEP[ period ] ) ??
	evenAxisTicks( points, count );

/**
 * 24-hour time-axis labels for the caching charts (Figma uses `HH:mm`, e.g.
 * 00:00 / 04:00), with a date prefix only on the multi-day ranges.
 *
 * The default is the literal `'24h'`, not `DEFAULT_PERIOD`: it means "label as
 * a clock", not "the page's default range" — callers that pass no period want
 * an intraday axis (see `useDynamicCacheTimeline`), and tying it to the page
 * default would silently switch them to dates if that default ever moves.
 *
 * @param {string} iso      timestamp
 * @param {string} [period] selected range key
 */
export const formatAxisTime = ( iso, period = '24h' ) => {
	const d = dayjs( iso );
	if ( period === '30d' ) {
		return d.format( 'DD.MM' );
	}
	if ( period === '7d' ) {
		return d.format( 'DD.MM' );
	}
	return d.format( 'HH:mm' );
};

/**
 * Re-label sorted chart points (carrying `sortTime`) so axis names are
 * unique across the whole span — hourly buckets over a multi-day range
 * would otherwise repeat `HH:mm`, which makes recharts pile the explicit
 * ticks onto the first matching category. The 24-hour range repeats one
 * too: its 25 hourly buckets start and end on the same time of day (16:00
 * yesterday and today), so once that hour is a labelled one the last label
 * is drawn over the first.
 *
 * @param {Array} points sorted points with `sortTime` and `name`
 */
export const uniqueAxisNames = ( points ) => {
	if ( ! Array.isArray( points ) || points.length < 2 ) {
		return points;
	}
	const step = points[ 1 ].sortTime - points[ 0 ].sortTime;
	const range = points[ points.length - 1 ].sortTime - points[ 0 ].sortTime;
	const distinct = new Set( points.map( ( p ) => p.name ) ).size;
	if ( range <= 26 * 3600 * 1000 && distinct === points.length ) {
		return points;
	}
	const fmt = step >= 20 * 3600 * 1000 ? 'DD.MM' : 'DD.MM HH:mm';
	return points.map( ( p ) => ( {
		...p,
		name: dayjs( p.sortTime ).format( fmt ),
	} ) );
};

/**
 * Display-only counterpart of {@link uniqueAxisNames}: drops the
 * disambiguating date prefix from a "DD.MM HH:mm" category value so the
 * axis shows plain times, while the underlying names stay unique.
 *
 * @param {string} name axis category value
 */
export const axisTimeLabel = ( name ) =>
	typeof name === 'string' && name.includes( ' ' )
		? name.slice( name.indexOf( ' ' ) + 1 )
		: name;
