import { useScrollToHash } from 'hooks/useScrollToHash';
import { useSettingsDraft } from '../../../SettingsDraft';
import { useLoginSecuritySummaryQuery } from '../../../hooks/useLoginSecuritySettingsApi';
import { methodRows } from '../../../forms/methodPolicyForm';
import { enrolledShare } from '../../../forms/enrollmentView';
import { SIGN_IN_OVERVIEW_ANCHOR } from '../anchor';

const METHOD = { TWO_FACTOR: 'twoFactor', PASSKEYS: 'passkeys' };

/**
 * State of the Sign-in overview: one row per role with how many of its users use
 * each sign-in method and the role's policy for it. Both policies are fields of
 * the Settings draft, so a select edits the draft and the header saves it. A
 * method that is switched off keeps its select inert — its policy describes
 * nothing a sign-in uses.
 */
export const useSignInOverview = () => {
	const { ready, draft, sources, isSaving, setRolePolicy } =
		useSettingsDraft();
	const { data: summary } = useLoginSecuritySummaryQuery();
	const landing = useScrollToHash( SIGN_IN_OVERVIEW_ANCHOR, ready );

	const twoFactorRows = methodRows(
		sources.twoFactor,
		draft?.twoFactor?.roles
	);
	const passkeyRows = methodRows( sources.passkeys, draft?.passkeys?.roles );
	const passkeyByRole = new Map( passkeyRows.map( ( r ) => [ r.role, r ] ) );
	const twoFactorByRole = new Map(
		twoFactorRows.map( ( r ) => [ r.role, r ] )
	);

	// Both methods answer for the same roles; a role only one of them lists
	// still gets its row.
	const roles = [
		...twoFactorRows,
		...passkeyRows.filter( ( r ) => ! twoFactorByRole.has( r.role ) ),
	];

	// "N/M" for a role. The summary counts the roles users hold, so a role it
	// does not list has nobody; `null` roles mean a site too large to count them.
	const count = ( role, method ) => {
		if ( ! Array.isArray( summary?.roles ) ) {
			return enrolledShare( undefined, undefined );
		}
		const counted = summary.roles.find( ( row ) => row.role === role );
		return counted
			? enrolledShare( counted[ method ], counted.total_users )
			: enrolledShare( { available: true, active_users: 0 }, 0 );
	};

	const busy = ! ready || isSaving;
	const cell = ( row, method, summaryKey, enabled ) =>
		row && {
			...row,
			count: count( row.role, summaryKey ),
			disabled: busy || ! enabled,
			onChange: ( policy ) =>
				policy !== row.value &&
				setRolePolicy( method, row.role, policy ),
		};

	return {
		landingRef: landing.ref,
		landed: landing.landed,
		isLoading: ! ready,
		rows: roles.map( ( { role, title } ) => ( {
			role,
			title,
			twoFactor: cell(
				twoFactorByRole.get( role ),
				METHOD.TWO_FACTOR,
				'two_factor',
				Boolean( draft?.twoFactorEnabled )
			),
			passkeys: cell(
				passkeyByRole.get( role ),
				METHOD.PASSKEYS,
				'passkeys',
				Boolean( draft?.passkeysEnabled )
			),
		} ) ),
		// A passkey can only be added once signed in, so the sign-in gate does not
		// enforce a Required passkey policy (`MethodRequirement::enforceable()`).
		// The note only speaks while passkeys are on, as the card's own did.
		hasRequiredPasskeyRole:
			Boolean( draft?.passkeysEnabled ) &&
			passkeyRows.some( ( row ) => 'required' === row.value ),
	};
};
