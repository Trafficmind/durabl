import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
	activateTwoFactor,
	beginTwoFactorSetup,
	disableTwoFactor,
	getTwoFactorStatus,
	regenerateTwoFactorRecoveryCodes,
	sendTwoFactorEmailCode,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { ErrorKind, errorKind } from 'lib/apiError';
import { __ } from 'lib/i18n';

export const useTwoFactorStatusQuery = () =>
	useQuery( {
		queryKey: queryKeys.twoFactorStatus(),
		queryFn: getTwoFactorStatus,
	} );

// A precondition refusal ("already enabled", "not enabled") means 2FA changed elsewhere:
// re-read the status instead of showing a stale one.
const useRefetchStatusOnPrecondition = () => {
	const qc = useQueryClient();

	return ( error ) => {
		if ( ErrorKind.PRECONDITION === errorKind( error ) ) {
			return Promise.all( [
				qc.invalidateQueries( {
					queryKey: queryKeys.twoFactorStatus(),
				} ),
				qc.invalidateQueries( { queryKey: queryKeys.passkeys() } ),
			] );
		}
	};
};

// The card's Continue: no field to put a refusal under, so it goes to the shared
// error toast, with the server's reason as its text.
export const useStartTwoFactorSetupMutation = () => {
	const onError = useRefetchStatusOnPrecondition();

	return useMutation( {
		mutationFn: beginTwoFactorSetup,
		meta: {
			errorToast: __(
				'Two-factor authentication setup could not be started'
			),
		},
		onError,
	} );
};

// Switching the method checks a code, so its refusal belongs under the code field.
export const useBeginTwoFactorSetupMutation = () => {
	const onError = useRefetchStatusOnPrecondition();

	return useMutation( {
		mutationFn: beginTwoFactorSetup,
		meta: { skipErrorToast: true },
		onError,
	} );
};

export const useSendTwoFactorEmailCodeMutation = () => {
	const onError = useRefetchStatusOnPrecondition();

	return useMutation( {
		mutationFn: sendTwoFactorEmailCode,
		meta: { skipErrorToast: true },
		onError,
	} );
};

// A wrong code is shown under the code field, not as a toast. Each answer carries the
// fresh status.
const useCodeMutation = ( mutationFn, changesEnrollment = false ) => {
	const qc = useQueryClient();
	const onError = useRefetchStatusOnPrecondition();

	return useMutation( {
		mutationFn,
		meta: { skipErrorToast: true },
		onError,
		onSuccess: ( data ) => {
			if ( data && 'boolean' === typeof data.enabled ) {
				// Backup codes are shown once and never cached.
				const status = { ...data };
				delete status.recovery_codes;
				qc.setQueryData( queryKeys.twoFactorStatus(), status );
			}
			// Turning 2FA on or off also changes the account's row in the
			// users tables and the Sign-in overview's counts.
			if ( changesEnrollment ) {
				return Promise.all(
					[
						queryKeys.passkeys(),
						queryKeys.loginSecurityUsersAll(),
						queryKeys.loginSecuritySummary(),
					].map( ( queryKey ) =>
						qc.invalidateQueries( { queryKey } )
					)
				);
			}
		},
	} );
};

export const useActivateTwoFactorMutation = () =>
	useCodeMutation( activateTwoFactor, true );

export const useDisableTwoFactorMutation = () =>
	useCodeMutation( disableTwoFactor, true );

export const useRegenerateRecoveryCodesMutation = () =>
	useCodeMutation( regenerateTwoFactorRecoveryCodes );
