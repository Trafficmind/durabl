import { formatCount } from 'lib/format';

// A figure nobody could read: a failed or pending read, or a method nothing
// measures. The page banner says why when a read failed.
export const NO_VALUE = '—';

/**
 * "N/M": how many of a group of users use one sign-in method, for a table cell.
 *
 * @param {{available: boolean, active_users: number}|undefined} stat
 * @param {number|undefined}                                     total
 * @return {string} the figure, or {@see NO_VALUE}
 */
export const enrolledShare = ( stat, total ) =>
	stat?.available && undefined !== total
		? `${ formatCount( stat.active_users ) }/${ formatCount( total ) }`
		: NO_VALUE;
