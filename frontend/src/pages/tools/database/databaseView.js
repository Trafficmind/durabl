/**
 * Pure helpers for the Database tab: shares of a total, the largest-tables
 * cut, the schedule's choices and the find-and-replace form's checks.
 */

// The colour each breakdown position takes, in the design's order.
export const SERIES = [ 'blue', 'purple', 'orange', 'teal', 'grey' ];

/**
 * A part's share of a total as a percentage, for a bar width.
 *
 * @param {number} part  bytes
 * @param {number} total bytes
 * @return {number} the share, 0 when either is empty
 */
export const shareOf = ( part, total ) =>
	total > 0 && part > 0 ? ( part / total ) * 100 : 0;

const SIZE_UNITS = [ 'B', 'KB', 'MB', 'GB', 'TB' ];

/**
 * A size as the tab prints it: whole bytes, otherwise one decimal in the
 * largest unit it reaches (the design's 79.7 MB, 368.0 KB, 4.0 MB).
 *
 * @param {number} bytes the size
 * @return {string} the size with its unit
 */
export const formatSize = ( bytes ) => {
	let value = Math.max( 0, Number( bytes ) || 0 );
	let unit = 0;
	while ( value >= 1024 && unit < SIZE_UNITS.length - 1 ) {
		value /= 1024;
		unit++;
	}
	const amount =
		0 === unit ? String( Math.round( value ) ) : value.toFixed( 1 );
	return `${ amount } ${ SIZE_UNITS[ unit ] }`;
};

/**
 * Every table, largest first, each with its `total`.
 *
 * @param {Array<Object>} tables `{ name, data, index, … }`
 * @return {Array<Object>} the tables with their `total`
 */
export const largestTables = ( tables ) =>
	tables
		.map( ( table ) => ( { ...table, total: table.data + table.index } ) )
		.sort( ( a, b ) => b.total - a.total );

export const FREQUENCIES = [ 'daily', 'weekly', 'monthly' ];
export const KEEP_COUNTS = [ 3, 5, 10, 20 ];
export const HOURS = Array.from( { length: 24 }, ( _, hour ) => hour );
export const MONTH_DAYS = Array.from( { length: 28 }, ( _, i ) => i + 1 );

/**
 * The day a frequency takes when it is chosen: weekly runs on a weekday
 * (0 = Sunday), monthly on a day of the month, daily on none.
 *
 * @param {string} frequency one of FREQUENCIES
 * @param {number} day       the day chosen so far
 * @return {?number} a day valid for that frequency
 */
export const dayFor = ( frequency, day ) => {
	if ( 'weekly' === frequency ) {
		return day >= 0 && day <= 6 ? day : 0;
	}
	if ( 'monthly' === frequency ) {
		return day >= 1 && day <= 28 ? day : 1;
	}
	return null;
};

export const BATCH_MIN = 100;
export const BATCH_MAX = 100000;

/**
 * Whether a rows-per-batch entry is a whole number in range.
 *
 * @param {string} value what was typed
 * @return {boolean} whether the replace may use it
 */
export const isBatchValid = ( value ) => {
	if ( ! /^\d+$/.test( String( value ).trim() ) ) {
		return false;
	}
	const batch = Number( value );
	return batch >= BATCH_MIN && batch <= BATCH_MAX;
};
