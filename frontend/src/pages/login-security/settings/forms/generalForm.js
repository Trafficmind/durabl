/**
 * General's own draft and the cross-card facts it shows. Which roles are
 * Required comes only from the server's `required_roles` — derived from the
 * stored Passkeys/2FA policies — never from what those cards are editing.
 */

export const GRACE_BOUNDS = { min: 0, max: 99 };

/**
 * @param {Object} data an available General answer
 * @return {Object} the card's draft (the number and the list as their inputs hold them)
 */
export const toGeneralDraft = ( data ) => ( {
	gracePeriodDays: String( data.grace_period_days ),
	allowlist: data.allowlist.join( '\n' ),
	xmlrpcAuthDisabled: data.xmlrpc_auth_disabled,
	lastLoginColumn: data.last_login_column,
	newDeviceAlert: data.new_device_alert,
} );

/**
 * @param {string} raw the grace period field
 * @return {boolean} true for a whole number of days within {@link GRACE_BOUNDS}
 */
export const isValidGrace = ( raw ) =>
	/^\d+$/.test( String( raw ) ) &&
	Number( raw ) >= GRACE_BOUNDS.min &&
	Number( raw ) <= GRACE_BOUNDS.max;

/**
 * The allowlist textarea as the list the server stores: trimmed, blank lines
 * dropped, repeats kept once. The format (IP or CIDR) is the server's to check.
 *
 * @param {string} text
 * @return {string[]} entries
 */
// `Array.from()` rather than `[ ...new Set() ]`: wp-cli's make-pot parser
// (Peast) fails on that spread once Terser inlines it, and a file it cannot
// parse loses every translatable string in the bundle.
export const parseAllowlist = ( text ) =>
	Array.from(
		new Set(
			text
				.split( /\r?\n/ )
				.map( ( line ) => line.trim() )
				.filter( Boolean )
		)
	);

/**
 * @param {Object} draft
 * @return {Object} the PUT body
 */
export const generalPayload = ( draft ) => ( {
	grace_period_days: Number( draft.gracePeriodDays ),
	allowlist: parseAllowlist( draft.allowlist ),
	xmlrpc_auth_disabled: draft.xmlrpcAuthDisabled,
	last_login_column: draft.lastLoginColumn,
	new_device_alert: draft.newDeviceAlert,
} );

/**
 * The roles a reminder can be sent to: every role Required under either
 * method, once each.
 *
 * @param {Object} requiredRoles `{ passkeys, two_factor }` from the server
 * @param {Object} titles        role slug → name
 * @return {Array<{value: string, label: string}>} options for the role select
 */
export const notificationRoles = ( requiredRoles, titles ) =>
	Array.from(
		new Set( [
			...( requiredRoles?.passkeys ?? [] ),
			...( requiredRoles?.two_factor ?? [] ),
		] )
	).map( ( role ) => ( { value: role, label: titles?.[ role ] ?? role } ) );
