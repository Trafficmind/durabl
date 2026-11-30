import { http } from './http';

/**
 * The Settings routes: the site hardening switches, the security header
 * policies with CSP learning mode, and the Getting started steps.
 */

/**
 * `GET /settings/hardening`
 *
 * @return {Promise<Object<string, boolean>>} each switch by key
 */
export const getHardening = () => http.get( '/settings/hardening' );

/**
 * `PUT /settings/hardening` — the switches that changed, the rest kept.
 *
 * @param {Object<string, boolean>} changes switch key → new value
 * @return {Promise<Object<string, boolean>>} every switch after the write
 */
export const updateHardening = ( changes ) =>
	http.put( '/settings/hardening', changes );

/**
 * `GET /settings/security-headers`
 *
 * @return {Promise<{essential: Object, hsts: Object, permissions: Object, csp: Object, cross_origin: Object, cors: Object}>} each policy as `{ enabled, fields }`
 */
export const getSecurityHeaders = () =>
	http.get( '/settings/security-headers' );

/**
 * `GET /settings/security-headers/defaults` — what "Reset to defaults" puts back.
 *
 * @return {Promise<{essential: Object, hsts: Object, permissions: Object, csp: Object, cross_origin: Object, cors: Object}>} each policy as `{ enabled, fields }`
 */
export const getSecurityHeaderDefaults = () =>
	http.get( '/settings/security-headers/defaults' );

/**
 * `PUT /settings/security-headers/{policy}` — replaces that one policy.
 *
 * @param {{policy: string, data: Object}} payload one of `essential`, `hsts`, `permissions`, `csp`, `cross_origin`, `cors`, and its `{ enabled, fields }`
 * @return {Promise<{essential: Object, hsts: Object, permissions: Object, csp: Object, cross_origin: Object, cors: Object}>} every policy after the write
 */
export const updateSecurityHeaders = ( { policy, data } ) =>
	http.put( `/settings/security-headers/${ policy }`, data );

// The CSP (Content Security Policy) learning mode routes, below the CSP policy.
const LEARNING = '/settings/security-headers/csp/learning';

/**
 * `GET /settings/security-headers/csp/learning` — the learning session's state
 * and its review counts; times in UTC ISO 8601.
 *
 * @return {Promise<{state: string, started_at: ?string, ends_at: ?string, collector: ?string, detected: number, pending: number, allowed: number, dismissed: number, truncated: boolean}>} the status
 */
export const getCspLearning = () => http.get( LEARNING );

/**
 * `POST /settings/security-headers/csp/learning` — Start a session.
 *
 * @param {number} days one of 1, 7, 30
 * @return {Promise<Object>} the status after the start
 */
export const startCspLearning = ( days ) => http.post( LEARNING, { days } );

/**
 * `POST /settings/security-headers/csp/learning/stop` — end the running
 * session now, keeping what it collected for the review.
 *
 * @return {Promise<Object>} the status after the stop
 */
export const stopCspLearning = () => http.post( `${ LEARNING }/stop` );

/**
 * `DELETE /settings/security-headers/csp/learning` — Done: close the review
 * and remove what the session collected.
 *
 * @return {Promise<Object>} the status after the review is closed
 */
export const endCspLearning = () => http.delete( LEARNING );

/**
 * `GET /settings/security-headers/csp/learning/sources` — the detected
 * sources grouped by CSP row, in the card's order.
 *
 * @return {Promise<{since: ?string, counts: Object<string, number>, truncated: boolean, groups: Array<{directive: string, sources: Array}>}>} the listing
 */
export const getCspLearningSources = () => http.get( `${ LEARNING }/sources` );

/**
 * `GET /settings/security-headers/csp/learning/sources/{id}` — one detected
 * source with every page it was reported on.
 *
 * @param {number} id the source's id
 * @return {Promise<{id: number, directive: string, source: string, status: string, sensitive: boolean, pages: string[], page_count: number}>} the source
 */
export const getCspLearningSource = ( id ) =>
	http.get( `${ LEARNING }/sources/${ id }` );

/**
 * `POST /settings/security-headers/csp/learning/sources/allow` — add the
 * sources to their CSP rows.
 *
 * @param {number[]} ids the sources' ids
 * @return {Promise<{policies: Object, status: Object, sources: Object, done: number[], skipped: Array<{id: number, reason: string}>}>} every policy, the status and the listing after the write
 */
export const allowCspLearningSources = ( ids ) =>
	http.post( `${ LEARNING }/sources/allow`, { ids } );

/**
 * `POST /settings/security-headers/csp/learning/sources/dismiss` — dismiss the
 * sources; an allowed one also leaves its CSP row.
 *
 * @param {number[]} ids the sources' ids
 * @return {Promise<{policies: Object, status: Object, sources: Object, done: number[], skipped: Array<{id: number, reason: string}>}>} every policy, the status and the listing after the write
 */
export const dismissCspLearningSources = ( ids ) =>
	http.post( `${ LEARNING }/sources/dismiss`, { ids } );

/**
 * `GET /settings/setup` — the Getting started steps the onboarding status does
 * not report: the account's own 2FA (and whether it can set one up), brute force
 * protection, scan report emails and the recommended security headers.
 *
 * @return {Promise<{two_factor: boolean, two_factor_available: boolean, brute_force: boolean, scan_reports: boolean, security_headers: boolean}>} the flags
 */
export const getSetupExtras = () => http.get( '/settings/setup' );

/**
 * `POST /settings/setup/{step}` — finish a Getting started step that needs no
 * input: `brute_force` (the master switch on), `firewall` (OWASP to Block),
 * `ip_detection` (a detection round-trip, whose result is `outcome.ip_detection`:
 * `detected`, `not_found` or `unavailable`) or `security_headers` (the essential
 * headers policy on with X-Content-Type-Options, X-Frame-Options and Referrer-Policy
 * ticked).
 *
 * @param {string} step `brute_force` | `firewall` | `ip_detection` | `security_headers`
 * @return {Promise<{two_factor: boolean, two_factor_available: boolean, brute_force: boolean, scan_reports: boolean, security_headers: boolean, outcome: {ip_detection: ?string}}>} the refreshed flags and the outcome
 */
export const applySetupStep = ( step ) =>
	http.post( `/settings/setup/${ step }` );

/**
 * `POST /settings/reset` — the Durabl settings back to the values of a fresh
 * installation; consents, the connection and lists are kept. Refused with a 409
 * while a scan runs.
 *
 * @return {Promise<{reset: boolean}>} the confirmation
 */
export const resetSettings = () => http.post( '/settings/reset' );
