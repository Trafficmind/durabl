import { http } from './http';

const R = '/login-security';

/** @return {Promise<Object>} `{enabled, site_key, secret_key_set, threshold, test_mode, active}` */
export const getRecaptchaSettings = () =>
	http.get( `${ R }/settings/recaptcha` );

/**
 * Replace the settings. Leaving `secret_key` out keeps the stored secret.
 *
 * @param {Object} data `{enabled, site_key, secret_key?, threshold, test_mode, key_check_token?}`
 * @return {Promise<Object>} the settings as stored
 */
export const updateRecaptchaSettings = ( data ) =>
	http.put( `${ R }/settings/recaptcha`, data );

/** @return {Promise<Object>} `{buckets}`: every stored score, in 11 buckets */
export const getRecaptchaStats = () => http.get( `${ R }/recaptcha/stats` );

/** @return {Promise<{reset: boolean}>} `{reset: true}` once the statistics are gone */
export const resetRecaptchaStats = () =>
	http.delete( `${ R }/recaptcha/stats` );
