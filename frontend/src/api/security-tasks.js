import { http } from './http';

// The most dismiss requests one Dismiss sends while the server answers `partial`.
export const DISMISS_ROUNDS = 20;

/**
 * The Security Tasks block: `{ tasks[], done, total, percent, open, scan_run_id,
 * scanned_at, scan_active }`. Network-scoped, like the Dashboard and the
 * Vulnerability Scanner it is shown on.
 */
export const getSecurityTasks = () => http.get( '/security-tasks' );

// A later round's body: the previous answer's cursor and the state it was taken in.
const continuation = ( { after, run_id: runId, watermark } ) => ( {
	after,
	run_id: runId ?? null,
	watermark: watermark ?? null,
} );

/**
 * Dismiss a finding task: its findings are ignored and the task is hidden until
 * a new one appears. The server ignores a bounded batch per request and answers
 * `dismiss.partial` while findings remain, so the request repeats until it
 * reports none or the round limit is reached.
 *
 * The first request carries `expect`, the task as it was shown. Each later round
 * echoes the previous answer's `dismiss.after`, `dismiss.run_id` and
 * `dismiss.watermark`. Either way the server refuses with 409 `task_changed`,
 * writing nothing, when the task no longer matches what was sent.
 *
 * @param {string}  key      the task's key
 * @param {?Object} [expect] `{ run_id, count }` of the task as it was shown
 * @return {Promise<Object>} the last answer: the block plus `dismiss: { partial,
 *   remaining, skipped, after, run_id, watermark }`, `skipped` summed over every round
 */
export const dismissSecurityTask = async ( key, expect = null ) => {
	let answer = null;
	let skipped = 0;
	for ( let round = 0; round < DISMISS_ROUNDS; round++ ) {
		const first = null === expect ? {} : { expect };
		answer = await http.post(
			`/security-tasks/${ key }/dismiss`,
			null === answer ? first : continuation( answer.dismiss )
		);
		skipped += answer?.dismiss?.skipped ?? 0;
		if ( true !== answer?.dismiss?.partial ) {
			break;
		}
	}
	return answer?.dismiss
		? { ...answer, dismiss: { ...answer.dismiss, skipped } }
		: answer;
};
