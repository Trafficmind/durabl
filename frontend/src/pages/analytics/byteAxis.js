import { formatBytesUnit } from '../../lib/chartUtils';
import { niceAxisTicks } from '../../components/graphics/graphicUtils';

/**
 * A byte axis on round steps in one unit: the unit is the peak's, and the
 * ticks are a nice step *in that unit*, since byte-based steps read 28.61 /
 * 57.22 once divided. Pass `ticks`, `domain` and `formatter` as the chart's
 * `yTicks`, `yDomain` and `yTickFormatter`.
 *
 * @param {number}  peak                The largest value the chart draws, in bytes.
 * @param {Object}  [options]
 * @param {number}  [options.intervals] About how many steps the axis takes (5).
 * @param {boolean} [options.withUnit]  Print the unit on every tick ("30 MB"),
 *                                      or the bare number for an axis whose
 *                                      legend carries the units (Overview).
 * @return {{ticks: number[], domain: number[], formatter: Function}} The axis.
 */
export const byteAxis = ( peak, { intervals = 5, withUnit = false } = {} ) => {
	const { unit, factor } = formatBytesUnit( peak );
	const ticks = niceAxisTicks( peak / factor, intervals ).map(
		( tick ) => tick * factor
	);
	const number = ( value ) =>
		String( Number( ( value / factor ).toPrecision( 12 ) ) );
	return {
		ticks,
		domain: [ 0, ticks.at( -1 ) ],
		formatter: withUnit
			? ( value ) => `${ number( value ) } ${ unit }`
			: number,
	};
};
