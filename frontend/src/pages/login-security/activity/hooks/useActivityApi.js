import {
	keepPreviousData,
	useMutation,
	useQuery,
	useQueryClient,
} from '@tanstack/react-query';
import {
	deleteLoginLockout,
	endAllLoginSessions,
	endLoginSession,
	getLoginAttempts,
	getLoginLockouts,
	getLoginSessions,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

// Server-paged list. Returns the `{ data, total, pages }` envelope. Keeps the
// previous page's rows visible while the next page loads so the table doesn't
// flash empty on paging. No `status` asks for every attempt.
export const useLoginAttemptsQuery = ( params ) =>
	useQuery( {
		queryKey: queryKeys.loginAttempts( params ),
		queryFn: async () => {
			const result = await getLoginAttempts( params );
			if ( ! result || ! Array.isArray( result.data ) ) {
				throw {
					code: 'invalid_login_attempts_response',
					message: __( 'Unexpected server response' ),
				};
			}
			return result;
		},
		placeholderData: keepPreviousData,
	} );

// The clients locked out right now, longest-locked first. A malformed answer
// throws rather than reading as "nobody is blocked".
export const useLoginLockoutsQuery = () =>
	useQuery( {
		queryKey: queryKeys.loginLockouts(),
		queryFn: async () => {
			const result = await getLoginLockouts();
			if ( ! result || ! Array.isArray( result.lockouts ) ) {
				throw {
					code: 'invalid_login_lockouts_response',
					message: __( 'Unexpected server response' ),
				};
			}
			return result.lockouts;
		},
	} );

// Lift one lockout. The list is refetched either way: a 404 means the lock had
// already ended or been lifted, and the row should go in that case too.
export const useUnlockLoginLockoutMutation = () => {
	const client = useQueryClient();

	return useMutation( {
		mutationFn: ( subject ) => deleteLoginLockout( subject ),
		meta: { successToast: __( 'Lockout lifted' ) },
		onSettled: () =>
			client.invalidateQueries( { queryKey: queryKeys.loginLockouts() } ),
	} );
};

// One page of the open sessions, the most recently active first. A malformed
// answer throws rather than reading as "nobody is signed in"; the previous page
// stays on screen while the next one loads.
export const useLoginSessionsQuery = ( params ) =>
	useQuery( {
		queryKey: queryKeys.loginSessions( params ),
		queryFn: async () => {
			const result = await getLoginSessions( params );
			if ( ! result || ! Array.isArray( result.data ) ) {
				throw {
					code: 'invalid_login_sessions_response',
					message: __( 'Unexpected server response' ),
				};
			}
			return result;
		},
		placeholderData: keepPreviousData,
	} );

// End one session. The list is read again either way: a 404 means the session
// had already ended, and its row should go in that case too.
export const useEndLoginSessionMutation = () => {
	const client = useQueryClient();

	return useMutation( {
		mutationFn: ( session ) => endLoginSession( session ),
		meta: { successToast: __( 'Session ended' ) },
		onSettled: () =>
			client.invalidateQueries( {
				queryKey: queryKeys.loginSessionsAll(),
			} ),
	} );
};

// "Log out all users" ends every session but the caller's current one, batch
// after batch until the server has reached every account; the mutation stays
// pending for the whole run. The success toast is the caller's, since it reads
// the summed counts; a failed batch rejects with `partial`, what the earlier
// batches ended. The list is read again either way.
export const useLogOutAllUsersMutation = () => {
	const client = useQueryClient();

	return useMutation( {
		mutationFn: () => endAllLoginSessions(),
		onSettled: () =>
			client.invalidateQueries( {
				queryKey: queryKeys.loginSessionsAll(),
			} ),
	} );
};
