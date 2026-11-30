/**
 * What the installation's 2FA switch means for this tab.
 *
 * It is the account's second fact, beside its own `enabled`: the two disagree exactly
 * in the case this file exists for — a factor on file that no sign-in is asking for.
 */

/**
 * The rows of "Your account is protected" that stay usable while the installation
 * asks for no second factor.
 *
 * **Leaving is always one of them**, mirroring `TwoFactorService::disable()`, which is
 * deliberately not gated on the switch: closing it strands an account holding a factor
 * no screen can clear. Changing the method and rotating the recovery codes are the
 * writes the routes refuse, so the card must not offer them. "Add a passkey" is
 * a passkey action: its own switch and role policy decide it, never 2FA's.
 */
export const ACTIONS_WHILE_OFF = [ 'disable', 'passkey' ];

/**
 * The rows that stay usable while the account's roles withdraw 2FA
 * (`MethodPolicy` `disabled`). The policy closes only `begin_setup()` — a new factor,
 * a switch of method, a move of the code address — so the factor on file keeps its
 * recovery codes and its way out.
 */
export const ACTIONS_WHILE_WITHDRAWN = [ 'codes', 'disable', 'passkey' ];

/**
 * Whether the installation offers 2FA at all.
 *
 * Strictly `false`: a status still in flight, one that failed, or one from a build
 * that does not report the field knows nothing about the switch, and reading absence
 * as "off" would disable the tab over a load error.
 *
 * @param {Object|undefined} status the `GET /two-factor` answer
 * @return {boolean} true while the installation offers 2FA or has not said otherwise
 */
export const twoFactorFeatureEnabled = ( status ) =>
	false !== status?.feature_enabled;

/**
 * Whether one of the protected card's actions may be used.
 *
 * @param {string}  key             the row's key
 * @param {boolean} featureEnabled  from {@link twoFactorFeatureEnabled}
 * @param {boolean} [roleWithdrawn] the account's roles withdraw 2FA
 * @return {boolean} true when the row's button must be inert
 */
export const twoFactorActionDisabled = (
	key,
	featureEnabled,
	roleWithdrawn = false
) =>
	( ! featureEnabled && ! ACTIONS_WHILE_OFF.includes( key ) ) ||
	( roleWithdrawn && ! ACTIONS_WHILE_WITHDRAWN.includes( key ) );
