/**
 * Pure helpers for the Site Information tab: the formats its cards share and
 * the plain-text report Copy report writes.
 */

import { EM_DASH, formatDateTimeStamp } from 'lib/dates';
import { __, getLocale, sprintf } from 'lib/i18n';

// "Nov 10, 06:40": a WP-Cron run, in UTC as the column header says.
const CRON_RUN = {
	month: 'short',
	day: 'numeric',
	hour: '2-digit',
	minute: '2-digit',
	hourCycle: 'h23',
	timeZone: 'UTC',
};

/**
 * A moment in UTC, labelled so ("Nov 10, 2026, 06:38:25 UTC"): every time on
 * the tab and in its report reads in UTC, as the scheduled tasks and the time
 * check do, so the report means the same wherever it is read.
 *
 * @param {?string} value             an ISO timestamp
 * @param {Object}  [options]
 * @param {boolean} [options.seconds] false: to the minute
 * @return {string} the text, or an em dash for no time
 */
export const utcStamp = ( value, { seconds = true } = {} ) =>
	value
		? sprintf(
				/* translators: %s: a date and time. */
				__( '%s UTC' ),
				formatDateTimeStamp( value, { seconds, timeZone: 'UTC' } )
		  )
		: EM_DASH;

const SIZE_UNITS = [ 'KB', 'MB', 'GB', 'TB' ];

/**
 * A table's size as the board's table prints it: one decimal ("16.0 KB",
 * "3.3 MB"), bytes below a kilobyte whole.
 *
 * @param {number} bytes the size
 * @return {string} the text
 */
export const tableSize = ( bytes ) => {
	let value = Number( bytes ) || 0;
	if ( value < 1024 ) {
		return `${ value } B`;
	}
	let unit = -1;
	while ( value >= 1024 && unit < SIZE_UNITS.length - 1 ) {
		value /= 1024;
		unit++;
	}
	return `${ value.toFixed( 1 ) } ${ SIZE_UNITS[ unit ] }`;
};

/**
 * When a scheduled event runs next, in UTC to the minute.
 *
 * @param {string} value an ISO timestamp
 * @return {string} the text, or an em dash for no time
 */
export const cronRunText = ( value ) => {
	const date = value ? new Date( value ) : null;
	return date && ! Number.isNaN( date.getTime() )
		? new Intl.DateTimeFormat( getLocale(), CRON_RUN ).format( date )
		: EM_DASH;
};

// A size wp-config.php writes in PHP's shorthand ("40M"), as the board prints it.
const SHORTHAND = /^(\d+)\s*([KMG])$/i;
const SHORTHAND_UNIT = { K: 'KB', M: 'MB', G: 'GB' };

/**
 * A wp-config.php constant's value as the WordPress card lists it. A boolean
 * reads by the constant's meaning: a `switch` On/Off, a `flag` Yes/No, and
 * `revisions` (WP_POST_REVISIONS) Unlimited for `true`; a `switch` or `flag`
 * written as 0 or 1 reads as a boolean.
 *
 * @param {{value: *, state: string, kind?: string}} item  the constant
 * @param {Object}                                   words the translated
 *                                                         `yesNo`, `onOff` (keyed `true`/`false`), `notSet`, `byDefault` and
 *                                                         `unlimited`
 * @return {string} the text
 */
export const wpConfigValue = ( item, words ) => {
	if ( 'not_set' === item.state ) {
		return words.notSet;
	}
	if ( 'default' === item.state ) {
		return words.byDefault;
	}
	// A boolean constant written as 0 or 1 reads like `false` or `true`.
	const value =
		( 'switch' === item.kind || 'flag' === item.kind ) &&
		( 0 === item.value || 1 === item.value )
			? Boolean( item.value )
			: item.value;
	if ( 'boolean' === typeof value ) {
		if ( 'revisions' === item.kind ) {
			return value ? words.unlimited : words.yesNo.false;
		}
		return ( 'switch' === item.kind ? words.onOff : words.yesNo )[ value ];
	}
	const text = String( value ?? '' );
	const shorthand = SHORTHAND.exec( text );
	// A list (WP_ACCESSIBLE_HOSTS) gets a space after each comma, where it can wrap.
	return shorthand
		? `${ shorthand[ 1 ] } ${
				SHORTHAND_UNIT[ shorthand[ 2 ].toUpperCase() ]
		  }`
		: text.replace( /,(?=\S)/g, ', ' );
};

// What the masked report puts in place of an address (`SiteInformation::MASK`).
const MASK = '***';

const IP_PATTERN =
	/\b\d{1,3}(?:\.\d{1,3}){3}\b|\b[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}\b/gi;

/**
 * The connectivity check as the report sends it, masked as the route masks it
 * with `masked=true` (`ConnectionTest::masked()`): every address becomes
 * `***`, those in a loopback error included. Done here so Copy report does not
 * run the check's requests a second time.
 *
 * @param {?Object} result `POST /tools/connectivity-check`
 * @return {?Object} the same answer without addresses
 */
export const maskConnectivity = ( result ) => {
	if ( ! result ) {
		return result;
	}
	const masked = { ...result };
	[ 'site_ipv4', 'site_ipv6' ].forEach( ( key ) => {
		if ( Array.isArray( result[ key ] ) ) {
			masked[ key ] = result[ key ].map( () => MASK );
		}
	} );
	if ( result.server_ips ) {
		masked.server_ips = Object.fromEntries(
			Object.entries( result.server_ips ).map( ( [ version, ip ] ) => [
				version,
				null === ip ? null : MASK,
			] )
		);
	}
	[ 'loopback', 'loopback_ipv6' ].forEach( ( key ) => {
		if ( result[ key ]?.error ) {
			masked[ key ] = {
				...result[ key ],
				error: String( result[ key ].error ).replace(
					IP_PATTERN,
					MASK
				),
			};
		}
	} );
	return masked;
};

/**
 * The time check as the report sends it. Its error is the HTTP error of the
 * request to the platform, which names the proxy when one is set: the proxy's
 * host and every address become `***`, as `masked=true` hides `WP_PROXY_HOST`.
 *
 * @param {?Object} result    `POST /tools/time-check`
 * @param {?string} proxyHost the `WP_PROXY_HOST` value, when set
 * @return {?Object} the same answer without addresses
 */
export const maskTimeCheck = ( result, proxyHost ) => {
	if ( ! result?.error ) {
		return result;
	}
	let error = String( result.error );
	if ( proxyHost ) {
		error = error.split( String( proxyHost ) ).join( MASK );
	}
	return { ...result, error: error.replace( IP_PATTERN, MASK ) };
};

/**
 * The report as plain text: a heading line, then each section's title and its
 * rows as `label: value (note)`.
 *
 * @param {string}        heading  the first line (when it was collected)
 * @param {Array<Object>} sections `{ title, rows: [{ label, text, note? }] }`
 * @return {string} the report
 */
export const reportText = ( heading, sections ) =>
	[
		heading,
		...sections.map( ( section ) =>
			[
				'',
				`## ${ section.title }`,
				...section.rows.map(
					( row ) =>
						`${ row.label }: ${ row.text }${
							row.note ? ` (${ row.note })` : ''
						}`
				),
			].join( '\n' )
		),
	].join( '\n' );
