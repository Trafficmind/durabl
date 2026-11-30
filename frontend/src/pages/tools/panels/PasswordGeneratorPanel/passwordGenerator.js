// The characters each option adds. Symbols are the printable ASCII ones that
// survive being pasted into a form or a shell unquoted more often than not.
export const CHARACTER_SETS = {
	upper: 'ABCDEFGHIJKLMNOPQRSTUVWXYZ',
	lower: 'abcdefghijklmnopqrstuvwxyz',
	numbers: '0123456789',
	symbols: '!@#$%^&*()-_=+[]{};:,.?/~',
};

// Characters easy to misread for one another (0/O, l/1/I, …).
export const AMBIGUOUS = '0O1lI|';

export const LENGTH_LIMITS = { min: 8, max: 64 };

export const DEFAULT_OPTIONS = {
	length: 20,
	upper: true,
	lower: true,
	numbers: true,
	symbols: true,
	excludeAmbiguous: false,
};

/**
 * A uniformly random index below `size`, from the browser's CSPRNG — rejection
 * sampling, so no index is more likely than another.
 *
 * @param {number} size how many choices
 * @return {number} an index in [0, size)
 */
const randomIndex = ( size ) => {
	const limit = Math.floor( 0x100000000 / size ) * size;
	const buffer = new Uint32Array( 1 );
	do {
		window.crypto.getRandomValues( buffer );
	} while ( buffer[ 0 ] >= limit );
	return buffer[ 0 ] % size;
};

/**
 * The character sets the options ask for, ambiguous characters taken out when
 * asked. Empty when every set is off.
 *
 * @param {Object} options `DEFAULT_OPTIONS`' shape
 * @return {string[]} one string per chosen set
 */
export const chosenSets = ( options ) =>
	Object.keys( CHARACTER_SETS )
		.filter( ( key ) => options[ key ] )
		.map( ( key ) =>
			options.excludeAmbiguous
				? [ ...CHARACTER_SETS[ key ] ]
						.filter( ( c ) => ! AMBIGUOUS.includes( c ) )
						.join( '' )
				: CHARACTER_SETS[ key ]
		)
		.filter( Boolean );

/**
 * A random password: at least one character from every chosen set, the rest
 * from all of them, shuffled. Generated in the browser; nothing is sent.
 *
 * @param {Object} options `DEFAULT_OPTIONS`' shape
 * @return {string} the password, or '' when no set is chosen
 */
export const generatePassword = ( options ) => {
	const sets = chosenSets( options );
	if ( ! sets.length ) {
		return '';
	}
	const length = Math.min(
		LENGTH_LIMITS.max,
		Math.max( LENGTH_LIMITS.min, Number( options.length ) || 0 )
	);
	const all = sets.join( '' );
	const chars = sets.map( ( set ) => set[ randomIndex( set.length ) ] );
	while ( chars.length < length ) {
		chars.push( all[ randomIndex( all.length ) ] );
	}
	// Fisher–Yates, so the guaranteed characters are not always first.
	for ( let i = chars.length - 1; i > 0; i-- ) {
		const j = randomIndex( i + 1 );
		[ chars[ i ], chars[ j ] ] = [ chars[ j ], chars[ i ] ];
	}
	return chars.join( '' );
};
