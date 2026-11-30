/**
 * The readable form of a wire key no label map names yet: underscores become
 * spaces and the first letter is capitalised (`new_edge_type` → "New edge
 * type"). A shared label map falls back to it, so a value the panel or the edge
 * adds later never reaches the screen as its raw key.
 *
 * @param {*} value the wire value
 * @return {string} the readable form, `''` for an empty value
 */
export const humanizeKey = ( value ) => {
	const text = String( value ?? '' )
		.replace( /_+/g, ' ' )
		.trim();
	return text ? text.charAt( 0 ).toUpperCase() + text.slice( 1 ) : '';
};

/**
 * The label a map holds for a key, read as an own property only, so a key such
 * as `constructor` never resolves to an inherited member.
 *
 * @param {Object} map the label map
 * @param {string} key the key
 * @return {string|undefined} the label, `undefined` when the map has none
 */
export const ownLabel = ( map, key ) =>
	Object.prototype.hasOwnProperty.call( map, key ) ? map[ key ] : undefined;
