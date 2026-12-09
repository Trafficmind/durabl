import { DEFAULT_PERIOD } from '../constants/periods';

/**
 * Pure helpers for the Tools → Audit Log tab: the logging modes, the event
 * categories, the time ranges the list is cut by, a record's key and the
 * shape a copied record takes. The export's CSV is built by the server.
 */

export const LOG_MODES = [ 'disabled', 'significant', 'all' ];
export const DEFAULT_LOG_MODE = 'significant';

// How many days a record is kept, the values the server accepts.
export const RETENTION_DAYS = [ 30, 90, 180, 365, 730 ];
export const DEFAULT_RETENTION_DAYS = 30;

// In legend order.
export const CATEGORIES = [
	'authentication',
	'users',
	'updates',
	'firewall',
	'settings',
	'multisite',
	'content',
];

export const ALL_CATEGORIES = 'all';

// The ranges are the page-header periods (`constants/periods`) and, past the
// day the site answers itself, the longer ones the platform's history
// answers; each is measured back from the moment it was chosen.
export const DEFAULT_RANGE = DEFAULT_PERIOD;

const MINUTE_MS = 60 * 1000;
const DAY_MS = 24 * 60 * MINUTE_MS;
const RANGE_MS = {
	'30m': 30 * MINUTE_MS,
	'6h': 6 * 60 * MINUTE_MS,
	'12h': 12 * 60 * MINUTE_MS,
	'24h': 24 * 60 * MINUTE_MS,
	'7d': 7 * DAY_MS,
	'30d': 30 * DAY_MS,
	'90d': 90 * DAY_MS,
	'180d': 180 * DAY_MS,
	'365d': 365 * DAY_MS,
	'730d': 730 * DAY_MS,
};

// The longest search the routes take: what the platform's copy of the log matches.
export const SEARCH_MAX_LENGTH = 200;

// The ranges beyond the page-header periods, with the days each reaches back.
export const HISTORY_RANGES = [
	{ value: '90d', days: 90 },
	{ value: '180d', days: 180 },
	{ value: '365d', days: 365 },
	{ value: '730d', days: 730 },
];

/**
 * The longer ranges a history of `historyDays` can answer.
 *
 * @param {number} historyDays how far back the events route reads (the
 *                             settings route's `history_days`)
 * @return {string[]} range values, shortest first
 */
export const historyRanges = ( historyDays ) =>
	HISTORY_RANGES.filter( ( range ) => range.days <= historyDays ).map(
		( range ) => range.value
	);

/**
 * The window a range covers, as the events route takes it: from that long
 * before `now`, with an open end.
 *
 * @param {string} range a range value (`getPeriodOptions()` or `HISTORY_RANGES`)
 * @param {number} now   the current time, in ms
 * @return {{from: string, to: null}} ISO timestamps
 */
export const rangeWindow = ( range, now ) => {
	const span = RANGE_MS[ range ] ?? RANGE_MS[ DEFAULT_RANGE ];
	return { from: new Date( now - span ).toISOString(), to: null };
};

/**
 * A record as "Copy as JSON" puts it on the clipboard: the stored record
 * itself, hidden parameters left hidden.
 *
 * @param {Object} record an events-route item
 * @return {string} indented JSON
 */
export const recordJson = ( record ) => JSON.stringify( record, null, 2 );

/**
 * A record's key in the list. Sign-ins come from Login Security's history,
 * whose ids run apart from the audit log's own, so the id alone repeats.
 *
 * @param {Object} record an events-route item
 * @return {string} the key
 */
export const recordKey = ( record ) =>
	`${ record.source ?? 'action_log' }-${ record.id }`;

/**
 * What an event acted on. The events route sends no field of its own for it:
 * the server writes an event's title as its label, a colon and the subject
 * ("User logged in: admin"), so the subject is the title past that prefix.
 *
 * @param {{label?: string, title?: string}} event an events-route event
 * @return {string} the subject, or '' when the event names none
 */
export const eventTarget = ( event ) => {
	const label = event?.label ?? '';
	const title = event?.title ?? '';
	const prefix = `${ label }: `;
	return '' !== label && title.startsWith( prefix )
		? title.slice( prefix.length )
		: '';
};

/**
 * The subjects of a record's events, each once, in the events' order.
 *
 * @param {Object} record an events-route item
 * @return {string[]} the subjects; empty when no event names one
 */
export const recordTargets = ( record ) => [
	...new Set( ( record?.events ?? [] ).map( eventTarget ).filter( Boolean ) ),
];

/**
 * Which entry point of WordPress a record's request went through, read off
 * its path, which tells apart more than the events route's `origin` does
 * ({@link recordSource} reads both): the admin's AJAX endpoint is `ajax`
 * whichever screen called it, and
 * a path no entry point claims is the site itself. A sign-in from Login
 * Security's history has no request, and a request with no path (WP-CLI) has
 * no entry point.
 *
 * @param {?{path?: string}} request the item's `request`
 * @return {?string} `admin` | `ajax` | `rest` | `xmlrpc` | `login` | `cron` |
 *                   `site`, or `null` when there is nothing to read
 */
export const requestSource = ( request ) => {
	const path = String( request?.path ?? '' ).toLowerCase();
	if ( '' === path ) {
		return null;
	}
	// Matched by core's file name, so an admin moved by the URL filters is read too.
	if ( path.endsWith( '/admin-ajax.php' ) ) {
		return 'ajax';
	}
	if ( /\/wp-admin(\/|$)/.test( path ) ) {
		return 'admin';
	}
	if ( /\/wp-json(\/|$)/.test( path ) ) {
		return 'rest';
	}
	if ( path.endsWith( '/xmlrpc.php' ) ) {
		return 'xmlrpc';
	}
	if ( path.endsWith( '/wp-login.php' ) ) {
		return 'login';
	}
	if ( path.endsWith( '/wp-cron.php' ) ) {
		return 'cron';
	}
	return 'site';
};

// The events route's `origin` as a `requestSource()` answer.
const ORIGIN_SOURCE = {
	'wp-admin': 'admin',
	rest: 'rest',
	cron: 'cron',
	cli: 'cli',
	xmlrpc: 'xmlrpc',
	site: 'site',
};

/**
 * Which entry point a record came through. The events route's `origin` says
 * it whatever the path (WP-CLI and a REST call by `?rest_route=` both carry
 * `/`); the path only narrows it, to the admin's AJAX endpoint within
 * `wp-admin` and to the sign-in page within `site`. A record written before
 * the route sent `origin` falls back to its path.
 *
 * @param {?{origin?: ?string, request?: ?{path?: string}}} record an item of the events route
 * @return {?string} a `requestSource()` answer, or `cli`
 */
export const recordSource = ( record ) => {
	const origin = ORIGIN_SOURCE[ record?.origin ];
	const path = requestSource( record?.request );
	if ( ! origin ) {
		return path;
	}
	if (
		( 'admin' === origin && 'ajax' === path ) ||
		( 'site' === origin && 'login' === path )
	) {
		return path;
	}
	return origin;
};

/**
 * One CSV cell, quoted when it has to be. A value starting with = + - @, a tab
 * or a carriage return would run as a formula in a spreadsheet, so it gets a
 * leading apostrophe — every CSV the Tools page offers goes through this.
 *
 * @param {*} value the cell's value
 * @return {string} the cell
 */
export const csvCell = ( value ) => {
	const text = String( value ?? '' );
	const safe = /^[=+\-@\t\r]/.test( text ) ? `'${ text }` : text;
	return /[",\r\n]/.test( safe ) ? `"${ safe.replace( /"/g, '""' ) }"` : safe;
};
