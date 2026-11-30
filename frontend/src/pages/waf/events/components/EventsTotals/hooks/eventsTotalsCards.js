import { kpiDelta } from 'lib/kpiDelta';

const NONE = { positive: undefined, positiveGain: null, rising: null };

/**
 * One card's figures. A total the source cannot know (`null`) or a read that
 * failed with nothing held prints a dash and no change — never a zero. The
 * change is shown only where the answer carries a previous window, which the
 * backend sends for every compared period. `positiveGain` stays neutral — neither
 * direction is good or bad for these counts — and `rising` says which way the
 * count moved, for the card's arrow (Figma 10994:264516).
 *
 * @param {Object|undefined} entry       `{ total, prev_total }` of the card.
 * @param {Function}         format      Formatter of the headline value.
 * @param {boolean}          unavailable Whether the read failed with no answer held.
 * @return {{value: string, positive: string|undefined, positiveGain: null, rising: boolean|null, hasDelta: boolean}} Card fields.
 */
export const totalFigures = ( entry, format, unavailable ) => {
	const total = entry?.total;
	if ( unavailable || null === total || undefined === total ) {
		return { value: '–', ...NONE, hasDelta: false };
	}

	const { positive, positiveGain: rising } = kpiDelta(
		Number( total ),
		entry?.prev_total ?? null
	);

	return {
		value: format( Number( total ) ),
		positive,
		positiveGain: null,
		rising,
		hasDelta: undefined !== positive,
	};
};

/**
 * Each card's sparkline over the period: blocked and challenged from the
 * by-action series, allowed as every request of a bucket less those two.
 *
 * @param {Array} byAction `[{ period, block, challenge }]`
 * @param {Array} requests `[{ period, value }]`
 * @return {Object} `{ allowed, challenged, blocked }`, each `[{ period, value }]`.
 */
export const totalsSeries = ( byAction, requests ) => {
	const acted = new Map(
		byAction.map( ( row ) => [
			row.period,
			Number( row.block || 0 ) + Number( row.challenge || 0 ),
		] )
	);
	return {
		blocked: byAction.map( ( row ) => ( {
			period: row.period,
			value: Number( row.block || 0 ),
		} ) ),
		challenged: byAction.map( ( row ) => ( {
			period: row.period,
			value: Number( row.challenge || 0 ),
		} ) ),
		allowed: requests.map( ( row ) => ( {
			period: row.period,
			value: Math.max(
				0,
				Number( row.value || 0 ) - ( acted.get( row.period ) ?? 0 )
			),
		} ) ),
	};
};
