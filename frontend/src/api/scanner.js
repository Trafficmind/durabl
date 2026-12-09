import { http } from './http';

const R = '/scanner';

export const startScan = () => http.post( `${ R }/runs` );

export const stopScan = ( runId ) => http.post( `${ R }/runs/${ runId }/stop` );

// Browser-driven single step: runs one chunk in this authenticated request and
// returns the fresh status. Used to drive a scan whose background loopback/cron
// transport is blocked (edge WAF, single-worker). Safe to over-call — the server
// serializes every driver on an atomic step lock, so a redundant call no-ops.
export const advanceScan = ( runId ) =>
	http.post( `${ R }/runs/${ runId }/advance` );

export const getScanStatus = () => http.get( `${ R }/status` );

export const getScanReputation = () => http.get( `${ R }/reputation` );

// What each complete run scanned over the last thirty days, oldest first.
export const getScanHistory = () => http.get( `${ R }/history` );

export const getScanRun = ( runId ) => http.get( `${ R }/runs/${ runId }` );

// What is installed (core, PHP, plugins, themes) with pending updates, read live;
// with a run id, each plugin and theme also carries that run's open findings.
export const getScanInventory = ( params = {} ) =>
	http.get( `${ R }/inventory`, params );

// Installs the pending updates of plugins (files), themes (stylesheets) or core.
export const installScanUpdates = ( type, items = [] ) =>
	http.post( `${ R }/updates`, { type, items } );

export const getScanRuns = ( params = {} ) => http.get( `${ R }/runs`, params );

export const getScanIssues = ( runId, params = {} ) =>
	http.get( `${ R }/runs/${ runId }/issues`, params );

// Scan Results: a run's issues and the background-monitoring findings in one page;
// without `run_id`, the background findings alone.
export const getScanResults = ( params = {} ) =>
	http.get( `${ R }/results`, params );

export const getIgnoredIssues = ( params = {} ) =>
	http.get( `${ R }/issues/ignored`, params );

export const updateScanIssue = ( id, status ) =>
	http.patch( `${ R }/issues/${ id }`, { status } );

// Ignore a background-monitoring row of Scan Results, by the id it is listed under.
export const updateScanResult = ( id, status ) =>
	http.patch( `${ R }/results/${ id }`, { status } );

/**
 * Ignore several findings of Scan Results in one request, by the ids they are listed
 * under: a scan issue's id or a background-monitoring row's `monitoring-<id>`, mixed
 * in any order, at most `IGNORE_RESULTS_MAX_IDS` (pages/scan/constants.js) of them;
 * the server refuses more with a 413 (`ScanFindingsIgnoreService::MAX_IDS`).
 *
 * Answers `{ ignored, failed }` when at least one finding was ignored; each `failed`
 * entry is `{ id, code, message, data: { status, kind } }`, the error its per-finding
 * route answers. When none was, the request fails with the first finding's error.
 *
 * @param {Array<number|string>} ids
 * @param {string}               status `ignored` or `ignored_until`
 * @return {Promise<{ignored: string[], failed: Object[]}>} what was ignored and what failed
 */
export const ignoreScanResults = ( ids, status ) =>
	http.post( `${ R }/results/ignore`, { ids: ids.map( String ), status } );

export const deleteScanIssueFile = ( id ) =>
	http.post( `${ R }/issues/${ id }/delete-file` );

// The files the scanner deleted whose copy can still be restored, and putting one back.
export const getDeletedFiles = ( params = {} ) =>
	http.get( `${ R }/deleted-files`, params );

export const restoreDeletedFile = ( id ) =>
	http.post( `${ R }/deleted-files/${ id }/restore` );

export const getScanIssueBackup = ( id ) =>
	http.get( `${ R }/issues/${ id }/backup` );

export const repairScanFile = ( id ) =>
	http.post( `${ R }/issues/${ id }/repair` );

// Denies public access to the file a public-file finding names (root .htaccess).
export const blockScanIssueAccess = ( id ) =>
	http.post( `${ R }/issues/${ id }/block` );

// Renames the administrator a risky-username finding names.
export const renameScanIssueUser = ( id, userLogin ) =>
	http.post( `${ R }/issues/${ id }/rename-user`, { user_login: userLogin } );

export const deleteScanIssue = ( id ) => http.delete( `${ R }/issues/${ id }` );

export const getScanSettings = () => http.get( `${ R }/settings` );

// The synchronous upload check's switch (Scan settings → Advanced Scan Options).
export const getUploadValidation = () => http.get( `${ R }/upload-validation` );

export const updateUploadValidation = ( enabled ) =>
	http.put( `${ R }/upload-validation`, { enabled } );

export const updateScanSettings = ( payload ) =>
	http.patch( `${ R }/settings`, payload );

export const restoreScanSettingsDefaults = () =>
	http.post( `${ R }/settings/defaults` );
