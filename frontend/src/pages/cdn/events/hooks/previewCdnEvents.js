import dayjs from 'dayjs';
import { previewPage } from 'lib/premiumPreview';
import { PREVIEW_WP_CONTENT_FILES, PREVIEW_HOSTS } from 'lib/previewConstants';

/**
 * Sample rows for a locked CDN → Events audit log.
 *
 * Only ever rendered behind the upsell overlay; see `lib/premiumPreview`.
 *
 * Note the PascalCase field names — this endpoint is a panel pass-through and
 * is the one surface in the app that doesn't use snake_case. `ActionType` must
 * be one of `ACTION_TYPE_LABELS`' keys or the cell prints its readable form
 * instead of the panel's label.
 *
 * `TimeLog` is derived from `NOW` (below), evaluated once at module-load time
 * — not `dayjs()` at call time inside the builder, and not a frozen calendar
 * literal either. This is injected via `placeholderData`, which can re-invoke
 * the builder on every render while the query has no real data, so a value
 * computed fresh on each call would never settle; a hardcoded past date has
 * the same render-stability property but goes stale on a later install date
 * (see `lib/premiumPreview`'s rules, and `previewCdnControl.js`'s docblock for
 * the fuller rationale).
 *
 * File-bearing events reference `PREVIEW_WP_CONTENT_FILES` (the same tree the
 * CDN Control tab's tracked-files table shows) so a file synced there is the
 * same file whose events show up here — except the two delete events, which
 * deliberately name a file NOT in that tree (it was already removed).
 */
const NOW = dayjs();

const [ FILE_0, , FILE_2, FILE_3, , FILE_5, FILE_6, , , FILE_9 ] =
	PREVIEW_WP_CONTENT_FILES;
const [ , , , CDN_HOST ] = PREVIEW_HOSTS;

// 23 minutes apart, most recent first.
const at = ( index ) => NOW.subtract( index * 23, 'minute' ).toISOString();

const EVENTS = [
	{ action: 'files_upload', path: FILE_0, time: at( 0 ) },
	{ action: 'files_update', path: FILE_2, time: at( 1 ) },
	{
		action: 'storage_refresh',
		path: 'wp-content/uploads/2026/07/',
		time: at( 2 ),
	},
	{ action: 'files_create', path: FILE_3, time: at( 3 ) },
	{
		action: 'files_delete',
		path: 'wp-content/uploads/2026/05/old-logo.png',
		time: at( 4 ),
	},
	{ action: 'sftp_connection', path: '', time: at( 5 ) },
	{ action: 'credentials_update', path: '', time: at( 6 ) },
	{ action: 'storage_update', path: FILE_5, time: at( 7 ) },
	{ action: 'files_upload', path: FILE_6, time: at( 8 ) },
	{ action: 'domain_attach', path: CDN_HOST, time: at( 9 ) },
	{
		action: 'storage_soft_delete',
		path: 'wp-content/uploads/2026/04/',
		time: at( 10 ),
	},
	{ action: 'files_update', path: FILE_9, time: at( 11 ) },
];

// Window of each selectable period, in minutes.
const PERIOD_MINUTES = {
	'30m': 30,
	'6h': 360,
	'12h': 720,
	'24h': 1440,
	'7d': 10080,
	'30d': 43200,
};

/**
 * `getCdnEvents` envelope. The API layer normalises to `{ data, totalCount }`,
 * and the table only renders a pager when `totalCount > 0`, so the full length
 * is reported even for a partial page.
 *
 * @param {Object} params { period, _start, _end, … }
 */
export const buildPreviewCdnEvents = ( params = {} ) => {
	// Like the live log, only the selected window: `NOW` is fixed, so the cut
	// is stable across renders.
	const since = NOW.subtract(
		PERIOD_MINUTES[ params.period ] || 0,
		'minute'
	);
	const inWindow = params.period
		? EVENTS.filter( ( event ) => ! dayjs( event.time ).isBefore( since ) )
		: EVENTS;
	const all = inWindow.map( ( event, index ) => ( {
		ID: index + 1,
		ActionType: event.action,
		FilePath: event.path,
		// Documentation-range address (RFC 5737) rather than a real-looking IP.
		IP: `203.0.113.${ 20 + index }`,
		TimeLog: event.time,
	} ) );

	return previewPage( all, params );
};
