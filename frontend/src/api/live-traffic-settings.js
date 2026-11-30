import { http } from './http';

const R = '/live-traffic-settings';

export const getLiveTrafficSettings = () => http.get( R );

// How many entries the log holds against its limit: `{ used, limit }`.
export const getLiveTrafficUsage = () => http.get( `${ R }/usage` );

// Deletes the entries: `{ deleted, complete, used, limit }`. A big log may need
// a second call (`complete: false`).
export const clearLiveTrafficEntries = () => http.delete( `${ R }/entries` );

/**
 * Saves the screen. Answers with an envelope, not the bare settings:
 * `{ settings, static_proxy_check }`. A save that switches static file logging on
 * is validated on the server and rolled back when nothing can serve a prefixed
 * URL, so `static_proxy_check` (`{ ok, compat_suffix, access_refused, access_config }`,
 * null when nothing needed proving) is that answer and `settings` is what actually
 * stuck. `access_refused` means a local access file, not the routing, turned the
 * test asset away; `access_config` is that file's path relative to the web
 * server's document root, or null when no single file is responsible.
 *
 * `settings` carries two read-only fields the PUT does not accept:
 * `static_proxy_compat_suffix` (the URL shape the backend picked) and
 * `static_proxy_access_rules_visible` (the server family hint for the access warning).
 *
 * @param {Object} data Full settings payload.
 */
export const updateLiveTrafficSettings = ( data ) => http.put( R, data );

const RULES = `${ R }/ignore-rules`;

// One page of the ignore rules: `{ items, total }`, each rule with its hits over
// the last 24 hours.
export const getIgnoreRules = ( params ) => http.get( RULES, params );

export const createIgnoreRule = ( data ) => http.post( RULES, data );

export const updateIgnoreRule = ( { id, ...data } ) =>
	http.put( `${ RULES }/${ id }`, data );

export const deleteIgnoreRule = ( id ) => http.delete( `${ RULES }/${ id }` );
