import {
	keepPreviousData,
	useMutation,
	useQuery,
	useQueryClient,
} from '@tanstack/react-query';
import {
	enableUserPasswordAuth,
	getLoginSecurityUsers,
	removeUserPasskeys,
	resetUserTwoFactor,
} from '@api';
import { ErrorKind, errorKind } from 'lib/apiError';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';

/**
 * The users tables of the 2FA and Passkeys tabs and the administrator's actions on
 * a row — TanStack wrappers only.
 */

/**
 * One page of users; the previous page stays on screen while the next loads.
 *
 * @param {{page: number, perPage: number}} params
 * @param {{enabled?: boolean}}             [options]
 */
export const useLoginSecurityUsersQuery = ( params, { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.loginSecurityUsers( params ),
		queryFn: () => getLoginSecurityUsers( params ),
		placeholderData: keepPreviousData,
		enabled,
	} );

// A refusal that says the row is out of date: the account changed or went away
// since the page was read.
const STALE_ROW_KINDS = [ ErrorKind.PRECONDITION, ErrorKind.NOT_FOUND ];

// An admin action changes what the table shows, so every page of it is re-read,
// and so are the Sign-in overview's counts. It is never on the administrator's
// own account, so their own Passkeys and 2FA cards are left alone. A refusal
// that found the row out of date re-reads the table too.
const useUserActionMutation = ( mutationFn, successToast ) => {
	const client = useQueryClient();
	const reread = ( keys ) =>
		Promise.all(
			keys.map( ( queryKey ) => client.invalidateQueries( { queryKey } ) )
		);

	return useMutation( {
		mutationFn,
		meta: { successToast },
		onSuccess: () =>
			reread( [
				queryKeys.loginSecurityUsersAll(),
				queryKeys.loginSecuritySummary(),
			] ),
		onError: ( error ) =>
			STALE_ROW_KINDS.includes( errorKind( error ) ) &&
			reread( [ queryKeys.loginSecurityUsersAll() ] ),
	} );
};

export const useResetUserTwoFactorMutation = () =>
	useUserActionMutation(
		resetUserTwoFactor,
		__( 'Two-factor authentication has been reset for the user' )
	);

export const useRemoveUserPasskeysMutation = () =>
	useUserActionMutation(
		removeUserPasskeys,
		__( 'The user’s passkeys have been removed' )
	);

export const useEnableUserPasswordAuthMutation = () =>
	useUserActionMutation(
		enableUserPasswordAuth,
		__( 'Password sign-in has been turned back on for the user' )
	);
