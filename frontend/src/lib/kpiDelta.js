/**
 * Change against the previous window, as the KPI card shows it: a whole percent
 * with no sign, as the trend badges read it (`lib/trend`) — the card's arrow says
 * which way the figure moved, so a fall reads "↘12%", never "↘-12%". Nothing at
 * all without a prior baseline — including a `null` one, which means no previous
 * window is kept — or with an unknown current figure.
 *
 * An empty current window against a busy previous one is the full −100% drop,
 * not a neutral zero. The first activity of a window then moves the figure a
 * step up from the end of the scale instead of flipping it from 0 to a near
 * −100% drop.
 *
 * A change that rounds to 0% reads '0%' with no gain and no arrow.
 *
 * With `lowerIsBetter` (a load time) a fall reads as the gain, so the card paints a
 * faster page green and a slower one red. Colour and direction then part ways, so
 * `rising` carries the direction for the card's trend arrow.
 *
 * @param {number|null} total                   Current window total; null when unknown.
 * @param {number|null} prevTotal               Previous window total.
 * @param {Object}      [options]
 * @param {boolean}     [options.lowerIsBetter] A smaller figure is the better one.
 * @return {{positive: string|undefined, positiveGain: boolean|null, rising?: boolean}} Card fields.
 */
export const kpiDelta = (
	total,
	prevTotal,
	{ lowerIsBetter = false } = {}
) => {
	const current =
		null === total || undefined === total ? NaN : Number( total );
	const previous = Number( prevTotal );
	if ( ! ( previous > 0 ) || ! Number.isFinite( current ) ) {
		return { positive: undefined, positiveGain: null };
	}

	const change = Math.round( ( ( current - previous ) / previous ) * 100 );

	// No change is neither a gain nor a loss: no colour, no arrow.
	if ( 0 === change ) {
		return { positive: '0%', positiveGain: null };
	}

	const rising = change > 0;
	const figure = `${ Math.abs( change ) }%`;
	if ( lowerIsBetter ) {
		return {
			positive: figure,
			positiveGain: ! rising,
			rising,
		};
	}
	return { positive: figure, positiveGain: rising };
};

/**
 * The figures a card prints. A read that failed with nothing left to show reads
 * as a dash with no change — a zero would claim the site had no traffic. A failed
 * refetch keeps its last answer, so a card holding data keeps showing it.
 *
 * @param {Object}   root0
 * @param {Object}   root0.entry       `{ total, prev_total }` of the card.
 * @param {Function} root0.format      Formatter of the headline value.
 * @param {boolean}  root0.showDelta   Whether the card shows a change at all.
 * @param {boolean}  root0.unavailable Whether its read failed with no answer held.
 * @return {{value: string, positive: string|undefined, positiveGain: boolean|null}} Card fields.
 */
export const cardFigures = ( { entry, format, showDelta, unavailable } ) => {
	if ( unavailable ) {
		return { value: '–', positive: undefined, positiveGain: null };
	}

	return {
		value: format( entry.total ?? 0 ),
		...( showDelta
			? kpiDelta( entry.total, entry.prev_total )
			: { positive: undefined, positiveGain: null } ),
	};
};
