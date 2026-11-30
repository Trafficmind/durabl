import { http } from './http';

const R = '/login-security/passkeys';

/**
 * The account's own passkeys. Every route here serves `wp_get_current_user()` and
 * takes no account identifier — see `Api\PasskeysController`.
 */

/** @return {Promise<{passkeys: Array, limit: number}>} The account's credentials and its ceiling. */
export const getPasskeys = () => http.get( R );

/**
 * Start a registration.
 *
 * @param {string} label        What the person is calling this passkey.
 * @param {string} [factorCode] The account's current second factor — an authenticator,
 *                              emailed or backup code — which an account holding one
 *                              must give: a passkey stands in for it at sign-in.
 * @return {Promise<{token: string, options: Object, label: string}>} The ceremony.
 */
export const beginPasskeyRegistration = ( label, factorCode = '' ) =>
	http.post( `${ R }/registration`, { label, factor_code: factorCode } );

/**
 * Finish it. The token is the one `beginPasskeyRegistration` answered with: it is
 * signed and single-use, so a second attempt has to start a new ceremony.
 *
 * @param {{token: string, label: string, credential: Object}} payload
 * @return {Promise<Object>} The stored passkey.
 */
export const completePasskeyRegistration = ( payload ) =>
	http.post( `${ R }/registration/complete`, payload );

/**
 * @param {number} id The passkey's row id, as the listing reports it.
 * @return {Promise<{deleted: boolean}>} Whether the row was removed.
 */
export const deletePasskey = ( id ) => http.delete( `${ R }/${ id }` );

/**
 * Rename one. The label is the only field on a passkey its holder can change.
 *
 * @param {number} id    The passkey's row id.
 * @param {string} label The new name.
 * @return {Promise<Object>} The renamed passkey.
 */
export const renamePasskey = ( id, label ) =>
	http.put( `${ R }/${ id }`, { label } );

/**
 * Choose whether this account may still sign in with its password.
 *
 * @param {boolean} enabled False for passkeys only.
 * @return {Promise<{preference: boolean, effective: boolean}>} The stored choice and
 *                                                             the answer the login form obeys.
 */
export const setPasskeyPasswordAuth = ( enabled ) =>
	http.put( `${ R }/password-auth`, { enabled } );

/**
 * Login Security → Settings: which sign-in methods the installation offers at all. One
 * answer for the whole installation, so every route behind it demands network reach —
 * see `Api\LoginSecuritySettingsController`.
 *
 * @return {Promise<{passkeys_enabled: boolean, two_factor_enabled: boolean}>} What the login form currently offers.
 */
export const getLoginSecuritySettings = () =>
	http.get( '/login-security/settings' );

/**
 * Switches one method on or off. Deliberately one field per call: the two switches save
 * on click and independently, so restating the other one's value would revert a change
 * made between this screen's read and the write.
 *
 * @param {{passkeys_enabled?: boolean, two_factor_enabled?: boolean}} body The switch to move.
 * @return {Promise<{passkeys_enabled: boolean, two_factor_enabled: boolean}>} The stored answer.
 */
export const setLoginSecurityMethodEnabled = ( body ) =>
	http.put( '/login-security/settings', body );
/**
 * Login Security → Settings' User Summary: `total_users`, `two_factor` and
 * `passkeys` as `{ available, active_users }`, and `roles` — or `null` when the
 * site is too large for a per-role breakdown. Network-scoped.
 */
export const getLoginSecuritySummary = () =>
	http.get( '/login-security/summary' );

// Login Security → Settings' three cards: each method reads
// `{ available, enabled, roles, … }`, General reads the shared rules plus the
// `required_roles` the server derives from the stored method policies; the
// answers are validated in settings/hooks/settingsResponse.js. Network-scoped.
export const getLoginSecurityPasskeys = () =>
	http.get( '/login-security/settings/passkeys' );

export const updateLoginSecurityPasskeys = ( data ) =>
	http.put( '/login-security/settings/passkeys', data );

/**
 * Download the current Public Suffix List — the list that decides the automatic passkey
 * domain. Network administrators only.
 *
 * @return {Promise<Object>} `{ status }` — `up_to_date` or `updated` with the re-read
 *                           card under `passkeys`, or `confirmation_required` with a
 *                           `confirmation_token` and the `affected` hosts.
 */
export const updatePublicSuffixList = () =>
	http.post( '/login-security/settings/passkeys/public-suffix-list' );

/**
 * Store the list an update held for confirmation. Only its token travels; the list
 * itself stays on the server.
 *
 * @param {string} token The `confirmation_token` the update answered with.
 * @return {Promise<Object>} `{ status: 'updated', passkeys }`.
 */
export const confirmPublicSuffixList = ( token ) =>
	http.post( '/login-security/settings/passkeys/public-suffix-list/confirm', {
		token,
	} );

export const getLoginSecurityTwoFactor = () =>
	http.get( '/login-security/settings/two-factor' );

export const updateLoginSecurityTwoFactor = ( data ) =>
	http.put( '/login-security/settings/two-factor', data );

export const getLoginSecurityGeneral = () =>
	http.get( '/login-security/settings/general' );

export const updateLoginSecurityGeneral = ( data ) =>
	http.put( '/login-security/settings/general', data );

/**
 * Login Security → Settings → "WooCommerce & custom pages": the four switches.
 * Network-scoped.
 *
 * @return {Promise<Object>} The stored settings.
 */
export const getLoginSecurityIntegrations = () =>
	http.get( '/login-security/settings/integrations' );

/**
 * Saves integration settings from the header draft, preserving omitted fields.
 *
 * @param {{woocommerce?: boolean, account_menus?: boolean, stacked_layout?: boolean, shortcodes?: boolean}} body The integration settings to update.
 * @return {Promise<Object>} The full stored state.
 */
export const updateLoginSecurityIntegrations = ( body ) =>
	http.put( '/login-security/settings/integrations', body );

/**
 * Login Security → Settings → "Custom login URL": the sign-in and registration
 * paths, the switch and what the old addresses answer. Network-scoped.
 *
 * @return {Promise<Object>} The stored settings and the card's facts.
 */
export const getCustomLoginSettings = () =>
	http.get( '/login-security/settings/custom-login' );

/**
 * Saves the fields given, preserving the others: each path from its own button,
 * the rest from the Settings draft.
 *
 * @param {{enabled?: boolean, login_path?: string, registration_path?: string, old_address_behavior?: string, redirect_url?: string}} body The fields to store.
 * @return {Promise<Object>} The full stored state.
 */
export const updateCustomLoginSettings = ( body ) =>
	http.put( '/login-security/settings/custom-login', body );

/**
 * Emails the next batch of the users of a Required role who have not set up a
 * method it requires. `cursor` is the previous batch's `next_cursor` (0 to start);
 * `next_cursor` is `null` once nothing is left.
 *
 * `409 limit_exceeded` is the large-send confirmation: a run with more recipients
 * than `LoginSecurityReminderService::CONFIRM_ABOVE` (50) is refused until the
 * same request carries `notify_all`. The per-run cap (`MAX_RECIPIENTS`) never
 * refuses; it only truncates the run.
 *
 * @param {{role: string, url: string, notify_all: boolean, cursor: number}} data
 * @return {Promise<{sent: number, failed: number, truncated: boolean, total: number, remaining: number, next_cursor: number|null}>} the batch and the run
 */
export const sendLoginSecurityNotification = ( data ) =>
	http.post( '/login-security/notifications', data );
