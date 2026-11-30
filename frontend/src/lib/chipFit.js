/**
 * How many chips a collapsed `TagInput` draws on its one line, the rest going
 * behind "+N more" (`components/TagInput`, the `collapse` prop).
 */

/**
 * How many chips fit a line of `available` px. Chips are `gap` apart; once
 * not all of them are drawn, the "+N more" text (`more`) follows the last
 * drawn chip after one more `gap`. `max` is the most chips ever drawn
 * collapsed, whatever the width. Never fewer than one chip while there is
 * one: a chip wider than the line is cut by its own ellipsis.
 *
 * @param {Object}   args
 * @param {number}   args.available the line's width, its padding excluded
 * @param {number[]} args.widths    each chip's natural width, in order
 * @param {number}   args.gap       the space between two items of the line
 * @param {number}   args.more      the width of the "+N more" text
 * @param {number}   [args.max]     the most chips drawn collapsed
 * @return {number} how many chips to draw
 */
export const fitChipCount = ( { available, widths, gap, more, max } ) => {
	const total = widths.length;
	if ( ! total ) {
		return 0;
	}
	const ceiling = Math.max(
		1,
		Math.min( total, Number.isFinite( max ) ? max : total )
	);
	const lineWidth = ( count ) =>
		widths
			.slice( 0, count )
			.reduce(
				( sum, width, index ) => sum + width + ( index > 0 ? gap : 0 ),
				0
			);

	if ( ceiling === total && lineWidth( total ) <= available ) {
		return total;
	}
	let count = ceiling;
	while ( count > 1 && lineWidth( count ) + gap + more > available ) {
		count -= 1;
	}
	return count;
};
