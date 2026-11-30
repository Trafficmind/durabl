import { __ } from 'lib/i18n';

/**
 * The per-role policy of both sign-in methods: the draft, the rows the Sign-in
 * overview draws, and the payload. Everything here reads the
 * server's snapshot (`data`) and the card's own draft — never another card's.
 */

const POLICY = {
	DISABLED: 'disabled',
	OPTIONAL: 'optional',
	REQUIRED: 'required',
};

const POLICY_LABELS = {
	[ POLICY.DISABLED ]: __( 'Disabled' ),
	[ POLICY.OPTIONAL ]: __( 'Optional' ),
	[ POLICY.REQUIRED ]: __( 'Required' ),
};

/**
 * The editable half of a method's answer.
 *
 * @param {Object} data an available method answer
 * @return {{enabled: boolean, roles: Object<string, string>}} the draft
 */
export const toMethodDraft = ( data ) => ( {
	enabled: data.enabled,
	roles: Object.fromEntries(
		data.roles.map( ( row ) => [ row.role, row.policy ] )
	),
} );

/**
 * The fields the Sign-in overview draws for one method, one per role.
 *
 * @param {Object}      data  the method's answer
 * @param {Object|null} roles the draft's role → policy map
 * @return {Array<Object>} rows for `useSignInOverview()`
 */
export const methodRows = ( data, roles ) =>
	( data?.roles ?? [] ).map( ( row ) => ( {
		role: row.role,
		title: row.title,
		value: roles?.[ row.role ] ?? row.policy,
		options: row.allowed_policies.map( ( policy ) => ( {
			value: policy,
			label: POLICY_LABELS[ policy ] ?? policy,
		} ) ),
	} ) );

/**
 * The signed-in user's roles that the draft requires a method of while the
 * stored policy does not.
 *
 * @param {Object} data  an available method answer
 * @param {Object} roles the draft's role → policy map
 * @return {string[]} role slugs
 */
export const ownRolesNewlyRequired = ( data, roles ) =>
	data.current_user_roles.filter(
		( role ) =>
			POLICY.REQUIRED === roles?.[ role ] &&
			POLICY.REQUIRED !==
				data.roles.find( ( row ) => row.role === role )?.policy
	);

/**
 * The `roles` a save sends: the draft's policy for every role the server
 * answered for, the stored one where the draft holds none. Neither method locks
 * the other's roles; `locked_by` stays in the answer's shape and is always null.
 *
 * @param {Object} data  an available method answer
 * @param {Object} roles the draft's role → policy map
 * @return {Object<string, string>} role → policy
 */
export const rolesPayload = ( data, roles ) =>
	Object.fromEntries(
		data.roles.map( ( row ) => [
			row.role,
			roles[ row.role ] ?? row.policy,
		] )
	);
