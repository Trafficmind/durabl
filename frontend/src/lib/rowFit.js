/**
 * How many entries of a one-row legend fit its width, the rest going behind
 * "+N More" — the count `hooks/useRowFit` measures for every chart legend
 * drawn as a row (the stacked chart legend, Threat Activity's series toggles,
 * the Database size breakdowns).
 */

/**
 * An element's natural width: what it takes laid out at `max-content`, as the
 * measuring copies lay their entries out, rounded up so a fraction never makes
 * a row look one pixel wider than it is.
 *
 * @param {?HTMLElement} element the element
 * @return {number} its width in px, 0 without an element
 */
export const naturalWidth = ( element ) =>
	element ? Math.ceil( element.scrollWidth ) : 0;

/**
 * How many entries fit one row of `available` px. Each entry after the first
 * adds `separator` (the gap, an inset, a rule) before its own width; once not
 * all of them fit, the "+N More" entry (`more`, after its own separator) needs
 * room too. Never fewer than one entry.
 *
 * @param {Object}   args
 * @param {number}   args.available the row's width
 * @param {number[]} args.widths    each entry's narrowest width, in order
 * @param {number}   args.separator what each entry after the first adds
 * @param {number}   args.more      the "+N More" entry's width
 * @return {number} how many entries to draw
 */
export const rowFitCount = ( { available, widths, separator, more } ) => {
	const rowWidth = ( count ) =>
		widths
			.slice( 0, count )
			.reduce(
				( sum, width, index ) =>
					sum + width + ( index > 0 ? separator : 0 ),
				0
			);

	if ( rowWidth( widths.length ) <= available ) {
		return widths.length;
	}
	let count = widths.length - 1;
	while ( count > 1 && rowWidth( count ) + separator + more > available ) {
		count -= 1;
	}
	return Math.max( 1, count );
};
