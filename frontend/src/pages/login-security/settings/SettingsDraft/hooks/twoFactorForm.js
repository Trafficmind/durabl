import { rolesPayload, toMethodDraft } from '../../forms/methodPolicyForm';

/**
 * @param {Object} data an available two-factor answer
 * @return {Object} the card's draft
 */
export const toTwoFactorDraft = ( data ) => ( {
	...toMethodDraft( data ),
	rememberDevice: data.remember_device,
	xmlrpcRequires2fa: data.xmlrpc_requires_2fa,
} );

/**
 * The PUT body. `enabled` is deliberately absent — the switch is a field of
 * `/login-security/settings`, saved through that route.
 *
 * @param {Object} data  an available two-factor answer
 * @param {Object} draft
 * @return {Object} the PUT body
 */
export const twoFactorPayload = ( data, draft ) => ( {
	roles: rolesPayload( data, draft.roles ),
	remember_device: draft.rememberDevice,
	xmlrpc_requires_2fa: draft.xmlrpcRequires2fa,
} );
