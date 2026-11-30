import { http } from './http';

const R = '/durabl';

/**
 * Disconnect the install: the site drops its credential and any in-flight
 * handshake at once, and the panel is told to revoke the installation token.
 * Response shape: `{ ok: true, confirmed }`. `confirmed: false` means the panel
 * did not answer; the site is disconnected all the same, keeps the token for a
 * retry and reports it in the status (`pending_revoke`).
 */
export const revokeConnection = () => http.post( `${ R }/revoke`, {} );

/**
 * Repeat a disconnect the panel did not confirm. Response shape:
 * `{ outcome: 'confirmed'|'failed'|'skipped', status }`, where `status` is
 * the status' `pending_revoke`.
 */
export const retryRevoke = () => http.post( `${ R }/revoke/retry`, {} );

/**
 * Drop the notice of a disconnect Durabl gave up repeating. Response shape:
 * `{ status }`, the status' `pending_revoke`. Refused with 409
 * `pending_revoke_retrying` while the token is still kept for a retry.
 */
export const dismissPendingRevoke = () =>
	http.delete( `${ R }/revoke/pending` );
