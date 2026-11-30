import { buildEmptyPeriodSeries } from './dates';

/**
 * Sample data shown behind a locked page's upsell overlay.
 *
 * A gated page whose queries are disabled renders zeros, empty tables and
 * "No data available" placeholders — which reads as *broken*, not as *locked*,
 * and sells the feature badly. Instead each gated page's data hooks feed a
 * preview fixture built from these helpers, so the blurred backdrop shows the
 * feature alive.
 *
 * Three rules govern everything in here:
 *
 * 1. **Only behind an upsell that names the locked feature.** These are
 *    fabricated numbers, so they belong only where something on screen says
 *    so: a page under `PremiumUpsellModal`, or a row under
 *    `components/PremiumLockSection` — whose overlay is hover-only, so every
 *    card in that row must also carry a `PremiumBadge` in its header, or at
 *    rest the sample reads as the site's own data (the Dashboard's CDN row
 *    and AI bot cards, Analytics Overview's Bandwidth Saved card).
 *    Surfaces with no upsell at all — SSL/TLS — get no fixture.
 * 2. **Never cached.** A preview must not be written to the query cache, or
 *    it survives into the real data after an upgrade — so never `initialData`
 *    or `setQueryData`. The default route is TanStack's `placeholderData`. The
 *    exception is a key another screen reads **ungated**: a real answer may
 *    already be cached there, and `placeholderData` yields to it, showing real
 *    data under the Premium badge. Such a hook swaps the sample in explicitly
 *    instead, through `lockedRead()` below (the Dashboard's Crawl Control).
 * 3. **Deterministic.** No `Math.random()`/`Date.now()` in the value shape, or
 *    every render produces a different chart and React re-renders forever.
 *    Values come from `previewNoise` below, seeded only by index.
 */

// Deterministic 0..1 "randomness" from two incommensurable sine waves — no
// PRNG state, same input always gives the same output, and the result has no
// visible period at the lengths we draw (24-30 points).
const previewNoise = ( index, seed = 0 ) => {
	const a = Math.sin( ( index + 1 ) * 12.9898 + seed * 4.1414 );
	const b = Math.sin( ( index + 1 ) * 78.233 + seed * 1.618 );
	const mixed = ( a * 43758.5453 + b * 21391.7321 ) % 1;
	return Math.abs( mixed );
};

/**
 * A plausible-looking value curve: a gentle diurnal swell (so the chart reads
 * as traffic rather than noise) plus jitter, scaled into `[min, max]`.
 *
 * @param {number} index  point index.
 * @param {number} count  total points, so the swell spans the whole range.
 * @param {number} min    floor — keep it > 0, see `previewSeries`.
 * @param {number} max    ceiling.
 * @param {number} [seed] vary to decorrelate sibling series.
 */
const previewValue = ( index, count, min, max, seed = 0 ) => {
	const phase = ( index / Math.max( 1, count - 1 ) ) * Math.PI * 2;
	// 0..1, peaking around two-thirds through — a daily traffic shape.
	const swell = ( Math.sin( phase - Math.PI / 2 ) + 1 ) / 2;
	const jitter = previewNoise( index, seed );
	const blended = swell * 0.72 + jitter * 0.28;
	return Math.round( min + blended * ( max - min ) );
};

/**
 * `{ period, value }` points across the period's real time buckets — the same
 * axis the live series would occupy, so axes and tooltips look right.
 *
 * Values never dip to zero: the cards decide "real chart vs. empty
 * placeholder" with value-aware predicates (`hasData`, `hasNonZeroValue`,
 * `.some( v => v > 0 )`), so an all-zero preview would still render the empty
 * state and defeat the point.
 *
 * @param {string} period       selected range key (e.g. '24h').
 * @param {Object} [root1]
 * @param {number} [root1.min]
 * @param {number} [root1.max]
 * @param {number} [root1.seed]
 */
export const previewSeries = (
	period,
	{ min = 40, max = 900, seed = 0 } = {}
) => {
	const buckets = buildEmptyPeriodSeries( period );
	return buckets.map( ( bucket, index ) => ( {
		period: bucket.period,
		value: previewValue( index, buckets.length, min, max, seed ),
	} ) );
};

/**
 * Like `previewSeries` but emits several named value fields per bucket, each
 * decorrelated — for stacked/multi-series charts that read one row per bucket
 * (e.g. `{ period, uploads, refresh, deletes }`).
 *
 * @param {string} period
 * @param {Object} fields `{ [fieldName]: { min, max } }`, insertion-ordered.
 */
export const previewMultiSeries = ( period, fields ) => {
	const buckets = buildEmptyPeriodSeries( period );
	const names = Object.keys( fields );
	return buckets.map( ( bucket, index ) => {
		const row = { period: bucket.period };
		names.forEach( ( name, seed ) => {
			const { min = 10, max = 400 } = fields[ name ] ?? {};
			row[ name ] = previewValue(
				index,
				buckets.length,
				min,
				max,
				seed + 1
			);
		} );
		return row;
	} );
};

/**
 * Sum of a preview series' values — for the scalar KPI that usually
 * accompanies a chart, so the headline total agrees with the curve above it.
 *
 * @param {Array} series
 */
export const previewTotal = ( series ) =>
	series.reduce( ( sum, point ) => sum + ( point.value || 0 ), 0 );

/**
 * Deterministically spread a total across labelled categories, descending, so
 * ranked lists and top-N breakdowns look naturally distributed instead of flat.
 * The largest bucket gets ~35% and each subsequent one decays, with the
 * remainder pushed into the last so the parts sum exactly to `total`.
 *
 * @param {Array<string>} labels
 * @param {number}        total
 */
export const previewDistribution = ( labels, total ) => {
	const weights = labels.map( ( _, index ) => 1 / Math.pow( 1.6, index ) );
	const weightSum = weights.reduce( ( a, b ) => a + b, 0 );
	let remaining = total;
	return labels.map( ( label, index ) => {
		const isLast = index === labels.length - 1;
		const value = isLast
			? Math.max( 0, remaining )
			: Math.round( ( weights[ index ] / weightSum ) * total );
		remaining -= value;
		return { label, value };
	} );
};

/**
 * Slice a full preview row set down to the caller's paging window and report
 * the full length as `totalCount` — the `{ data, totalCount }` envelope shape
 * every paginated preview endpoint returns, honouring the same `_start`/`_end`
 * react-admin-style params the real endpoint would.
 *
 * @param {Array}  rows
 * @param {Object} [params]
 * @param {number} [params._start]
 * @param {number} [params._end]
 */
export const previewPage = ( rows, params = {} ) => {
	const start = Number( params._start ) || 0;
	const end = params._end === undefined ? rows.length : Number( params._end );
	return { data: rows.slice( start, end ), totalCount: rows.length };
};

/**
 * What a locked card shows, given its sample and its (disabled) query — the
 * explicit swap rule 2 allows where `placeholderData` is not enough.
 *
 * The sample wins over **anything** in the cache: another screen reading the
 * same key ungated may have put a real answer there, and showing it under the
 * Premium badge is the thing this exists to prevent. A locked card is also
 * never in error — its query never ran, so a failure cached by that other
 * screen must not turn the sample into "Data unavailable".
 *
 * @param {?Object} sample the preview fixture while locked, null otherwise
 * @param {Object}  query  the card's TanStack query result
 * @return {{data: any, isError: boolean}} what the card should render
 */
export const lockedRead = ( sample, query ) =>
	sample
		? { data: sample, isError: false }
		: { data: query?.data, isError: Boolean( query?.isError ) };
