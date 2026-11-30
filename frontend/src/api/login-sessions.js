import { __ } from 'lib/i18n';
import { http } from './http';

const R = '/login-security/sessions';

/**
 * Login Security → Activity → Logged-in users: one page of the open sessions of
 * the current network's accounts (every account of an installation with one
 * network), the most recently active first (`Api\LoginSessionsController`).
 * A row names its session by `user_id` and `verifier`, never by its token.
 * `supported` is false while another plugin manages sessions (no rows), and
 * `truncated` true when the listing stopped before reading every stored session
 * (its bound of accounts, of stored records or of time).
 *
 * @param {{page: number, per_page: number}} params 1-based page
 * @return {Promise<{data: Array, total: number, pages: number, page: number, per_page: number, supported: boolean, truncated: boolean}>} one page
 */
export const getLoginSessions = ( params ) => http.get( R, params );

/**
 * Ends one session. Refused for the session in use and for an account the
 * administrator may not manage; a row's `can_manage` says whether it is offered.
 *
 * @param {{userId: number, verifier: string}} session the row's account and verifier
 * @return {Promise<{ended: boolean}>} the server's answer
 */
export const endLoginSession = ( { userId, verifier } ) =>
	http.delete(
		`${ R }/${ encodeURIComponent( userId ) }/${ encodeURIComponent(
			verifier
		) }`
	);

/**
 * One batch of Log out all users: ends the sessions stored after `after`,
 * except the caller's current one. Accounts the administrator may not manage
 * keep their sessions and are counted in `skipped`; `next` is where the
 * following batch starts, `null` once every account has been reached.
 *
 * @param {number} after the previous batch's `next`, 0 to start
 * @return {Promise<{ended_sessions: number, accounts: number, skipped: number, next: ?number}>} what the batch ended
 */
export const endLoginSessionsBatch = ( after ) =>
	http.delete( `${ R }?after=${ encodeURIComponent( after ) }` );

/**
 * Log out all users: every session of every account ends, except the caller's
 * current one. The server works in bounded batches, so this asks for one batch
 * after another until it says every account has been reached, and answers the
 * counts of the whole run. A batch that fails stops the run: the rejection is
 * the server's error with `partial`, the counts of the batches that ended
 * before it, so the caller can say the run stopped part-way.
 *
 * @return {Promise<{ended_sessions: number, accounts: number, skipped: number}>} what was ended
 */
export const endAllLoginSessions = async () => {
	const totals = { ended_sessions: 0, accounts: 0, skipped: 0 };
	let after = 0;

	for (;;) {
		let batch;
		try {
			batch = await endLoginSessionsBatch( after );
		} catch ( error ) {
			throw Object.assign(
				error && 'object' === typeof error
					? error
					: { message: String( error ) },
				{ partial: { ...totals } }
			);
		}

		for ( const key of Object.keys( totals ) ) {
			totals[ key ] += Number( batch?.[ key ] ) || 0;
		}

		const next = batch?.next ?? null;
		if ( null === next ) {
			return totals;
		}
		// A cursor that does not move on would ask for the same batch forever.
		if ( ! Number.isInteger( next ) || next <= after ) {
			throw {
				code: 'invalid_login_sessions_response',
				message: __( 'Unexpected server response' ),
				partial: { ...totals },
			};
		}
		after = next;
	}
};
