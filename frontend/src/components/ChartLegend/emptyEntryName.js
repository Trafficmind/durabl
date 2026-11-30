/**
 * What a legend entry reads while its chart is empty: its own name, which
 * stays, or `emptyText` for a placeholder with none — the `{ key, color }`
 * stand-ins (`text: ''`) a legend whose names come from the data passes when
 * there is no data to name its series.
 *
 * @param {*}      name      the entry's `text` or `label`
 * @param {string} emptyText the legend's empty-state text
 * @return {*} what the entry reads
 */
export const emptyEntryName = ( name, emptyText ) =>
	null === name || undefined === name || '' === name ? emptyText : name;
