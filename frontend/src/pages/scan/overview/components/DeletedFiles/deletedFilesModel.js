const DAY_MS = 24 * 60 * 60 * 1000;

/**
 * A backend timestamp ("Y-m-d H:i:s", UTC) as a Date; an Invalid Date for anything else.
 *
 * @param {string} value
 * @return {Date} The instant.
 */
const parseUtc = ( value ) =>
	new Date(
		String( value ?? '' )
			.trim()
			.replace( ' ', 'T' ) + 'Z'
	);

/**
 * Whole days a copy can still be restored for, counting a started day: a copy that expires
 * in an hour has one day left, one that has expired none.
 *
 * @param {string} expiresAt The copy's `expires_at`.
 * @param {Date}   [now]     The instant to measure from.
 * @return {number} Days left, never negative.
 */
export const daysLeft = ( expiresAt, now = new Date() ) => {
	const at = parseUtc( expiresAt );

	if ( Number.isNaN( at.getTime() ) ) {
		return 0;
	}

	return Math.max(
		0,
		Math.ceil( ( at.getTime() - now.getTime() ) / DAY_MS )
	);
};

/**
 * Where the browser goes when the server needs filesystem credentials for a restore, or
 * null when the restore was done (or refused, which throws instead).
 *
 * @param {?Object} result The restore route's answer.
 * @return {?string} The credentials prompt's address.
 */
export const restoreRedirect = ( result ) =>
	result?.needs_credentials && result?.redirect ? result.redirect : null;

/**
 * The "X–Y of Z" range one page of the list covers, and whether a page lies before or after
 * it. A page past the end (copies restored or expired meanwhile) reads as an empty range, which
 * is what tells the list to step back.
 *
 * @param {number} page    1-based page.
 * @param {number} perPage Rows per page.
 * @param {number} total   Copies over every page.
 * @param {number} shown   Rows the page holds.
 * @return {{rangeStart: number, rangeEnd: number, canGoPrev: boolean, canGoNext: boolean}} The range and the arrows.
 */
export const pageRange = ( page, perPage, total, shown ) => ( {
	rangeStart: shown === 0 ? 0 : ( page - 1 ) * perPage + 1,
	rangeEnd: ( page - 1 ) * perPage + shown,
	canGoPrev: page > 1,
	canGoNext: page * perPage < total,
} );
