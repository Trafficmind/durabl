import { http } from './http';

/** The Tools routes: every one network-scoped, like the page, which a subsite does not have. */

/**
 * `GET /tools/whois?query=` — the public registry record for an IP address or
 * a domain: the panel's, or looked up by this server over RDAP when the panel
 * cannot answer (`contract/whois/record.json`). Refused with 400 (`validation`)
 * for a query that is neither, 422 for a reserved one, 404 for a record no
 * registry holds and 503 when the registries did not answer.
 *
 * @param {string} query an IP address or a domain name
 * @return {Promise<{
 *   query: string,
 *   kind: 'ip'|'domain',
 *   checked_at: string,
 *   protocol: 'whois'|'rdap',
 *   source: 'panel'|'local',
 *   sections: Array<{key: string, rows: Array<{key: string, value: string}>}>,
 *   raw: string
 * }>} the record, its sections in display order; `query` is the normalised
 *     query (a domain is reduced to its registrable domain)
 */
export const lookupWhois = ( query ) => http.get( '/tools/whois', { query } );

const TRANSFER = '/settings-transfer';

/**
 * `POST /settings-transfer/export` — the chosen parts of this installation's
 * settings as one document, the `.json` file's content and what the token
 * encodes. Keys, passwords and what belongs to this site are never in it. A
 * POST: every export is journaled.
 *
 * @param {string[]} parts parts to export: `blocked_ips`, `rules`, `settings`
 * @return {Promise<Object>} the settings document
 */
export const exportSettings = ( parts ) =>
	http.post( `${ TRANSFER }/export`, { parts } );

/**
 * `POST /settings-transfer/preview` — what importing the chosen parts of a
 * document would change. Nothing is written. Refused for a document that is not
 * a settings file (400), is newer than this plugin (422) or holds none of the
 * chosen parts (422, `settings_import_nothing`).
 *
 * @param {Object}   document the settings document
 * @param {string[]} parts    parts to read from it
 * @return {Promise<{changes: Object[], skipped: Object[], waf: ?Object}>} the
 *         settings that differ, the entries left out and the rules it would add
 */
export const previewSettingsImport = ( document, parts ) =>
	http.post( `${ TRANSFER }/preview`, { document, parts } );

/**
 * `POST /settings-transfer/import` — apply the chosen parts of a document:
 * settings are replaced, rules and blocked addresses only added. `confirm` is
 * always sent: the route refuses an import without it.
 *
 * @param {Object}   document the settings document
 * @param {string[]} parts    parts to apply
 * @return {Promise<{applied: string[], failed: Object[], rules: Object}>} what
 *         was written, what was refused and the rules left for another import
 */
export const importSettings = ( document, parts ) =>
	http.post( `${ TRANSFER }/import`, { document, parts, confirm: true } );

/**
 * `GET /tools/lockout` — whether the website is locked to visitors, and the
 * message they see while it is. One switch for the whole network.
 *
 * @return {Promise<{enabled: boolean, message: string}>} the message is HTML
 */
export const getLockout = () => http.get( '/tools/lockout' );

/**
 * `PUT /tools/lockout` — lock or unlock the website, or replace the message.
 * Refused (400, `validation`) for a lock with an empty message. The route cleans
 * the message to the editor's own tags: visitors are served the stored text.
 * Locking also empties the page caches and, where the edge caches, the edge.
 *
 * @param {{enabled?: boolean, message?: string}} patch the fields to change
 * @return {Promise<{enabled: boolean, message: string}>} the stored state
 */
export const updateLockout = ( patch ) => http.put( '/tools/lockout', patch );

/**
 * `GET /tools/audit-log/settings` — which site events are recorded and how
 * far back the list reaches.
 *
 * @return {Promise<{mode: 'disabled'|'significant'|'all', retention_days: number,
 *         history_days: number,
 *         history: 'active'|'needs_consent'|'needs_subscription'}>} the logging
 *         mode, the days this site keeps a record, the days the events route
 *         can read (730 while the platform keeps the log, the retention
 *         otherwise) and whether the platform keeps it
 */
export const getAuditSettings = () => http.get( '/tools/audit-log/settings' );

/**
 * `PUT /tools/audit-log/settings` — change which site events are recorded and
 * how long they are kept.
 *
 * @param {{mode: string, retention_days?: number}} settings the fields to change
 * @return {Promise<{mode: string, retention_days: number, history_days: number,
 *         history: 'active'|'needs_consent'|'needs_subscription'}>} the stored
 *         settings
 */
export const updateAuditSettings = ( settings ) =>
	http.put( '/tools/audit-log/settings', settings );

/**
 * `GET /tools/audit-log/events` — recorded events, newest first.
 *
 * @param {{search: string, category: string, from: ?string, to: ?string,
 *          cursor: string, per_page: number}} params `from`/`to` are ISO
 *                                                                               times; `cursor` is the `next_cursor` of the page before, empty for
 *                                                                               the newest page
 * @return {Promise<{items: Array<Object>, next_cursor: ?string}>} one page and
 *         the cursor of the next one (`null` on the last page) — no total is
 *         counted; an item is `{ id, source, created_at,
 *         category, events: [{ label, title, description }], request,
 *         actor, params: [{ key, value?, hidden? }] }` — `source` is
 *         `action_log`, or `login_attempt` for a sign-in from Login Security's
 *         history, which carries `request: null` and its `site`
 */
export const getAuditEvents = ( params ) =>
	http.get( '/tools/audit-log/events', params );

/**
 * `GET /tools/audit-log/export` — every record matching the filters, as CSV.
 *
 * @param {{search: string, category: string, from: ?string, to: ?string}} params
 * @return {Promise<{csv: string, truncated: boolean}>} the file's content, and
 *         whether more records matched than one export holds (10,000)
 */
export const exportAuditLog = ( params ) =>
	http.get( '/tools/audit-log/export', params );

/**
 * `GET /tools/site-info` — the server, database, WordPress and PHP details a
 * support request needs. Leaves out passwords, keys and visitor data;
 * `server.phpinfo_allowed` is true for the network administrator alone.
 * The contract is `src/Tools/SiteInformation/CLAUDE.md`.
 *
 * @param {{masked?: boolean}} [params] `masked: true` is the report for Copy
 *                                      and Download: addresses become `***`
 *                                      and server paths are shortened
 * @return {Promise<Object>} the report; sizes in bytes, times as ISO strings
 */
export const getSiteInfo = ( { masked = false } = {} ) =>
	http.get( '/tools/site-info', masked ? { masked: true } : {} );

/**
 * `POST /tools/time-check` — this server's clock against the platform's. A
 * platform that cannot be reached is an answer (`ok: false`), not an error.
 *
 * @return {Promise<Object>} `{ ok, server_time, network_time, offset_seconds,
 *         duration_ms }` or `{ ok: false, error, duration_ms }`; the offset is
 *         positive when this server is ahead
 */
export const checkTime = () => http.post( '/tools/time-check' );

/**
 * `POST /tools/connectivity-check` — the loopback requests, the site's DNS
 * records and this server's public addresses. A failed check is an answer.
 * The report masks its addresses itself (`siteInfo.js` → `maskConnectivity`)
 * rather than running the requests again with `masked=true`.
 *
 * @return {Promise<Object>} `{ loopback, loopback_ipv6, site_ipv4, site_ipv6,
 *         server_ips: { ipv4, ipv6 } }`; a loopback is `{ ok, error,
 *         duration_ms }`, `loopback_ipv6` is `null` when it could not be tried
 */
export const checkConnectivity = () => http.post( '/tools/connectivity-check' );

/**
 * `POST /tools/connection-test` — request one of the platform's public API routes
 * from this server. A failed connection is an answer (`ok: false`), not an
 * error.
 *
 * @param {{target: string, transport: 'auto'|'curl'|'streams'}} params a target is a key
 *                                                                      of the report's `connection_targets`
 * @return {Promise<Object>} `{ ok, duration_ms, transport_used }` plus
 *         `status`, `status_text`, `bytes` and `tls` (null when unknown) on
 *         success or `error` on failure; `transport_used` is `curl`,
 *         `streams` or `null` when no transport ran the request
 */
export const testConnection = ( params ) =>
	http.post( '/tools/connection-test', params );

/**
 * `POST /tools/site-info/report/email` — emails the site information PDF to the
 * signed-in administrator. No body. Refused with 400 (`site_report_no_email`) when
 * the account has no address and 500 (`site_report_unavailable`,
 * `site_report_email_failed`) when the PDF or the email failed.
 *
 * @return {Promise<{sent: boolean, attachment: boolean, recipient: string}>}
 *         `attachment` is false when a mail plugin removed the PDF; `recipient`
 *         is the masked address
 */
export const emailSiteReport = () =>
	http.post( '/tools/site-info/report/email' );

/**
 * `POST /tools/site-info/support` — sends a support request with the site
 * information PDF to Durabl support through the Trafficmind service. Every
 * refusal carries `data.fallback.email`: 400 (`support_request_invalid_message`,
 * `support_request_invalid_reply_to`), 413, 422, 429 (`data.retry_after`, seconds
 * or null), 502 and 500.
 *
 * @param {{message: string, reply_to: string}} params the description and the reply address
 * @return {Promise<{status: 'sent'}>} the answer
 */
export const sendSupportRequest = ( { message, reply_to: replyTo } ) =>
	http.post( '/tools/site-info/support', { message, reply_to: replyTo } );
