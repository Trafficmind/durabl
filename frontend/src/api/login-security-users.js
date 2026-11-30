import { http } from './http';

/**
 * The users tables of the 2FA and Passkeys tabs, the administrator's actions on
 * another account, and the Settings tab's To do checklist
 * (`Api\LoginSecurityController`). Each action ends the account's sessions and
 * emails its holder; none is allowed on one's own account, and a row's
 * `can_manage` says whether it is offered at all.
 */

/**
 * One page of accounts with their sign-in methods (`Api\LoginSecurityController`).
 * `role` is null for an account holding no role on this blog, `last_sign_in` null
 * for one never recorded.
 *
 * @param {{page: number, perPage: number}} params 1-based page
 * @return {Promise<{items: Array, total: number, page: number, per_page: number, passkey_users: number}>} one page
 */
export const getLoginSecurityUsers = ( { page, perPage } ) =>
	http.get( '/login-security/users', { page, per_page: perPage } );

/**
 * Removes the account's second factor.
 *
 * @param {number} id the user's id
 * @return {Promise<{method: string, notified: boolean}>} the removed method
 */
export const resetUserTwoFactor = ( id ) =>
	http.post( `/login-security/users/${ id }/two-factor/reset` );

/**
 * Removes every passkey of the account; a "passkeys only" account gets its
 * password back with them.
 *
 * @param {number} id the user's id
 * @return {Promise<{removed: number, notified: boolean}>} how many were removed
 */
export const removeUserPasskeys = ( id ) =>
	http.delete( `/login-security/users/${ id }/passkeys` );

/**
 * Turns password sign-in back on for a "passkeys only" account.
 *
 * @param {number} id the user's id
 * @return {Promise<{notified: boolean}>} the server's answer
 */
export const enableUserPasswordAuth = ( id ) =>
	http.put( `/login-security/users/${ id }/passkeys/password-auth` );

/**
 * The open recommendations, most urgent first, and how many of those that apply
 * are done. A task's `action` is `{ type, target }`: `open` a tab, `enforce` 2FA
 * on a role, `fix` the XML-RPC bypass, `enable` 2FA, or `reminders` for a role.
 *
 * @return {Promise<{done: number, total: number, tasks: Array}>} the checklist
 */
export const getLoginSecurityTodo = () => http.get( '/login-security/todo' );
