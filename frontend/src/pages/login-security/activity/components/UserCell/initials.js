// A letter or a digit of any script; punctuation and symbols are never initials.
const INITIAL = /[\p{L}\p{N}]/u;

/**
 * Up to two letters for an avatar: the first letters of the first two words, or
 * the first two letters of a single word ("Maria Keller" → "MK", "admin" → "AD").
 * Only letters and digits count, so `Bold "Q"` reads "BQ".
 *
 * @param {string} [name]
 * @return {string} upper-case initials, empty for a name without a letter or a digit
 */
export const initialsOf = ( name ) => {
	const words = String( name ?? '' )
		.trim()
		.split( /[\s._@-]+/ )
		.map( ( word ) =>
			Array.from( word )
				.filter( ( char ) => INITIAL.test( char ) )
				.join( '' )
		)
		.filter( Boolean );
	if ( ! words.length ) {
		return '';
	}
	const letters =
		words.length > 1
			? Array.from( words[ 0 ] )[ 0 ] + Array.from( words[ 1 ] )[ 0 ]
			: Array.from( words[ 0 ] ).slice( 0, 2 ).join( '' );

	return letters.toUpperCase();
};
