import { __, _n, sprintf } from 'lib/i18n';

import {
	COMPROMISED_PASSWORD_MODES,
	STRONG_PASSWORD_MODES,
} from '../hooks/settingsResponse';

/**
 * Brute Force Protection: the draft, the PUT body and the select options over
 * `GET`/`PUT /login-limit` (every field required, out-of-range refused).
 */

const ATTEMPTS = [ 3, 5, 10, 20, 50, 100 ];
const MINUTES = [ 15, 30, 60, 240, 720, 1440 ];

// Mirrors `LoginLimiter::MAX_BLOCKED_USERNAMES` / `MAX_BLOCKED_USERNAME_CHARS`:
// the route refuses a longer list or a longer name.
export const MAX_BLOCKED_USERNAMES = 200;
export const MAX_USERNAME_CHARS = 60;

// Mirrors `BlockMessage::MAX_CHARS`, counted in characters (code points) like the
// route's `mb_strlen()`.
export const MAX_BLOCK_MESSAGE_CHARS = 1000;

/**
 * A string's own `length` counts UTF-16 units and reads an emoji as two, so the
 * block message is measured in code points, the unit the route counts in.
 *
 * @param {string} text
 * @return {number} its length in characters
 */
export const characterCount = ( text ) => Array.from( text ?? '' ).length;

/**
 * Whether a typed name may be added: not blank, not too long, not already on
 * the list (compared without case, as the server folds them), and room left.
 *
 * @param {string}   input   what is typed
 * @param {string[]} blocked the names already on the list
 * @return {boolean} true when it can become a new chip
 */
export const canAddUsername = ( input, blocked ) => {
	const name = input.trim();
	return (
		'' !== name &&
		name.length <= MAX_USERNAME_CHARS &&
		blocked.length < MAX_BLOCKED_USERNAMES &&
		! blocked.some( ( b ) => b.toLowerCase() === name.toLowerCase() )
	);
};

// Usernames the dropdown suggests; any other can be typed.
const SUGGESTED_USERNAMES = [
	'admin',
	'administrator',
	'root',
	'test',
	'user',
];

// Both strings are translated before one is chosen: a ternary between two
// translation calls lets Terser fold them into one, and the extractor then
// loses both (see frontend/CLAUDE.md → i18n).
const minutesLabel = ( minutes ) => {
	const hours = sprintf(
		/* translators: %d: number of hours */
		_n( '%d hour', '%d hours', minutes / 60 ),
		minutes / 60
	);
	const inMinutes = sprintf(
		/* translators: %d: number of minutes */
		_n( '%d minute', '%d minutes', minutes ),
		minutes
	);
	return 0 === minutes % 60 ? hours : inMinutes;
};

// The preset values, plus the stored one when it is not among them, in order.
const withValue = ( presets, value ) =>
	Number.isInteger( value ) && ! presets.includes( value )
		? [ ...presets, value ].sort( ( a, b ) => a - b )
		: presets;

/**
 * @param {number} value the stored limit
 * @return {Array<{value: number, label: string}>} options for a limit select
 */
export const attemptOptions = ( value ) =>
	withValue( ATTEMPTS, value ).map( ( n ) => ( {
		value: n,
		label: String( n ),
	} ) );

/**
 * @param {number} value the stored window, in minutes
 * @return {Array<{value: number, label: string}>} options for a duration select
 */
export const minuteOptions = ( value ) =>
	withValue( MINUTES, value ).map( ( n ) => ( {
		value: n,
		label: minutesLabel( n ),
	} ) );

/**
 * @param {string[]} blocked the usernames already blocked
 * @return {Array<{value: string, label: string}>} suggestions plus every blocked name;
 *                                                 a suggestion already blocked in other
 *                                                 case is offered as stored, never twice
 */
export const usernameOptions = ( blocked ) => {
	const asBlocked = ( name ) =>
		blocked.find( ( b ) => b.toLowerCase() === name.toLowerCase() ) ?? name;
	return Array.from(
		new Set( [ ...SUGGESTED_USERNAMES.map( asBlocked ), ...blocked ] )
	).map( ( name ) => ( { value: name, label: name } ) );
};

/**
 * @param {Object} data the route's answer
 * @return {Object} the card's draft
 */
export const toBruteForceDraft = ( data ) => ( {
	enabled: data.enabled,
	maxAttempts: data.max_attempts,
	maxResets: data.max_resets,
	countWindowMinutes: data.count_window_minutes,
	lockoutMinutes: data.lockout_minutes,
	lockInvalidUsernames: data.lock_invalid_usernames,
	blockedUsernames: data.blocked_usernames,
	maskLoginErrors: data.mask_login_errors,
	preventUserEnumeration: data.prevent_user_enumeration,
	reserveAdminUsername: data.reserve_admin_username,
	disableApplicationPasswords: data.disable_application_passwords,
	blockMissingHeaders: data.block_missing_headers,
	checkPasswordsOnUpdate: data.check_passwords_on_update,
	blockCompromisedPasswords: data.block_compromised_passwords,
	enforceStrongPasswords: data.enforce_strong_passwords,
	checkCompromisedOnLogin: data.check_compromised_on_login,
	shareLoginFailures: data.share_login_failures,
	blockMessage: data.block_message,
	blockPageBranding: data.block_page_branding,
	alwaysShowLoginSecurity: data.always_show_login_security,
} );

/**
 * @param {Object} draft
 * @return {Object} the PUT body — every field
 */
export const bruteForcePayload = ( draft ) => ( {
	enabled: draft.enabled,
	max_attempts: draft.maxAttempts,
	max_resets: draft.maxResets,
	count_window_minutes: draft.countWindowMinutes,
	lockout_minutes: draft.lockoutMinutes,
	lock_invalid_usernames: draft.lockInvalidUsernames,
	blocked_usernames: draft.blockedUsernames,
	mask_login_errors: draft.maskLoginErrors,
	prevent_user_enumeration: draft.preventUserEnumeration,
	reserve_admin_username: draft.reserveAdminUsername,
	disable_application_passwords: draft.disableApplicationPasswords,
	block_missing_headers: draft.blockMissingHeaders,
	check_passwords_on_update: draft.checkPasswordsOnUpdate,
	block_compromised_passwords: draft.blockCompromisedPasswords,
	enforce_strong_passwords: draft.enforceStrongPasswords,
	check_compromised_on_login: draft.checkCompromisedOnLogin,
	share_login_failures: draft.shareLoginFailures,
	block_message: draft.blockMessage,
	block_page_branding: draft.blockPageBranding,
	always_show_login_security: draft.alwaysShowLoginSecurity,
} );

const COMPROMISED_LABELS = {
	off: __( 'Off' ),
	admins: __( 'For admins only' ),
	publishers: __( 'For users who can publish posts' ),
};

// "Block compromised passwords" and "Check passwords at sign-in": one option per
// stored mode, in route order.
export const COMPROMISED_OPTIONS = COMPROMISED_PASSWORD_MODES.map(
	( value ) => ( { value, label: COMPROMISED_LABELS[ value ] } )
);

const STRONG_LABELS = {
	off: __( 'Off' ),
	admins: __( 'Admins only' ),
	admins_publishers: __( 'Admins & publishers' ),
	all: __( 'All users' ),
};

// "Enforce strong passwords": one option per stored mode, in route order.
export const STRONG_PASSWORD_OPTIONS = STRONG_PASSWORD_MODES.map(
	( value ) => ( { value, label: STRONG_LABELS[ value ] } )
);
