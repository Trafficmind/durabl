import { __ } from 'lib/i18n';

import { rolesPayload, toMethodDraft } from './methodPolicyForm';

// `allow` accepts any counter, `reject-lower` refuses a non-zero counter that
// does not increase, `reject-lower-and-zero` also refuses one reset to zero.
export const SIGN_COUNT_REJECT_ZERO = 'reject-lower-and-zero';

export const SIGN_COUNT_OPTIONS = [
	{ value: 'allow', label: __( 'Off' ) },
	{ value: 'reject-lower', label: __( 'Strict (recommended)' ) },
	{ value: SIGN_COUNT_REJECT_ZERO, label: __( 'Strictest' ) },
];

/**
 * The hostname list as the textarea holds it — one per line — turned back into
 * the list the server stores: trimmed, blank lines dropped, repeats (compared
 * without case) kept once.
 *
 * @param {string} text
 * @return {string[]} hostnames
 */
export const parseHostnames = ( text ) => {
	const seen = new Set();
	return text
		.split( /\r?\n/ )
		.map( ( line ) => line.trim() )
		.filter( ( line ) => {
			const key = line.toLowerCase();
			if ( ! line || seen.has( key ) ) {
				return false;
			}
			seen.add( key );
			return true;
		} );
};

/**
 * @param {Object} data an available passkeys answer
 * @return {Object} the card's draft
 */
export const toPasskeysDraft = ( data ) => ( {
	...toMethodDraft( data ),
	rpIdOverride: data.rp_id_override,
	allowedHostnames: data.allowed_hostnames.join( '\n' ),
	signCountMode: data.sign_count_mode,
} );

/**
 * Field errors that hold the save back. Passkeys cannot be offered on no
 * hostname at all, so the list must not be empty while the method is on.
 *
 * @param {Object} draft
 * @return {{allowedHostnames: boolean}} true marks a field invalid
 */
export const passkeysErrors = ( draft ) => ( {
	allowedHostnames:
		!! draft?.enabled && ! parseHostnames( draft.allowedHostnames ).length,
} );

/**
 * Whether saving the draft can stop existing passkeys working: one is on file and
 * the passkey domain changes or a stored hostname is dropped. A credential is
 * bound to the domain it was registered under, and the browser does not offer it
 * on a hostname the site no longer accepts. A changed domain also clears every
 * account's "passkeys only" choice on the server.
 *
 * @param {Object} data  an available passkeys answer
 * @param {Object} draft
 * @return {boolean} true when the save should be confirmed first
 */
export const movesPasskeys = ( data, draft ) => {
	if ( ! data?.has_passkeys ) {
		return false;
	}
	const kept = parseHostnames( draft.allowedHostnames ).map( ( host ) =>
		host.toLowerCase()
	);
	return (
		draft.rpIdOverride.trim().toLowerCase() !==
			data.rp_id_override.toLowerCase() ||
		data.allowed_hostnames.some(
			( host ) => ! kept.includes( host.toLowerCase() )
		)
	);
};

/**
 * The PUT body. `enabled` is deliberately absent — the switch is a field of
 * `/login-security/settings`, saved through that route.
 *
 * @param {Object} data  an available passkeys answer
 * @param {Object} draft
 * @return {Object} the PUT body
 */
export const passkeysPayload = ( data, draft ) => ( {
	roles: rolesPayload( data, draft.roles ),
	rp_id_override: draft.rpIdOverride.trim(),
	allowed_hostnames: parseHostnames( draft.allowedHostnames ),
	sign_count_mode: draft.signCountMode,
} );
