import { __, sprintf } from 'lib/i18n';
import { newestFirst } from './runs';

// In the order the comparison drawer lists them (Figma 12712:149497).
export const COMPARISON_METRICS = [
	{ key: 'score', label: __( 'Score' ), higher: true },
	{ key: 'fcp_ms', label: __( 'First contentful paint' ), unit: 'ms' },
	{ key: 'lcp_ms', label: __( 'Largest contentful paint' ), unit: 'ms' },
	{ key: 'ttfb_ms', label: __( 'Time to first byte' ), unit: 'ms' },
	{ key: 'tbt_ms', label: __( 'Total blocking time' ), unit: 'ms' },
	{ key: 'cls', label: __( 'Cumulative layout shift' ) },
	{ key: 'si_ms', label: __( 'Speed index' ), unit: 'ms' },
	{ key: 'tti_ms', label: __( 'Time to interactive' ), unit: 'ms' },
];
// The verdict is shown as the change's colour; the word stays for assistive
// technology, which a colour does not reach.
const VERDICTS = {
	unknown: __( 'Unavailable' ),
	same: __( 'Unchanged' ),
	better: __( 'Improved' ),
	worse: __( 'Regressed' ),
};
// Unit patterns are whole translatable strings, so a locale can place the unit,
// and the space before it, where its own grammar does.
const UNIT_FORMATS = {
	ms: ( number ) =>
		/* translators: %s: a duration in milliseconds. */
		sprintf( __( '%s ms' ), number ),
};
export const formatMetric = ( value, unit = '', signed = false ) => {
	if ( typeof value !== 'number' || ! Number.isFinite( value ) ) {
		return '—';
	}
	const number = `${ signed && value > 0 ? '+' : '' }${ Number(
		value.toFixed( 3 )
	) }`;
	return UNIT_FORMATS[ unit ] ? UNIT_FORMATS[ unit ]( number ) : number;
};
// A metric as shown: times in whole milliseconds, the precision Lighthouse
// reports them at, so the change and the verdict are taken from the figures on
// screen and a sub-millisecond wobble never reads as an improvement.
const metricValue = ( run, metric ) => {
	const value =
		metric.key === 'score' ? run.score : run.metrics?.[ metric.key ];
	return metric.unit === 'ms' && typeof value === 'number'
		? Math.round( value )
		: value;
};
export const compareRuns = ( selected ) => {
	if (
		selected.length !== 2 ||
		selected[ 0 ].id === selected[ 1 ].id ||
		selected.some(
			( row ) => row.status !== 'success' || row.url !== selected[ 0 ].url
		)
	) {
		return null;
	}
	const [ newer, older ] = [ ...selected ].sort( newestFirst );
	const metrics = COMPARISON_METRICS.map( ( metric ) => {
		const before = metricValue( older, metric );
		const after = metricValue( newer, metric );
		const valid =
			typeof before === 'number' &&
			Number.isFinite( before ) &&
			typeof after === 'number' &&
			Number.isFinite( after );
		const delta = valid ? after - before : null;
		let trend = 'unknown';
		if ( valid ) {
			trend =
				delta === 0
					? 'same'
					: ( metric.higher ? delta > 0 : delta < 0 )
					? 'better'
					: 'worse';
		}
		return {
			key: metric.key,
			label: metric.label,
			before: formatMetric( before, metric.unit ),
			after: formatMetric( after, metric.unit ),
			delta: formatMetric( delta, metric.unit, true ),
			trend,
			verdict: VERDICTS[ trend ],
		};
	} );
	return { older, newer, metrics };
};

// The runs a comparison can take: the successful ones, newest first. A
// scheduled run is one of them without a stored report, since the comparison
// reads the metrics the list already carries.
export const comparableRuns = ( runs ) =>
	runs.filter( ( run ) => run.status === 'success' ).sort( newestFirst );

/**
 * The pair the drawer compares: the runs picked, where they still make a pair,
 * otherwise the newest run and the one before it. "Newer" is never the oldest
 * run and "Older" is always older than "Newer", so the column headed "Older
 * run" holds the run picked under that name.
 *
 * @param {Array}  runs   comparable runs, newest first
 * @param {Object} chosen `{ olderId, newerId }`, either one missing
 * @return {?{older: Object, newer: Object}} null below two runs
 */
export const resolvePair = ( runs, chosen = {} ) => {
	if ( runs.length < 2 ) {
		return null;
	}
	const at = ( id ) => runs.findIndex( ( run ) => run.id === id );
	let newer = at( chosen.newerId );
	if ( newer < 0 || newer === runs.length - 1 ) {
		newer = 0;
	}
	let older = at( chosen.olderId );
	if ( older <= newer ) {
		older = newer + 1;
	}
	return { older: runs[ older ], newer: runs[ newer ] };
};

/**
 * What each select may offer around the current pair: "Older run" the runs
 * before the newer one, "Newer run" the runs after the older one.
 *
 * @param {Array}  runs comparable runs, newest first
 * @param {Object} pair `resolvePair()`'s answer
 * @return {{older: Array, newer: Array}} the runs each select lists
 */
export const pairOptions = ( runs, pair ) => {
	const newer = runs.indexOf( pair.newer );
	const older = runs.indexOf( pair.older );
	return {
		older: runs.filter( ( run, i ) => i > newer ),
		newer: runs.filter( ( run, i ) => i < older ),
	};
};

/**
 * Each run's label in the selects: its start to the minute, or to the second
 * for every run once two of them share a minute, so no two options read alike.
 *
 * @param {Array}    runs   comparable runs
 * @param {Function} format `( run, { seconds } ) => string`
 * @return {Map<number, string>} label by run id
 */
export const runLabels = ( runs, format ) => {
	const minutes = runs.map( ( run ) => format( run, { seconds: false } ) );
	const seconds = new Set( minutes ).size < minutes.length;
	return new Map(
		runs.map( ( run, i ) => [
			run.id,
			seconds ? format( run, { seconds: true } ) : minutes[ i ],
		] )
	);
};
