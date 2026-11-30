/**
 * Build a case-insensitive icon-URL resolver from a lowercase-keyed brand map.
 * Matches an exact key first, then a substring of the token (so "Mobile Safari"
 * → Safari), else returns the fallback icon. Shared by the browser and
 * AI-operator icon maps.
 *
 * @param {Object<string,string>} iconMap  Lowercase brand token → icon URL.
 * @param {string}                fallback Icon URL for unmatched tokens.
 * @return {(token: string) => string} Resolver returning an icon URL.
 */
export const makeIconResolver = ( iconMap, fallback ) => ( token ) => {
	const key = String( token ?? '' ).toLowerCase();
	if ( iconMap[ key ] ) {
		return iconMap[ key ];
	}
	const match = Object.keys( iconMap ).find( ( name ) =>
		key.includes( name )
	);
	return match ? iconMap[ match ] : fallback;
};
