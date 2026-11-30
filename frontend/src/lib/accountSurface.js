/**
 * What the `account-security` bundle — the account's own Passkeys and Two-factor
 * authentication sections on a front-end page (`LoginSecurity\CustomerSurface`) — is
 * told about that page. `window.durabl.accountSecurity` exists on that page only, so
 * its presence is also how the shared Login Security components tell the front end from
 * the admin tabs.
 *
 * Presentation only — the REST routes are what refuse a call.
 */

const settings = () => window.durabl?.accountSecurity;

/**
 * @return {boolean} whether this bundle is drawing a front-end page rather than wp-admin
 */
export const isAccountSurface = () => !! settings();

/**
 * Login Security → Settings, for a viewer who may change it; '' for everyone else.
 *
 * @return {string} the URL, or ''
 */
export const accountSettingsUrl = () => settings()?.settingsUrl || '';

/**
 * Whether this page's host can run a passkey ceremony. Strictly `false`: an admin tab,
 * which runs on the relying party's own host, never carries the field.
 *
 * @return {boolean} false when a passkey cannot be added from this page
 */
export const passkeyRegistrationOffered = () =>
	false !== settings()?.passkeyRegistration;

/**
 * Whether a container draws its section in one column: its own `data-stacked`
 * (`'1'`/`'0'`), else the installation's default, else stacked.
 *
 * @param {string|undefined} value the container's `data-stacked`
 * @return {boolean} true for one column
 */
export const stackedLayout = ( value ) => {
	if ( '1' === value || '0' === value ) {
		return '1' === value;
	}

	return false !== settings()?.stacked;
};

/**
 * Whether `win` is framed by a page of another origin. The sections' controls act without
 * a code, and a tag in a widget or template part gets no frame-refusing header
 * (`AccountShortcodes::guard_page()` sees the page's own content only), so a cross-origin
 * frame is refused here, wherever the tag sits. A same-origin frame (the Customizer
 * preview) is not.
 *
 * @param {Window} win the window the sections would render in
 * @return {boolean} true when the top window belongs to another origin
 */
export const framedByAnotherOrigin = ( win = window ) => {
	if ( win.top === win.self ) {
		return false;
	}

	try {
		return win.top.location.origin !== win.location.origin;
	} catch {
		// Reading another origin's location throws.
		return true;
	}
};
