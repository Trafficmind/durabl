/**
 * Which stacked-legend items are drawn and which go behind "+N More".
 *
 * Past `maxItems` the rest overflow into the "+N More" list. An empty legend
 * is cut to `maxItems` too, but lists nothing behind it: the list is there
 * for the hidden figures, and an empty chart has none.
 *
 * @param {Array}   items      legend items
 * @param {number}  [maxItems] how many to draw (no limit when unset)
 * @param {boolean} isEmpty    the chart has no data
 * @return {{ shown: Array, overflow: Array }} drawn and overflowing items
 */
export const stackedOverflow = ( items, maxItems, isEmpty ) => {
	if ( ! maxItems || items.length <= maxItems ) {
		return { shown: items, overflow: [] };
	}
	return {
		shown: items.slice( 0, maxItems ),
		overflow: isEmpty ? [] : items.slice( maxItems ),
	};
};

/**
 * The widest a name may need before it truncates: a longer one (a referrer URL)
 * is cut with an ellipsis, as the one-row legend always did, rather than
 * pushing entries behind "+N More".
 */
export const LABEL_CAP = 120;

/**
 * The narrowest an entry may be drawn: its figure whole, and its label line
 * whole up to `LABEL_CAP` of name.
 *
 * @param {Object} entry
 * @param {number} entry.labelLine the label line's natural width (dot, gap, name)
 * @param {number} entry.labelText the name's natural width
 * @param {number} entry.value     the figure line's natural width
 * @return {number} the entry's minimum content width
 */
export const entryMinWidth = ( { labelLine, labelText, value } ) =>
	Math.max( value, labelLine - labelText + Math.min( labelText, LABEL_CAP ) );
