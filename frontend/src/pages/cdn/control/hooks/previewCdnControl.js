import dayjs from 'dayjs';

/**
 * Sample payloads for a locked CDN → Control tab: the enable/replace-links
 * toggles, the CDN host, the custom CDN domain, the sync counters, the
 * tracked-files table, the SFTP credentials card and the data-center list.
 *
 * Only ever rendered behind the upsell overlay; see `lib/premiumPreview`.
 *
 * Every value is computed once at module-load time — not `dayjs()` at call
 * time inside a builder. These are injected via `placeholderData`, which can
 * re-invoke the builder on every render while the query has no real data, so a
 * value computed fresh on each call would never settle (see
 * `lib/premiumPreview`'s rules). The dates the tab prints are the design's
 * literal ones; the auto-sync schedule, which it does not print, stays offset
 * off `NOW`.
 */
const NOW = dayjs();

// The storage's own delivery host. A provisioned storage is served from a
// system host of this shape, with no domain connected.
const PREVIEW_HOST = 'sabcdefghijklmn2.cdn.access.cloud';

const SYNCED = 4_380;
const PENDING = 18;
const MODIFIED = 27;
const FAILED = 0;
const DELETED = 9;
const TOTAL_FILES = 4_400;
const TOTAL_BYTES = Math.round( 104.22 * 1024 * 1024 );

const SOURCE_COUNTS = [
	[ 'plugin', 3_212 ],
	[ 'core', 1_789 ],
	[ 'theme', 988 ],
	[ 'uploads', 122 ],
];

const FILE_TOTAL = 52;
const FILE_SIZE = 883 * 1024 * 1024;
const FILE_SYNCED_AT = [
	'2026-10-05T09:14:32',
	'2026-10-06T16:42:08',
	'2026-10-07T11:27:54',
	'2026-10-08T18:05:19',
	'2026-10-09T07:36:45',
].map( ( local ) => dayjs( local ).toISOString() );

/**
 * `getCdnSettings` envelope — delivery on and link replacement off, as the
 * design draws the two switches. `host` is set so the tab reads as holding a
 * provisioned storage.
 */
export const buildPreviewCdnSettings = () => ( {
	data: { enabled: true, replace_links: false, host: PREVIEW_HOST },
} );

/**
 * `getCdnSyncStatus` (files summary) envelope — the KPI counters plus the
 * auto-sync schedule badge. `next_run`/`next_retransfer` are Unix *seconds*.
 */
export const buildPreviewCdnSyncStatus = () => ( {
	data: {
		// 'idle', never 'running': a 'running' state would start the 3s
		// refetch poll against a query that can only ever 402.
		state: 'idle',
		total_files: TOTAL_FILES,
		pending: PENDING,
		synced: SYNCED,
		modified: MODIFIED,
		failed: FAILED,
		deleted: DELETED,
		total_bytes: TOTAL_BYTES,
		auto_sync: {
			enabled: true,
			next_run: NOW.add( 30, 'minute' ).unix(),
			next_retransfer: NOW.add( 7, 'day' ).unix(),
		},
	},
} );

/**
 * `getCdnRefreshStatus` / `getCdnScanStatus` envelope. Both progress blocks
 * render nothing at all when idle, which is the right resting state for a
 * locked tab — a fabricated in-progress transfer would be actively misleading.
 */
export const buildPreviewCdnIdleProgress = () => ( {
	data: { state: 'idle' },
} );

/**
 * `getCdnFiles` envelope — the tracked-files table plus the per-source tab
 * counts. Honours the caller's `page`/`perPage` so the pager behaves.
 *
 * @param {Object} params { page, perPage, … }
 */
export const buildPreviewCdnFiles = ( params = {} ) => {
	const perPage = Number( params.perPage ) || 10;
	const page = Number( params.page ) || 1;

	return {
		data: {
			items: FILE_SYNCED_AT.map( ( syncedAt, index ) => ( {
				id: index + 1,
				rel_path: 'wp-includes/blocks/accordion/style-rtl.css',
				source: 'core',
				file_size: FILE_SIZE,
				sync_status: 'synced',
				last_synced_at: syncedAt,
			} ) ),
			total: FILE_TOTAL,
			page,
			per_page: perPage,
			by_source: SOURCE_COUNTS.map( ( [ source, files ] ) => ( {
				source,
				files,
				bytes: files * 42_800,
			} ) ),
		},
	};
};

/**
 * `getCdnStorage` envelope — SFTP credentials + per-data-center sync state.
 *
 * The password is a masked placeholder rather than an invented secret: the
 * card reads as provisioned without putting a credential-shaped string on
 * screen that someone might try to use. The SFTP address is a documentation
 * address (RFC 5737) and the user name an invented one, never a real server's
 * or account's: this file ships in the release and in the public sources.`synced_dc[].name` must be a
 * `DATA_CENTER_LABELS` key or carry its own `label` (the preview's rows only),
 * else the row labels itself "Unknown", and `status` is
 * compared strictly against `true`/`false`.
 */
export const buildPreviewCdnStorage = () => ( {
	data: {
		host: PREVIEW_HOST,
		bytes_total: TOTAL_BYTES,
		custom_host_domain: 'durabl.net',
		custom_host: null,
		cdn_user: {
			sftp_host: '203.0.113.25',
			sftp_port: 8222,
			username: 'A1B2C3D4E5',
			password: '••••••••••••',
		},
		synced_dc: [
			[ 'pdns-de-ber', 'Berlin, Germany', true, '2026-07-08T14:32:21' ],
			[ 'pdns-fr-par', 'Paris, France', true, '2026-07-10T11:09:12' ],
			[ 'pdns-pl-war', 'Warsaw, Poland', true, '2026-07-10T11:09:12' ],
			[ 'pdns-us-va', 'Virginia, US', false, '2026-07-10T11:09:12' ],
		].map( ( [ name, label, status, refreshedAt ] ) => ( {
			name,
			label,
			status,
			refreshed_at: dayjs( refreshedAt ).toISOString(),
		} ) ),
	},
} );
