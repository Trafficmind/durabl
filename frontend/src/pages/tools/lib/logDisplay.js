const BYTE_UNITS = [ 'B', 'kB', 'MB', 'GB', 'TB' ];

/**
 * A request's or response's size in decimal units, as the Live Traffic design
 * prints it: "0 B", "1.70 kB", "12.4 MB". Not `lib/format`'s `formatBytes`,
 * which counts in binary units ("1.66 KB").
 *
 * @param {number} bytes the count
 * @return {string} the formatted size
 */
export const formatTransferSize = ( bytes ) => {
	if ( ! Number.isFinite( bytes ) || bytes <= 0 ) {
		return '0 B';
	}
	let value = bytes;
	let unit = 0;
	while ( value >= 1000 && unit < BYTE_UNITS.length - 1 ) {
		value /= 1000;
		unit++;
	}
	if ( 0 === unit ) {
		return `${ value } B`;
	}
	const fixed = value < 10 ? value.toFixed( 2 ) : value.toFixed( 1 );
	return `${ fixed } ${ BYTE_UNITS[ unit ] }`;
};

// An IPv4 address or the start of one ("203.0.113", "203.0.113.4"), optionally
// with a prefix length ("203.0.113.0/24"). At least one dot, so a bare number
// stays a path search ("/2026/10/" is typed as "2026" as often as not).
const IPV4_FRAGMENT = /^\d{1,3}(\.\d{0,3}){1,3}(\/\d{0,2})?$/;

// An IPv6 address or a part of one: hex groups and at least one colon. No path
// holds a colon, so this never takes a URL search.
const IPV6_FRAGMENT = /^[0-9a-f]*:[0-9a-f:.]*(\/\d{0,3})?$/i;

/**
 * The request-log filter the toolbar's search box stands for. The log has no
 * free-text search: the box filters by `ip` when the text reads as an IP
 * address or part of one, and by `url` (path or URI) otherwise. Both filters
 * match a substring on the server. A prefix length is dropped, because the
 * `ip` filter compares text and no stored address carries one.
 *
 * @param {string} text what the search box holds
 * @return {?{key: string, value: string}} the filter, or `null` for an empty box
 */
export const searchFilter = ( text ) => {
	const value = String( text ?? '' ).trim();
	if ( '' === value ) {
		return null;
	}
	if ( IPV4_FRAGMENT.test( value ) || IPV6_FRAGMENT.test( value ) ) {
		return { key: 'ip', value: value.replace( /\/\d*$/, '' ) };
	}
	return { key: 'url', value };
};

/**
 * Which rows of a fresh read arrived after the previous one. Log ids only grow,
 * so a row is new when its id is above the highest id the view already showed;
 * an older row that a newer one pushed onto this page is not.
 *
 * @param {Array}   rows        the read's rows
 * @param {?number} previousMax the highest id shown so far, `null` on a first read
 * @return {{ids: Set<string>, max: ?number}} the new rows' ids and the highest id now shown
 */
export const freshRowIds = ( rows, previousMax ) => {
	const ids = new Set();
	let max = previousMax;
	for ( const row of rows ) {
		const id = Number( row?.id );
		if ( ! Number.isFinite( id ) ) {
			continue;
		}
		if ( null !== previousMax && id > previousMax ) {
			ids.add( String( row.id ) );
		}
		if ( null === max || id > max ) {
			max = id;
		}
	}
	return { ids, max };
};
