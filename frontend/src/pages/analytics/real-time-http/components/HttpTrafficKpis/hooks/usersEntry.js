/**
 * The Users card's entry: distinct visitors over the window and the window
 * before it, with the per-interval distinct series for the sparkline.
 *
 * @param {Object|null} total  `{ total, prev_total }` from the window total read.
 * @param {Array}       series `[{ period, value }]` per-interval distinct visitors.
 * @return {{total: number, prev_total: number|null, data: Array}} Card entry.
 */
export const usersEntry = ( total, series ) => ( {
	total: Number( total?.total ?? 0 ),
	prev_total:
		null === total?.prev_total || undefined === total?.prev_total
			? null
			: Number( total.prev_total ),
	data: series,
} );
