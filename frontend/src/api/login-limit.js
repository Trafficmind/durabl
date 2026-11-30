import { http } from './http';

const R = '/login-limit';

/**
 * Login Security → Settings → Brute Force Protection: the lockout and the login
 * hardening options, one answer for the network — see `Api\LoginLimitController`.
 *
 * @return {Promise<Object>} the ten settings
 */
export const getLoginLimitSettings = () => http.get( R );

/**
 * Replace them. All ten fields are required; out-of-range values are refused.
 *
 * @param {Object} data the ten settings
 * @return {Promise<Object>} the settings as stored
 */
export const updateLoginLimitSettings = ( data ) => http.put( R, data );

/**
 * Login Security → Activity → Blocked users: the clients locked out right now.
 *
 * @return {Promise<{lockouts: Array<{subject: string, ip: string, username: string, reason: string, until: string}>}>} the active lockouts, longest-locked first
 */
export const getLoginLockouts = () => http.get( `${ R }/lockouts` );

/**
 * Lift one lockout, so the next sign-in from that client is served.
 *
 * @param {string} subject the lockout's `subject`, as listed
 * @return {Promise<Object>} the active lockouts after the unlock
 */
export const deleteLoginLockout = ( subject ) =>
	http.delete( `${ R }/lockouts/${ encodeURIComponent( subject ) }` );
