import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
	beginPasskeyRegistration,
	completePasskeyRegistration,
	deletePasskey,
	getPasskeys,
	renamePasskey,
	setPasskeyPasswordAuth,
} from '@api';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';
import { isSecondFactorError } from '../passkeys/passkeyView';

/**
 * Every server call the Passkeys tab makes — TanStack wrappers only, no derivation.
 *
 * The registration is two mutations rather than one: the authenticator prompt sits
 * between them, in the browser, and only the person in front of it decides how long
 * that takes. Wrapping both in one hook would mean holding a mutation open across a
 * dialog the page cannot cancel.
 */

// A change to the account's own passkeys also changes its row in the users
// tables, the Sign-in overview's counts and the To do card's passkey task.
const invalidateEnrollment = ( client ) =>
	Promise.all(
		[
			queryKeys.passkeys(),
			queryKeys.twoFactorStatus(),
			queryKeys.loginSecurityUsersAll(),
			queryKeys.loginSecuritySummary(),
			queryKeys.loginSecurityTodo(),
		].map( ( queryKey ) => client.invalidateQueries( { queryKey } ) )
	);

export const usePasskeysQuery = () =>
	useQuery( {
		queryKey: queryKeys.passkeys(),
		queryFn: getPasskeys,
	} );

/**
 * Mints the challenge. Invalidates nothing — the list has not changed yet. A refusal of
 * the second factor is shown under the dialog's code field, not as a toast.
 */
export const useBeginPasskeyRegistrationMutation = () =>
	useMutation( {
		mutationFn: ( { label, factorCode } ) =>
			beginPasskeyRegistration( label, factorCode ),
		meta: { skipErrorToast: isSecondFactorError },
	} );

export const useCompletePasskeyRegistrationMutation = () => {
	const client = useQueryClient();

	return useMutation( {
		mutationFn: ( payload ) => completePasskeyRegistration( payload ),
		meta: { successToast: __( 'Passkey added' ) },
		onSuccess: () => invalidateEnrollment( client ),
	} );
};

export const useDeletePasskeyMutation = () => {
	const client = useQueryClient();

	return useMutation( {
		mutationFn: ( id ) => deletePasskey( id ),
		meta: { successToast: __( 'Passkey removed' ) },
		onSuccess: () => invalidateEnrollment( client ),
	} );
};

export const useRenamePasskeyMutation = () => {
	const client = useQueryClient();

	return useMutation( {
		mutationFn: ( { id, label } ) => renamePasskey( id, label ),
		meta: { successToast: __( 'Passkey renamed' ) },
		onSuccess: () =>
			client.invalidateQueries( { queryKey: queryKeys.passkeys() } ),
	} );
};

export const useSetPasswordAuthMutation = () => {
	const client = useQueryClient();

	return useMutation( {
		mutationFn: ( enabled ) => setPasskeyPasswordAuth( enabled ),
		meta: { successToast: __( 'Sign-in method saved' ) },
		// The users tables show the account's password backup too.
		onSuccess: () =>
			Promise.all(
				[ queryKeys.passkeys(), queryKeys.loginSecurityUsersAll() ].map(
					( queryKey ) => client.invalidateQueries( { queryKey } )
				)
			),
	} );
};
