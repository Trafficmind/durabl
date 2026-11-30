/**
 * A setup reminder run, sent in batches: `POST /login-security/notifications`
 * mails one batch per request, in user ID order, and answers with the cursor the
 * next batch starts from (`next_cursor`, `null` once nothing is left). A run that
 * stops part way — a timeout, a failed request — resumes from its cursor, so
 * nobody an earlier batch reached is mailed again.
 */

/**
 * @param {string} role the role slug
 * @param {string} url  the optional relative link, trimmed
 * @return {Object} a run that has sent nothing yet
 */
export const newReminderRun = ( role, url ) => ( {
	role,
	url,
	notifyAll: false,
	cursor: 0,
	sent: 0,
	failed: 0,
	total: null,
	remaining: null,
	truncated: false,
	recorded: false,
} );

/**
 * @param {Object|null} run
 * @param {string|null} role
 * @param {string}      url
 * @return {boolean} true when `run` was started for this role and link
 */
export const isSameRun = ( run, role, url ) =>
	Boolean( run ) && run.role === role && run.url === url;

/**
 * @param {Object|null} run
 * @param {boolean}     sending a batch is in flight
 * @param {string|null} role
 * @param {string}      url
 * @return {boolean} true when `run` stopped part way and Send should resume it
 */
export const isResumable = ( run, sending, role, url ) =>
	! sending &&
	Boolean( run ) &&
	run.cursor > 0 &&
	isSameRun( run, role, url );

/**
 * How far a run is, against what the server counted as left after the last
 * batch — not the run's `total`, which a rebuilt recipient list can change.
 *
 * @param {Object|null} run
 * @return {{done: number, total: number}|null} `null` before the first batch
 */
export const runProgress = ( run ) => {
	if ( ! run || null === run.remaining ) {
		return null;
	}
	const done = run.sent + run.failed;
	return { done, total: done + run.remaining };
};

/**
 * Sends the run's batches one after another from its cursor until the server
 * reports nothing left. A failed request rejects with the request's own error;
 * `onBatch` has seen the run as far as it got, cursor included.
 *
 * @param {Function} request one batch: `( body ) => Promise<Object>`
 * @param {Object}   run     from {@link newReminderRun}, or a stopped run to resume
 * @param {Function} onBatch `( run ) => boolean`, called after every batch with
 *                           the totals so far; `false` stops the run there
 * @return {Promise<Object>} the run as it ended, `done` once nothing is left
 */
export const sendReminderRun = async ( request, run, onBatch ) => {
	let current = run;
	for (;;) {
		const answer = await request( {
			role: current.role,
			url: current.url,
			notify_all: current.notifyAll,
			cursor: current.cursor,
		} );
		const next = answer?.next_cursor;
		// A cursor that does not move forward ends the run rather than
		// repeating the same batch.
		const done = ! Number.isInteger( next ) || next <= current.cursor;
		current = {
			...current,
			cursor: done ? current.cursor : next,
			sent: current.sent + ( answer?.sent ?? 0 ),
			failed: current.failed + ( answer?.failed ?? 0 ),
			total: answer?.total ?? current.total,
			remaining: answer?.remaining ?? current.remaining,
			truncated: Boolean( answer?.truncated ),
			recorded: Boolean( answer?.recorded ),
		};
		if ( done ) {
			return { ...current, done: true };
		}
		if ( false === onBatch( current ) ) {
			return current;
		}
	}
};
