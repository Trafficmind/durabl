import { http } from './http';

const R = '/quick-actions';

/**
 * Run one quick action. `confirm` is always sent: the route refuses a run without it.
 *
 * @param {string} key  Action key (`log_out_everyone`, `reset_passwords`).
 * @param {Object} args The action's own arguments.
 */
export const runQuickAction = ( key, args = {} ) =>
	http.post( `${ R }/${ key }`, { confirm: true, args } );

/** The admin roles Reset passwords can be narrowed to: `[{ role, name }]`. */
export const getQuickActionRoles = () => http.get( `${ R }/roles` );
