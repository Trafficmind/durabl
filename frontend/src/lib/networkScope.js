/**
 * Whether the current user may change settings shared by every site on the
 * network — the panel connection and subscription, the bound domain, the edge,
 * visitor IP detection. Always true on single-site.
 *
 * Read as truthiness, not `=== true`: the bootstrap sends `'1'` or `''` because
 * `wp_localize_script()` casts every top-level scalar to a string anyway.
 *
 * Presentation only — the REST routes are what refuse the write.
 */
export const canManageNetwork = () => !! window.durabl?.canManageNetwork;

/**
 * Whether the current account may administer this *site* at all
 * (`current_user_can( 'manage_options' )`), as opposed to merely being signed in.
 *
 * Unlike `canManageNetwork` this is not about reach beyond one's own blog: Login
 * Security's Passkeys and 2FA tabs are open to every signed-in account (a role
 * policy can require a passkey or 2FA from any role), so that one page needs its
 * own way to tell "any account" apart from "this site's administrator" and keep
 * its site-admin tabs (Activity, Settings) off a non-admin's screen. Same '1'/''
 * encoding as every other bootstrap flag.
 *
 * Presentation only — the REST routes behind those tabs are what refuse the call.
 */
export const canManageSite = () => !! window.durabl?.canManageSite;

/**
 * Whether this installation is a WordPress network — `Access\Scope::network_installation()`.
 *
 * Deliberately narrow: it only decides whether something that exists because of
 * the network's **other** blogs is worth showing at all — the Site column of
 * Login Security → Activity, and the per-site wording of Origin protection's lock
 * and Login Security's feature-off hint. Everything else asks `canManageNetwork()` —
 * "does this screen manage the network" — which is the reach question and the one
 * the routes enforce. Same `'1'`/`''` encoding, so read it as truthiness.
 */
export const isMultisite = () => !! window.durabl?.isMultisite;

/**
 * Why the current account cannot export the site's `.htaccess` and
 * `wp-config.php`: `''` when it can, otherwise one of the server's fixed
 * tokens — `scope` (not the network admin screen), `file_edit` (no file
 * editing rights), `network` (the installation hosts several networks) or
 * `https` (the request is not HTTPS as WordPress reports it).
 *
 * Presentation only — the export action re-checks all of it on every request.
 */
export const exportBlockedBy = () =>
	String( window.durabl?.exportBlockedBy || '' );

/**
 * Why the current account cannot replace one of the site's configuration
 * files (`htaccess` or `wp-config`) with an uploaded file: `''` when it can,
 * otherwise one of the server's fixed tokens — the export's (`scope`,
 * `file_edit`, `network`, `https`) plus `file_mods` (core or the host forbids
 * file changes), `process_owner` (PHP runs as root) and, for `htaccess` only,
 * `server` (the web server never reads `.htaccess`). A plain string is read as
 * the reason for both kinds.
 *
 * Presentation only — the check and restore actions re-check all of it on
 * every request.
 *
 * @param {string} kind `htaccess` or `wp-config`
 */
export const importBlockedBy = ( kind ) => {
	const value = window.durabl?.importBlockedBy;
	return String(
		( 'object' === typeof value && value ? value[ kind ] : value ) || ''
	);
};
