import { TREND_DIRECTION } from 'constants/trends';

/**
 * Change of a figure against the window of the same length right before it, in the
 * shape `components/TrendBadge` reads: a direction and a whole percent. The one
 * calculation behind the Dashboard, Real-time HTTP and DNS tiles; the KPI cards that
 * print the change as text use `lib/kpiDelta` instead.
 *
 * Null — no badge — where the comparison says nothing: no previous figure (the
 * backend leaves it out where it keeps no such window, and a panel that predates it
 * omits it), an empty previous window, or an unknown current figure. A current figure
 * of 0 against a busy previous window is a real drop and reads −100%.
 *
 * @param {number|null|undefined} current            Figure of the selected period.
 * @param {number|null|undefined} previous           Figure of the window before it.
 * @param {Object}                [options]
 * @param {boolean}               [options.dropSame] A change that rounds to 0% draws no
 *                                                   badge, instead of a neutral "same".
 * @return {?{direction: string, percent: number}} The trend, or null.
 */
export const trendBetween = (
	current,
	previous,
	{ dropSame = false } = {}
) => {
	if ( previous == null || current == null ) {
		return null;
	}

	const prev = Number( previous );
	const now = Number( current );

	if ( ! Number.isFinite( prev ) || prev <= 0 || ! Number.isFinite( now ) ) {
		return null;
	}

	const change = ( ( now - prev ) / prev ) * 100;
	const percent = Math.abs( Math.round( change ) );

	if ( percent === 0 ) {
		return dropSame
			? null
			: { direction: TREND_DIRECTION.SAME, percent: 0 };
	}

	return {
		direction: change > 0 ? TREND_DIRECTION.UP : TREND_DIRECTION.DOWN,
		percent,
	};
};

/**
 * A trend as the screen shows it, in a whole percent. `trendBetween()` already
 * gives one; a trend another source sends with decimals (the backend's
 * `TrendCalculator`, the panel) is rounded here, so no trend on screen prints
 * more precision than the rest. A change that rounds to 0% is no change: it
 * reads as the same, whatever direction it came with.
 *
 * @param {{direction: string, percent: number}} trend The trend to show.
 * @return {{direction: string, percent: number}} The trend in a whole percent.
 */
export const wholeTrend = ( trend ) => {
	const rounded = Math.round( Math.abs( Number( trend.percent ) ) );
	const percent = Number.isFinite( rounded ) ? rounded : 0;

	return {
		direction: 0 === percent ? TREND_DIRECTION.SAME : trend.direction,
		percent,
	};
};
