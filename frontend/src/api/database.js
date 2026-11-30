import { http } from './http';
import { refusedFilePost, submitFilePost } from 'lib/filePost';

const R = '/database';

/**
 * Tools → Database (TM-3009): storage overview, database backups, find and
 * replace. Every route is network-scoped, reads included.
 */

// A refused submission rejects, so the mutation reports it instead of
// resolving as if the download had started.
const submitDownload = ( ...request ) => {
	if ( ! submitFilePost( ...request ) ) {
		throw refusedFilePost();
	}
};

// ── Storage overview ─────────────────────────────────────────────────────────

/**
 * `GET /database/storage` — Files on disk and Database storage, each with its
 * job status.
 *
 * @return {Promise<{disk: Object, storage: Object}>} Files on disk and Database storage
 */
export const getDatabaseStorage = () => http.get( `${ R }/storage` );

/**
 * `POST /database/storage/refresh` — Database storage's Refresh; 202, or 409
 * while it runs.
 *
 * @return {Promise<{status: string}>} the job's status
 */
export const refreshDatabaseStorage = () =>
	http.post( `${ R }/storage/refresh` );

/**
 * `POST /database/disk-usage` — Files on disk's Recalculate; 202, or 409 while
 * it runs.
 *
 * @return {Promise<{status: string}>} the job's status
 */
export const recalculateDiskUsage = () => http.post( `${ R }/disk-usage` );

// ── Backups ──────────────────────────────────────────────────────────────────

// A chunk of a file as base64: the transport carries JSON, not multipart.
const toBase64 = async ( blob ) => {
	const bytes = new Uint8Array( await blob.arrayBuffer() );
	let binary = '';
	for ( let i = 0; i < bytes.length; i += 0x8000 ) {
		binary += String.fromCharCode( ...bytes.subarray( i, i + 0x8000 ) );
	}

	return window.btoa( binary );
};

/**
 * `GET /database/backups` — the stored backups, the running database operation
 * (and the last finished one), the schedule, Last backup / Next scheduled,
 * the database size and `upload_chunk_bytes`, the size of an upload chunk
 * before base64 that the server's request limits let through.
 *
 * @return {Promise<Object>} the backups view
 */
export const getDatabaseBackups = () => http.get( `${ R }/backups` );

/**
 * `POST /database/backups` — Back up now; 202, or 409 while another database
 * operation runs.
 *
 * @param {{tables: string|string[], compress: boolean, skip_logs: boolean}} options `all` or table names
 * @return {Promise<{operation: Object}>} the started operation
 */
export const createDatabaseBackup = ( options ) =>
	http.post( `${ R }/backups`, options );

/**
 * `DELETE /database/backups?ids=` — one backup or several.
 *
 * @param {string[]} ids backup ids
 * @return {Promise<{deleted: number}>} how many were deleted
 */
export const deleteDatabaseBackups = ( ids ) =>
	http.delete(
		`${ R }/backups?ids=${ encodeURIComponent( ids.join( ',' ) ) }`
	);

/**
 * `POST /database/backups/{id}/restore` — 202, 404 for a deleted backup, or 409
 * while another database operation runs.
 *
 * @param {string} id backup id
 * @return {Promise<{operation: Object}>} the started operation
 */
export const restoreDatabaseBackup = ( id ) =>
	http.post( `${ R }/backups/${ encodeURIComponent( id ) }/restore` );

/**
 * `POST /database/backups/rescan` — re-reads the manifests in the backups folder.
 *
 * @return {Promise<{backups: Object[]}>} the backups found
 */
export const rescanDatabaseBackups = () => http.post( `${ R }/backups/rescan` );

/**
 * `GET /database/backups/{id}/log`
 *
 * @param {string} id backup id
 * @return {Promise<{events: Object[]}>} `{ at, event, details[] }` oldest first
 */
export const getDatabaseBackupLog = ( id ) =>
	http.get( `${ R }/backups/${ encodeURIComponent( id ) }/log` );

/**
 * `PUT /database/backup-schedule`
 *
 * @param {Object} schedule `{ enabled, frequency, day, time, keep, tables, compress, skip_logs }`
 * @return {Promise<{schedule: Object, next_scheduled_at: ?string}>} the saved schedule
 */
export const updateBackupSchedule = ( schedule ) =>
	http.put( `${ R }/backup-schedule`, schedule );

/**
 * `POST /database/backups/upload` — one chunk of an uploaded backup, base64 in
 * `data`; the last one triggers the check (422 for a file that is not a Durabl
 * backup).
 *
 * @param {{uploadId: string, name: string, size: number, offset: number, chunk: Blob, last: boolean}} chunk
 * @return {Promise<{received: number, backup?: Object}>} bytes received, the backup after the last chunk
 */
export const uploadDatabaseBackupChunk = async ( {
	uploadId,
	name,
	offset,
	chunk,
	last,
} ) =>
	http.post( `${ R }/backups/upload`, {
		upload_id: uploadId,
		name,
		offset,
		last,
		data: await toBase64( chunk ),
	} );

/**
 * Native admin-ajax POST with the action, backup id and nonce in the body.
 * The browser streams the attachment in a separate, isolated tab.
 *
 * @param {string} id backup id
 * @return {Promise<void>}
 */
export const downloadDatabaseBackup = async ( id ) =>
	submitDownload( 'durabl_backup_download', { id } );

// ── Find and replace ─────────────────────────────────────────────────────────

// `all`, or `tables[]=a&tables[]=b`: the query takes a list as repeated keys.
const tablesQuery = ( tables ) =>
	'all' === tables
		? 'tables=all'
		: tables
				.map( ( name ) => `tables[]=${ encodeURIComponent( name ) }` )
				.join( '&' );

/**
 * `GET /database/replace/columns?tables[]=` — the text columns of the tables.
 *
 * @param {string|string[]} tables `all` or table names
 * @return {Promise<{columns: Object[]}>} `{ table, column }`
 */
export const getReplaceColumns = ( tables ) =>
	http.get( `${ R }/replace/columns?${ tablesQuery( tables ) }` );

/**
 * `GET /database/replace/job` — the running database operation and the last
 * preview (its totals and first matches).
 *
 * @return {Promise<{operation: ?Object, last_operation: ?Object, preview: ?Object}>} the job view
 */
export const getReplaceJob = () => http.get( `${ R }/replace/job` );

/**
 * `POST /database/replace/preview` — the dry run; 202, 409 while another
 * database operation runs, 400 for an empty Find or a broken regex.
 *
 * @param {Object} params the form: find, replace, flags, tables, columns, rowsPerBatch
 * @return {Promise<{operation: Object}>} the started operation
 */
export const startReplacePreview = ( params ) =>
	http.post( `${ R }/replace/preview`, params );

/**
 * `GET /database/replace/preview/matches?page=`
 *
 * @param {number} page 1-based
 * @return {Promise<{page: number, per_page: number, total: number, matches: Object[]}>} one page
 */
export const getReplacePreviewMatches = ( page ) =>
	http.get( `${ R }/replace/preview/matches`, { page } );

/**
 * Native admin-ajax POST with the action and nonce in the body.
 * The browser streams the attachment in a separate, isolated tab.
 *
 * @return {Promise<void>}
 */
export const downloadReplacePreviewCsv = async () =>
	submitDownload( 'durabl_replace_preview_csv' );

/**
 * `POST /database/replace/apply` — 202, or 409 while another operation runs or
 * when the preview is not the one on screen.
 *
 * @param {{previewId: string, backup: boolean}} payload
 * @return {Promise<{operation: Object}>} the started operation
 */
export const applyReplace = ( { previewId, backup } ) =>
	http.post( `${ R }/replace/apply`, { previewId, backup } );

/**
 * `GET /database/replace/history`
 *
 * @return {Promise<{entries: Object[]}>} newest first, each with `backup_available`
 */
export const getReplaceHistory = () => http.get( `${ R }/replace/history` );

/**
 * `POST /database/replace/{id}/undo` — 202, or 409.
 *
 * @param {string} id replacement id
 * @return {Promise<{operation: Object}>} the started operation
 */
export const undoReplace = ( id ) =>
	http.post( `${ R }/replace/${ encodeURIComponent( id ) }/undo` );

/**
 * `POST /database/replace/{id}/restore` — 202, 404 once the backup is gone, or 409.
 *
 * @param {string} id replacement id
 * @return {Promise<{operation: Object}>} the started operation
 */
export const restoreReplaceBackup = ( id ) =>
	http.post( `${ R }/replace/${ encodeURIComponent( id ) }/restore` );

/**
 * `GET /database/replace/{id}/log`
 *
 * @param {string} id replacement id
 * @return {Promise<{events: Object[]}>} `{ at, event, details[] }` oldest first
 */
export const getReplaceLog = ( id ) =>
	http.get( `${ R }/replace/${ encodeURIComponent( id ) }/log` );
