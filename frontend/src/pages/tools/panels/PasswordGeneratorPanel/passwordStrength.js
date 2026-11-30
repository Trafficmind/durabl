/**
 * How well a password would stand up to an attack, worked out in the browser:
 * nothing typed into the Password Generator panel leaves it.
 *
 * The estimate is a simple entropy model — the characters' alphabet to the
 * power of the length — with the parts an attacker tries first (dictionary
 * words, years, the scanner's common passwords) costing only what guessing
 * them costs. The guess rate is an offline attack on WordPress's slow password
 * hashes.
 */

// Offline guesses a second against a slow password hash (phpass / bcrypt).
const GUESSES_PER_SECOND = 1e5;

// What one dictionary word costs to guess: a ~50,000-word list, plus one bit
// for its capitalisation.
const WORD_BITS = Math.log2( 50000 ) + 1;

// What a year costs: two centuries of them.
const YEAR_BITS = Math.log2( 200 );

// The scanner's common passwords (`WeakPasswordRules::COMMON_PASSWORDS`), and
// the words an attacker pairs with a year or a symbol.
const COMMON_PASSWORDS = [
	'123456',
	'password',
	'12345678',
	'123456789',
	'12345',
	'1234',
	'1234567',
	'1234567890',
	'111111',
	'000000',
	'qwerty',
	'abc123',
	'password1',
	'admin',
	'admin123',
	'letmein',
	'welcome',
	'monkey',
	'dragon',
	'master',
	'pass',
	'pass123',
	'iloveyou',
	'login',
	'sunshine',
	'princess',
	'football',
	'shadow',
	'superman',
	'michael',
	'baseball',
	'trustno1',
	'qwerty123',
	'password123',
	'passw0rd',
	'p@ssword',
	'p@$$w0rd',
	'changeme',
	'secret',
	'test',
];

const WORDS = [
	...COMMON_PASSWORDS.filter( ( word ) => /^[a-z]{3,}$/.test( word ) ),
	'spring',
	'summer',
	'autumn',
	'winter',
	'january',
	'february',
	'march',
	'april',
	'june',
	'july',
	'august',
	'september',
	'october',
	'november',
	'december',
	'monday',
	'tuesday',
	'wednesday',
	'thursday',
	'friday',
	'saturday',
	'sunday',
	'hello',
	'love',
	'user',
	'root',
	'guest',
	'wordpress',
	'company',
	'family',
	'flower',
	'freedom',
	'computer',
	'internet',
]
	// Longest first, so "password" is found before "pass".
	.sort( ( a, b ) => b.length - a.length );

const YEAR = /(19|20)\d\d/g;

// Character classes and how many characters each adds to the alphabet.
const CLASSES = [
	{ test: /[a-z]/, size: 26 },
	{ test: /[A-Z]/, size: 26 },
	{ test: /\d/, size: 10 },
	{ test: /[^A-Za-z\d]/, size: 33 },
];

// The levels, weakest first, with the crack time each reaches up to.
export const LEVELS = [
	{ key: 'very_weak', below: 60 * 60 },
	{ key: 'weak', below: 30 * 24 * 60 * 60 },
	{ key: 'fair', below: 100 * 365 * 24 * 60 * 60 },
	{ key: 'strong', below: Infinity },
];

/**
 * The dictionary words in a password, longest first, each counted once and
 * never inside another match.
 *
 * @param {string} folded the password, lower-cased
 * @return {string[]} the words found
 */
const wordsIn = ( folded ) => {
	let rest = folded;
	const found = [];
	WORDS.forEach( ( word ) => {
		if ( rest.includes( word ) ) {
			found.push( word );
			rest = rest.split( word ).join( '\u0000' );
		}
	} );
	return found;
};

/**
 * @param {string} password what the operator typed
 * @return {{ length: number, level: ?string, seconds: ?number }} the length in
 *    characters, the level (null for an empty password) and the estimated
 *    seconds an offline attack needs, on average
 */
export const passwordStrength = ( password = '' ) => {
	const length = [ ...password ].length;

	if ( length === 0 ) {
		return { length, level: null, seconds: null };
	}

	const folded = password.toLowerCase();

	if ( COMMON_PASSWORDS.includes( folded ) ) {
		return { length, level: LEVELS[ 0 ].key, seconds: 0 };
	}

	const words = wordsIn( folded );
	const years = folded.match( YEAR ) ?? [];

	const alphabet = CLASSES.reduce(
		( sum, { test, size } ) => sum + ( test.test( password ) ? size : 0 ),
		0
	);
	const perCharacter = Math.log2( alphabet );

	let bits = length * perCharacter;
	words.forEach( ( word ) => {
		bits += WORD_BITS - word.length * perCharacter;
	} );
	years.forEach( () => {
		bits += YEAR_BITS - 4 * perCharacter;
	} );
	bits = Math.max( 0, bits );

	// On average the right guess comes halfway through.
	const seconds = 2 ** bits / 2 / GUESSES_PER_SECOND;
	// Past ~1,024 bits the time overflows to Infinity, which no level is below.
	const level = (
		LEVELS.find( ( { below } ) => seconds < below ) ??
		LEVELS[ LEVELS.length - 1 ]
	).key;

	return { length, level, seconds };
};

/**
 * The crack time in the largest whole unit it reaches, for the sentence under
 * the meter: `{ unit, count }`, or `{ unit: 'instant' }` below a second and
 * `{ unit: 'centuries' }` from a hundred years on.
 *
 * @param {number} seconds `passwordStrength().seconds`
 * @return {{unit: string, count?: number}} the unit and how many of it
 */
export const crackTime = ( seconds ) => {
	const units = [
		[ 'years', 365 * 24 * 60 * 60 ],
		[ 'months', 30 * 24 * 60 * 60 ],
		[ 'days', 24 * 60 * 60 ],
		[ 'hours', 60 * 60 ],
		[ 'minutes', 60 ],
		[ 'seconds', 1 ],
	];
	if ( seconds < 1 ) {
		return { unit: 'instant' };
	}
	if ( seconds >= 100 * units[ 0 ][ 1 ] ) {
		return { unit: 'centuries' };
	}
	const [ unit, size ] = units.find( ( [ , s ] ) => seconds >= s );
	return { unit, count: Math.round( seconds / size ) };
};
