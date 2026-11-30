import { __, formatRelativeTime } from 'lib/i18n';
import { formatCount } from 'lib/format';

/**
 * Pure derivations for the users tables of the 2FA and Passkeys tabs — what a
 * cell says for a user, kept out of the hooks so they test without rendering.
 */

// A value the user does not have: no second factor, no passkey.
export const NO_VALUE = '—';

const METHOD_LABELS = {
	totp: __( 'Authenticator app' ),
	email: __( 'Email' ),
};

const BACKUP_LABELS = {
	on: __( 'On' ),
	off: __( 'Off' ),
};

/**
 * @param {?string} method `totp` | `email` | null
 * @return {string} the user's 2FA method, or {@see NO_VALUE}
 */
export const twoFactorText = ( method ) => METHOD_LABELS[ method ] ?? NO_VALUE;

/**
 * @param {{count: number}} passkeys
 * @return {string} how many passkeys the user holds, or {@see NO_VALUE}
 */
export const passkeyCountText = ( { count } ) =>
	count > 0 ? formatCount( count ) : NO_VALUE;

/**
 * Whether the user can still sign in with a password. Only a user with a passkey
 * has the choice, so the others show {@see NO_VALUE}.
 *
 * @param {{count: number, password_backup: boolean}} passkeys
 * @return {string} On, Off or {@see NO_VALUE}
 */
export const passwordBackupText = ( { count, password_backup: backup } ) =>
	count > 0 ? BACKUP_LABELS[ backup ? 'on' : 'off' ] : NO_VALUE;

/**
 * @param {?string} at ISO time of the last sign-in
 * @return {string} "2 minutes ago", or {@see NO_VALUE} for one never recorded
 */
export const lastSignInText = ( at ) =>
	( at && formatRelativeTime( at ) ) || NO_VALUE;

/**
 * The pager's range for a 1-based page.
 *
 * @param {number} page
 * @param {number} perPage
 * @param {number} total
 * @return {{rangeStart: number, rangeEnd: number, pages: number}} the range
 */
export const pageRange = ( page, perPage, total ) => ( {
	rangeStart: total ? ( page - 1 ) * perPage + 1 : 0,
	rangeEnd: Math.min( page * perPage, total ),
	pages: Math.max( 1, Math.ceil( total / perPage ) ),
} );
