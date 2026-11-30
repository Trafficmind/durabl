import { http } from './http';

const R = '/two-factor';

/**
 * The current user's own 2FA: `{ enabled, feature_enabled, method, email, enabled_at,
 * recovery_codes_remaining, recovery_codes_total, user_login, display_name, issuer }`.
 * `method` is `totp`, `email` or null; `email` is where codes go (or would go);
 * `account_email` is the account's own address while it differs from that.
 *
 * `enabled` is the account's own factor, `feature_enabled` whether the installation
 * asks for one at all — they disagree exactly where it matters, a factor on file that
 * no sign-in is asking for.
 */
export const getTwoFactorStatus = () => http.get( R );

/**
 * Starts setting up a method. `totp` answers `{ method, secret, otpauth_uri, issuer,
 * account }`; `email` sends a code and answers `{ method, email, resend_in }`.
 *
 * @param {Object} options
 * @param {string} options.method          `totp` or `email`
 * @param {string} options.code            a code of the current factor to switch the method; '' to enable
 * @param {string} [options.expectedEmail] the address shown to the owner, when moving email codes to it
 */
export const beginTwoFactorSetup = ( { method, code, expectedEmail = '' } ) =>
	http.post( `${ R }/setup`, {
		method,
		code,
		expected_email: expectedEmail,
	} );

/**
 * Emails a code that authorises one action: `{ email, resend_in }`.
 *
 * @param {string} purpose `setup`, `switch`, `disable` or `recovery_codes`
 */
export const sendTwoFactorEmailCode = ( purpose ) =>
	http.post( `${ R }/email-code`, { purpose } );

/**
 * @param {string} code a code of the method being set up
 */
export const activateTwoFactor = ( code ) =>
	http.post( `${ R }/activate`, { code } );

/**
 * @param {string} code a code of the active factor, or a backup code
 */
export const disableTwoFactor = ( code ) =>
	http.post( `${ R }/disable`, { code } );

/**
 * @param {string} code a code of the active factor, or a backup code
 */
export const regenerateTwoFactorRecoveryCodes = ( code ) =>
	http.post( `${ R }/recovery-codes`, { code } );
