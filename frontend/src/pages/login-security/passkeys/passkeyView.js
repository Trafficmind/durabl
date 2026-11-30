import { __, formatRelativeTime, sprintf } from 'lib/i18n';

import {
	methodWithdrawn,
	REQUIRED_METHOD,
	requirementPanel,
} from '../accountPolicy';

/**
 * Pure derivations for the Passkeys tab — everything its business hooks compute
 * from the listing, kept out of the hooks so it can be tested without rendering.
 */

/**
 * The account as one `GET /login-security/passkeys` answer describes it.
 *
 * A read that failed is a third state, not an empty account: `loaded` is false, so
 * the limit is unknown and nothing may be enforced against it.
 *
 * @param {Object}  data            The listing, or undefined while it is unread.
 * @param {Object}  query
 * @param {boolean} query.isLoading
 * @param {boolean} query.isError
 * @return {{passkeys: Array, limit: number, featureEnabled: boolean, passwordAuth: boolean, roleWithdrawn: boolean, requirement: ?Object, loaded: boolean}} The snapshot.
 */
export const passkeyAccountFrom = ( data, { isLoading, isError } ) => ( {
	passkeys: data?.passkeys ?? [],
	limit: data?.limit ?? 0,
	// Defaults to on so the form does not flicker shut while the listing is in
	// flight; the server refuses a registration either way, so the optimistic read
	// costs nothing.
	featureEnabled: data?.enabled ?? true,
	// The preference the account chose, not the answer the login form obeys: the
	// two differ exactly while no credential is left, and the card is hidden there.
	passwordAuth: data?.password_auth?.preference ?? true,
	// The role policy closes registration only; what is on file stays listable and
	// removable (`MethodPolicy`). Strict, like the switch above: an unread answer
	// takes nothing away.
	roleWithdrawn: methodWithdrawn( data ),
	requirement: data?.requirement ?? null,
	loaded: ! isLoading && ! isError,
} );

/**
 * Which glyph a row gets, from the transports the **browser** reported at
 * registration — the only device signal stored. It says how the credential is
 * reached, not what made it: naming the model ("iPhone", "1Password") would need the
 * authenticator's AAGUID off the attestation statement, which nothing here keeps.
 * So this is a hint, and the name next to it is the person's own.
 *
 * @param {string[]} transports As the listing reports them.
 * @return {'phone'|'device'|'key'} The device kind.
 */
export const passkeyDeviceKind = ( transports = [] ) => {
	if ( transports.includes( 'hybrid' ) ) {
		return 'phone';
	}

	return transports.includes( 'internal' ) ? 'device' : 'key';
};

/**
 * The row's second line: "Added … · Last used …".
 *
 * Timestamps arrive as the backend stores them — UTC, `Y-m-d H:i:s` — which a bare
 * `new Date()` would read as local time. `formatRelativeTime()` is the one reader
 * that gets the instant right, and the gap is what the design shows: a passkey's
 * dates matter as "recently" or "a while ago", never to the second.
 *
 * @param {Object} passkey One row as the listing reports it.
 * @return {string} The usage line.
 */
export const passkeyUsageLine = ( passkey ) =>
	passkey.last_used_at
		? sprintf(
				/* translators: 1: when the passkey was added; 2: when it was last used. */
				__( 'Added %1$s · Last used %2$s' ),
				formatRelativeTime( passkey.created_at ),
				formatRelativeTime( passkey.last_used_at )
		  )
		: sprintf(
				/* translators: %s: when the passkey was added. */
				__( 'Added %s · Not used yet' ),
				formatRelativeTime( passkey.created_at )
		  );

/**
 * Whether a passkey can be registered right now, and if not, why.
 *
 * One reason at a time, most specific first: the installation's own switch comes
 * before the browser (a browser that supports passkeys is beside the point on a site
 * that does not offer them), and a browser that cannot do this at all makes the
 * ceiling irrelevant. An unread listing blocks without a reason — there is no limit
 * to enforce yet, and a sentence about one would be a guess.
 *
 * @param {Object}  account            From `passkeyAccountFrom()`.
 * @param {?string} browserUnavailable `lib/webauthn`'s `unavailableReason()`.
 * @return {{blocked: boolean, notice: string}} The verdict.
 */
export const addPasskeyAvailability = ( account, browserUnavailable ) => {
	// No reason to give: the control is not offered at all (`showsAddPasskey()`).
	if ( account.roleWithdrawn ) {
		return { blocked: true, notice: '' };
	}

	const unavailable = ! account.featureEnabled
		? __( 'Passkeys are turned off for this site' )
		: browserUnavailable || '';
	const limitReached =
		account.loaded && account.passkeys.length >= account.limit;

	return {
		blocked: '' !== unavailable || limitReached || ! account.loaded,
		notice:
			unavailable ||
			( limitReached
				? sprintf(
						/* translators: %d: the number of passkeys one account may keep. */
						__(
							'You already have the maximum of %d passkeys. Remove one before adding another.'
						),
						account.limit
				  )
				: '' ),
	};
};

/**
 * Whether to say that the installation offers no passkeys.
 *
 * Strictly `false`, and only once the listing has landed: a read in flight or one
 * that failed knows nothing about the switch, and `featureEnabled` optimistically
 * defaults to on there — a notice built on that default would announce a state
 * nothing has confirmed.
 *
 * @param {Object} account From `passkeyAccountFrom()`.
 * @return {boolean} Whether to show the feature-off notice.
 */
export const showsFeatureOffNotice = ( account ) =>
	account.loaded && false === account.featureEnabled;

/**
 * The sign-in preference is only offered once the account holds a credential: with
 * none, "passkeys only" is a choice with nothing behind it — the server refuses it
 * and would go on letting the password through. Withheld too while the installation
 * offers no passkeys, since the login form would not obey it.
 *
 * @param {Object} account From `passkeyAccountFrom()`.
 * @return {boolean} Whether to show the Sign-in preference card.
 */
export const showsSignInPreference = ( account ) =>
	account.loaded && account.featureEnabled && account.passkeys.length > 0;

/**
 * Whether "Add passkey" is offered. Not while the account's roles withdraw passkeys —
 * the route refuses a registration there, so the control is left out rather than
 * shown inert, while the list keeps rename and remove.
 *
 * @param {Object} account From `passkeyAccountFrom()`.
 * @return {boolean} Whether to render the add control.
 */
export const showsAddPasskey = ( account ) => ! account.roleWithdrawn;

// What replaces "Add passkey" on a page whose host cannot run a ceremony, by whether
// the viewer may change the settings that decide it. Looked up rather than chosen by a
// ternary: the extractor reads the minified bundle, where a folded choice between two
// `__()` calls loses both strings.
const HOST_NOTICE = {
	viewer: () => __( 'Passkeys cannot be added on this site address' ),
	manager: ( host ) =>
		sprintf(
			/* translators: %s: the host name of the page being viewed. */
			__(
				'Passkeys cannot be added on %s. Add it to the allowed passkey hostnames in Login Security settings, under a passkey credential domain that covers it.'
			),
			host
		),
};

/**
 * Why "Add passkey" cannot be offered on this page's host, or '' where it can.
 *
 * A passkey belongs to the relying party, and the browser runs a ceremony only on a
 * host under it that the installation allows; a front-end page on another host
 * (`www` vs. the apex, a mapped domain) can list and remove what is on file but never
 * add. The viewer who may change the settings is also told what to change.
 *
 * @param {boolean} offered   whether this host can run a ceremony
 * @param {string}  host      the page's host name
 * @param {boolean} canManage whether the viewer may change Login Security settings
 * @return {string} the reason, or ''
 */
export const passkeyHostNotice = ( offered, host, canManage ) => {
	if ( offered ) {
		return '';
	}

	return HOST_NOTICE[ canManage ? 'manager' : 'viewer' ]( host );
};

/**
 * Whether the list offers to open the settings in place of "Add passkey": the
 * account's roles withdraw passkeys, nothing is on file, and the viewer may change it.
 *
 * @param {Object}  account   From `passkeyAccountFrom()`.
 * @param {boolean} canManage Whether a settings action exists for this viewer.
 * @return {boolean} Whether to render the settings action.
 */
export const showsManageSettings = ( account, canManage ) =>
	canManage &&
	account.roleWithdrawn &&
	account.loaded &&
	0 === account.passkeys.length;

/**
 * Which empty-state sentence the list shows: `loading`, `withdrawn` (the role offers
 * no passkeys and none is on file) or `empty`.
 *
 * @param {Object}  account   From `passkeyAccountFrom()`.
 * @param {boolean} isLoading Whether the listing is still in flight.
 * @return {'loading'|'withdrawn'|'empty'} The key of the sentence.
 */
export const passkeyListEmptyKey = ( account, isLoading ) => {
	if ( isLoading ) {
		return 'loading';
	}

	return account.roleWithdrawn ? 'withdrawn' : 'empty';
};

/**
 * The requirement panel for this tab, or null — see `requirementPanel()`.
 *
 * @param {Object} account From `passkeyAccountFrom()`.
 * @return {?Object} The panel.
 */
export const passkeyRequirementPanel = ( account ) =>
	requirementPanel( account.requirement, REQUIRED_METHOD.PASSKEYS );

/**
 * Whether a refusal of "Add passkey" belongs under its code field rather than in a
 * toast: the second factor was missing (`passkey_factor_required`) or not accepted (the
 * two-factor service's own `two_factor_*` answers — a wrong code, a lockout).
 *
 * @param {Object} error The REST error.
 * @return {boolean} Whether the code step should show it.
 */
export const isSecondFactorError = ( error ) => {
	const code = String( error?.code ?? '' );

	return (
		'passkey_factor_required' === code || code.startsWith( 'two_factor_' )
	);
};
