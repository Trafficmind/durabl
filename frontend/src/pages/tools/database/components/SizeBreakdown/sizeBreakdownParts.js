/**
 * Pure helpers for the size breakdown's legend: each part's colour and printed
 * size, which parts the row draws and which go behind "+N More", and the sums
 * "+N More" can print.
 */
import { SERIES, formatSize, shareOf } from '../../databaseView';

/**
 * Each part with its colour and its printed size. The colours follow the parts'
 * order unless a part names its own (`series`).
 *
 * @param {Array<Object>} parts `{ key, label, size, series? }`
 * @return {Array<Object>} the parts with `series` and `sizeText`
 */
export const legendParts = ( parts ) =>
	parts.map( ( part, index ) => ( {
		...part,
		series: part.series ?? SERIES[ index ],
		sizeText: formatSize( part.size ),
	} ) );

/**
 * A part's share of the total as the bar's tooltip prints it: one decimal, as
 * the tab prints sizes. A part too small to reach 0.1% reads "<0.1%" rather
 * than "0.0%", which would say it holds nothing.
 *
 * @param {number} size  the part's bytes
 * @param {number} total the total's bytes
 * @return {string} the share, e.g. "81.8%"
 */
export const shareText = ( size, total ) => {
	const share = shareOf( size, total );
	if ( 0 === share ) {
		return '0%';
	}
	return share < 0.05 ? '<0.1%' : `${ share.toFixed( 1 ) }%`;
};

/**
 * The parts the row draws and those behind "+N More": the first `fit`, every
 * part while no fit is measured (`null`).
 *
 * @param {Array<Object>} parts the legend's parts
 * @param {?number}       fit   how many fit the row
 * @return {{ shown: Array<Object>, hidden: Array<Object> }} the two groups
 */
export const splitParts = ( parts, fit ) => {
	const limit = null === fit ? parts.length : Math.min( fit, parts.length );
	return { shown: parts.slice( 0, limit ), hidden: parts.slice( limit ) };
};

/**
 * Parts' sizes added up and printed, as "+N More" shows its hidden parts.
 *
 * @param {Array<Object>} parts the parts
 * @return {string} the printed sum
 */
export const sumSize = ( parts ) =>
	formatSize(
		parts.reduce( ( sum, part ) => sum + ( Number( part.size ) || 0 ), 0 )
	);

/**
 * Every sum "+N More" can print: it hides the parts from some position to the
 * end, so the sum of each such tail. The measuring copy draws them all, so its
 * "+N More" entry is as wide as the widest (a smaller sum can print wider:
 * 999.5 KB against 1.0 MB).
 *
 * @param {Array<Object>} parts the legend's parts
 * @return {string[]} the printed sums, one per tail of one part or more
 */
export const tailSizes = ( parts ) =>
	parts.slice( 1 ).map( ( _, index ) => sumSize( parts.slice( index + 1 ) ) );
