// The history lists one row per URL from `/performance/grouped`, and a URL's
// run history its runs from `/performance/list`: the panel groups, filters,
// sorts and pages both, so each read is one page of what the table shows.

// A URL's run count: one run of it, for the server's `totalCount`.
export const runCountParams = ( url ) => ( { url, _start: 0, _end: 1 } );

// Two successful runs of a URL, for the server's `totalCount`: Compare runs
// needs two of them, whatever the run history's filters show.
export const comparableCountParams = ( url ) => ( {
	url,
	status: 'success',
	_start: 0,
	_end: 2,
} );

const startedAt = ( run ) => Date.parse( run.created_time ) || 0;

// A run's details open only where there is a report to show.
export const opensReport = ( run ) =>
	run.status === 'success' && run.has_report === true;

// Newest first, by start time and then by id, so two runs started in the same
// second keep one order on every read.
export const newestFirst = ( a, b ) =>
	startedAt( b ) - startedAt( a ) || b.id - a.id;

// The direction a column sorts in on its first click: the newest run, the
// best score and the most runs first, the labels A to Z.
const FIRST_DIRECTION = {
	created_time: 'desc',
	score: 'desc',
	history: 'desc',
};

export const DEFAULT_SORT = { by: 'created_time', dir: 'desc' };

/**
 * The sort after a click on a column's header: the other direction on the
 * sorted column, the column's own first direction on another one.
 *
 * @param {{by: string, dir: string}} sort the current sort
 * @param {string}                    key  the clicked column
 * @return {{by: string, dir: string}} the next sort
 */
export const nextSort = ( sort, key ) => {
	if ( sort.by === key ) {
		return { by: key, dir: sort.dir === 'asc' ? 'desc' : 'asc' };
	}
	return { by: key, dir: FIRST_DIRECTION[ key ] ?? 'asc' };
};

// The panel's sort key of a column: the History column orders by run count.
const SORT_KEYS = { history: 'runs_count' };

const sortParams = ( sort ) => ( {
	_sort: SORT_KEYS[ sort.by ] ?? sort.by,
	_order: sort.dir,
} );

const pageParams = ( page, perPage ) => ( {
	_start: page * perPage,
	_end: ( page + 1 ) * perPage,
} );

/**
 * The history's read: one page of URLs in the table's sort. The panel puts a
 * URL whose newest run has no score last in either direction, and URLs of one
 * value newest first.
 *
 * @param {Object} view
 * @param {Object} view.sort    `{ by, dir }`
 * @param {number} view.page    the page, from 0
 * @param {number} view.perPage URLs a page
 * @return {Object} the `/performance/grouped` query
 */
export const groupedParams = ( { sort, page, perPage } ) => ( {
	...pageParams( page, perPage ),
	...sortParams( sort ),
} );

const DAY_MS = 24 * 60 * 60 * 1000;
const HOUR_MS = 60 * 60 * 1000;

// The run history's periods, in days; `all` keeps every run.
export const PERIOD_DAYS = { '7d': 7, '30d': 30, '90d': 90, all: null };

export const ALL_STATUSES = 'all';

/**
 * The start of a period as the panel's `since`: an RFC 3339 instant, rounded
 * down to the hour so the read keeps one query key within the hour.
 *
 * @param {string} period a `PERIOD_DAYS` key
 * @param {number} now    the current time, in ms
 * @return {?string} the instant, or null for every run
 */
export const sinceOf = ( period, now ) => {
	const days = PERIOD_DAYS[ period ] ?? null;
	if ( null === days ) {
		return null;
	}
	const start = Math.floor( ( now - days * DAY_MS ) / HOUR_MS ) * HOUR_MS;
	return new Date( start ).toISOString().replace( /\.\d{3}Z$/, 'Z' );
};

/**
 * A URL's run history read: one page of its runs within the period, with the
 * status, in the drawer's sort.
 *
 * @param {Object} drawer `useHistoryView()`'s drawer
 * @param {number} now    the current time, in ms
 * @return {Object} the `/performance/list` query
 */
export const runHistoryParams = ( drawer, now ) => {
	const since = sinceOf( drawer.period, now );
	return {
		url: drawer.url,
		...( ALL_STATUSES === drawer.status ? {} : { status: drawer.status } ),
		...( null === since ? {} : { since } ),
		...sortParams( drawer.sort ),
		...pageParams( drawer.page, drawer.perPage ),
	};
};
