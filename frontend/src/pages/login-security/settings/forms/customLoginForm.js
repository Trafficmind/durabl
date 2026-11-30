import { __ } from 'lib/i18n';

/**
 * Custom login URL: the draft the Settings bar saves (the switch, what the old
 * addresses answer and the redirect target), its PUT body, and the checks the
 * card makes before the server does. The two paths are not in the draft: each
 * is saved by its own button.
 */

// Mirrors CustomLoginSettings::MAX_PATH_CHARS and PATH_PATTERN.
export const MAX_PATH_CHARS = 64;
const PATH_PATTERN = /^[a-z0-9]+(?:[-_][a-z0-9]+)*$/;

// Mirrors CustomLoginSettings::MAX_REDIRECT_URL_CHARS.
const MAX_REDIRECT_URL_CHARS = 2048;

export const OLD_ADDRESS_OPTIONS = [
	{ value: 'not_found', label: __( 'Show a 404 page' ) },
	{ value: 'home', label: __( 'Redirect to the homepage' ) },
	{ value: 'redirect', label: __( 'Redirect to a custom URL' ) },
];

export const toCustomLoginDraft = ( data ) => ( {
	enabled: data.enabled,
	behavior: data.old_address_behavior,
	redirectUrl: data.redirect_url,
} );

// The redirect target goes only with the behavior that uses it: the server
// refuses the whole save on an invalid URL, and the field is disabled and not
// checked under the other behaviors. Left out, the stored URL stays.
export const customLoginPayload = ( draft ) => ( {
	enabled: draft.enabled,
	old_address_behavior: draft.behavior,
	...( 'redirect' === draft.behavior && {
		redirect_url: draft.redirectUrl.trim(),
	} ),
} );

/**
 * A path as the server stores it (CustomLoginSettings::normalize_path()):
 * surrounding spaces and slashes dropped, lowercased. Any other whitespace is
 * kept, so the pattern refuses it.
 *
 * @param {string} value what was typed
 * @return {string} the path
 */
export const normalizePath = ( value ) =>
	String( value ?? '' )
		.replace( /^[ /]+|[ /]+$/g, '' )
		.toLowerCase();

/**
 * Whether a typed path has a form the server can accept; the empty path clears
 * the setting. Reserved and taken addresses are the server's to refuse.
 *
 * @param {string} value what was typed
 * @return {boolean} whether to send it
 */
export const isValidPath = ( value ) => {
	const path = normalizePath( value );
	return (
		'' === path ||
		( path.length <= MAX_PATH_CHARS && PATH_PATTERN.test( path ) )
	);
};

/**
 * Whether a redirect target is an absolute http(s) URL that does not lead back
 * to an address the move closes (CustomLoginSettings::valid_redirect_url()).
 * The server alone refuses a target naming a custom path on this site's hosts,
 * and `wp-activate.php` on a single site: the draft holds neither the paths nor
 * the hosts.
 *
 * @param {string} value the typed URL
 * @return {boolean} whether the server would accept it
 */
export const isValidRedirectUrl = ( value ) => {
	const url = String( value ?? '' ).trim();
	if ( '' === url || url.length > MAX_REDIRECT_URL_CHARS ) {
		return false;
	}
	let parsed;
	try {
		parsed = new URL( url );
	} catch ( e ) {
		return false;
	}
	if (
		! [ 'http:', 'https:' ].includes( parsed.protocol ) ||
		'' === parsed.hostname
	) {
		return false;
	}
	let path;
	try {
		path = decodeURIComponent( parsed.pathname ).toLowerCase();
	} catch ( e ) {
		path = parsed.pathname.toLowerCase();
	}
	return (
		! path.includes( 'wp-login.php' ) &&
		! path.includes( 'wp-signup.php' ) &&
		! path.includes( 'wp-register.php' ) &&
		! `${ path }/`.includes( '/wp-admin/' )
	);
};

/**
 * Whether the draft's redirect target holds the save back: it is needed only
 * while the old addresses redirect to it.
 *
 * @param {Object} draft the custom login draft
 * @return {boolean} whether the field is invalid
 */
export const redirectUrlInvalid = ( draft ) =>
	'redirect' === draft.behavior && ! isValidRedirectUrl( draft.redirectUrl );
