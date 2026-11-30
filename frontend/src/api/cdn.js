import { http } from './http';

const R = '/cdn';

// ── Control: settings ─────────────────────────────────────────────────────────
// These two toggles persist to WP options on the backend (CdnSettingsService).
// GET answers `{ enabled, replace_links, host, storage_released, copy_of_site }`:
// `host` is the storage's own delivery host ('' until a storage is provisioned);
// `storage_released` is true when a storage was created and deleted since (no
// local descriptor, while the file table still names it); `copy_of_site` is true
// where this site may be a copy of the connected site, which shares the
// original's storage and removes nothing from it. The storage belongs to the
// installation, so no connected domain is involved. Switching delivery off keeps
// the storage; only DELETE /storage releases it.

export const getCdnSettings = () =>
	http.get( `${ R }/settings` ).then( ( data ) => ( { data } ) );

export const setCdnEnabled = ( { enabled } = {} ) =>
	http
		.put( `${ R }/settings/enabled`, { enabled: !! enabled } )
		.then( ( data ) => ( { data, status: 200 } ) );

export const setCdnLinkReplacement = ( { enabled } = {} ) =>
	http
		.put( `${ R }/settings/link-replacement`, {
			enabled: !! enabled,
		} )
		.then( ( data ) => ( { data, status: 200 } ) );

// ── Settings tab: full configuration blob ──────────────────────────────────────
// Auto-sync cadence, file-type / folder scope, and the "replace links in admin"
// toggle. Persisted as one option (CdnSettingsService); PUT replaces the whole
// config (the tab always sends the full form) and the backend normalises/clamps
// it. Wire shape is snake_case; the business hook maps it to/from the form.

export const getCdnConfig = () =>
	http.get( `${ R }/config` ).then( ( data ) => ( { data } ) );

export const saveCdnConfig = ( config = {} ) =>
	http
		.put( `${ R }/config`, config )
		.then( ( data ) => ( { data, status: 200 } ) );

// ── Control: file state + sync actions (TM-1937, real) ─────────────────────────

export const getCdnFiles = ( {
	page = 1,
	perPage = 25,
	status = '',
	source = '',
	type = '',
	search = '',
	orderBy = '',
	order = 'asc',
} = {} ) =>
	http
		.get( `${ R }/files`, {
			page,
			per_page: perPage,
			...( status ? { status } : {} ),
			...( source ? { source } : {} ),
			...( type ? { type } : {} ),
			...( search ? { search } : {} ),
			...( orderBy ? { order_by: orderBy, order } : {} ),
		} )
		.then( ( data ) => ( { data } ) );

export const getCdnSyncStatus = () =>
	http.get( `${ R }/files/summary` ).then( ( data ) => ( { data } ) );

// Kicks off the background scan (walk + hash); returns the initial status (202).
export const startCdnScan = () =>
	http
		.post( `${ R }/files/scan` )
		.then( ( data ) => ( { data, status: 202 } ) );

// Poll this while a scan runs — background scan progress
// ({ state, phase, found, hashed, ... }).
export const getCdnScanStatus = () =>
	http.get( `${ R }/files/scan-status` ).then( ( data ) => ( { data } ) );

// Kicks off the background SFTP sync; returns the initial status (202).
export const startCdnRefresh = () =>
	http
		.post( `${ R }/files/refresh` )
		.then( ( data ) => ( { data, status: 202 } ) );

// Poll this while a refresh runs — background push progress
// ({ state, phase, uploaded, deleted, failed, ... }).
export const getCdnRefreshStatus = () =>
	http.get( `${ R }/files/sync-status` ).then( ( data ) => ( { data } ) );

// ── Statistics ────────────────────────────────────────────────────────────────
// Remote platform pass-through: GET /cdn/statistics?period=… → the panel's
// statistics for this installation's storage. Returns 502 on upstream failure.
// The panel payload is forwarded verbatim; the Statistics tab projects the
// fields it needs.

export const getCdnStatistics = ( { period } = {} ) =>
	http
		.get( `${ R }/statistics`, { period } )
		.then( ( data ) => ( { data } ) );

// ── Events (audit log) ──────────────────────────────────────────────────────
// Remote platform pass-through. `useCdnEventsQuery` calls this with the
// active filters, the page's `period` window and react-admin-style pagination
// (`_start`/`_end`); these are forwarded so the request mirrors the platform's own `cdn/events/logs`
// call. The `storage_id` is not sent from here — the backend scopes the log
// to this site's own storage. Returns `{ data, totalCount }`.

export const getCdnEvents = ( {
	action_type: actionType,
	filename: fileName,
	period,
	_start = 0,
	_end = 15,
	_sort: sort = '',
	_order: order = '',
} = {} ) =>
	http
		.get( `${ R }/events/logs`, {
			...( actionType ? { action_type: actionType } : {} ),
			...( fileName ? { filename: fileName } : {} ),
			...( period ? { period } : {} ),
			_start,
			_end,
			...( sort ? { _sort: sort } : {} ),
			...( order ? { _order: order } : {} ),
		} )
		.then( ( res ) => ( {
			data: res?.data ?? [],
			totalCount: res?.totalCount ?? 0,
		} ) );

// ── Storage descriptor + SFTP credentials (Control tab) ─────────────────────
// Remote platform pass-through. One GET returns this installation's storage
// descriptor, incl. `cdn_user` (the SFTP login, with `has_password` in place of
// the password), `synced_dc` (per-data-center sync status) and `host` (the
// delivery host); the Control-tab blocks read from it. The credential mutations
// regenerate `cdn_user`. Until a storage is provisioned the GET answers `null`
// and the mutations degrade to 409/502.

export const getCdnStorage = () =>
	http.get( `${ R }/storage` ).then( ( data ) => ( { data } ) );

export const generateCdnCredentials = () =>
	http
		.post( `${ R }/credentials` )
		.then( ( data ) => ( { data, status: 201 } ) );

export const refreshCdnCredentials = ( { username } = {} ) =>
	http
		.put( `${ R }/credentials/refresh`, { username } )
		.then( ( data ) => ( { data, status: 200 } ) );

// The SFTP password, asked for only when the operator shows or copies it: the
// storage read and the credential mutations answer `has_password` instead, so the
// polled read never carries the secret. Answers `{ password }`.
export const getCdnSftpPassword = () =>
	http.get( `${ R }/credentials/password` );

// ── Custom host of the storage (Control tab) ─────────────────────────────────
// Remote platform pass-through. PUT registers a host the customer points at the
// storage with a CNAME record, POST /verify checks that record now (and retries a
// failed certificate issuance), DELETE removes the host. PUT and POST answer the
// `custom_host` resource (`host`, `label`, `cname_target`, `status`, `error_code`,
// `error`, `checked_at`, `expires_at`); `GET /cdn/storage` carries the same object
// as `custom_host` (null when none) plus `custom_host_domain`, the site domain the
// panel puts the PUT's `label` in front of.

export const setCdnCustomHost = ( { label } = {} ) =>
	http
		.put( `${ R }/storage/custom-host`, { label } )
		.then( ( data ) => ( { data, status: 200 } ) );

export const verifyCdnCustomHost = () =>
	http
		.post( `${ R }/storage/custom-host/verify` )
		.then( ( data ) => ( { data, status: 200 } ) );

export const deleteCdnCustomHost = () =>
	http
		.delete( `${ R }/storage/custom-host` )
		.then( ( data ) => ( { data, status: 200 } ) );

// Deletes the installation's storage and switches delivery off. The panel keeps
// the files for its purge window, so enabling CDN within it restores them.
// Refused with a 409 on a copy of the connected site.
export const deleteCdnStorage = () =>
	http
		.delete( `${ R }/storage` )
		.then( ( data ) => ( { data, status: 200 } ) );
