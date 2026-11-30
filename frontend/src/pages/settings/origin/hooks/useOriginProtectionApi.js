import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getOriginLock, getOriginProtection, updateOriginLock } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * What the Origin Protection manual renders into its commands — the edge ranges
 * from the daily-synced preset cache and the WordPress folder
 * (`GET /detect-proxy/origin-protection`). Network-scoped, like the Settings
 * page, which is registered in the network admin only.
 */
export const useOriginProtectionQuery = () =>
	useQuery( {
		queryKey: queryKeys.originProtection(),
		queryFn: getOriginProtection,
	} );

export const useOriginLockQuery = () =>
	useQuery( {
		queryKey: queryKeys.originLock(),
		queryFn: getOriginLock,
	} );

// A refusal is a 200 carrying `refused`, so no success toast here: the card
// says what happened.
export const useUpdateOriginLockMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: updateOriginLock,
		onSuccess: ( data ) => {
			qc.setQueryData( queryKeys.originLock(), {
				...data,
				refused: null,
			} );
		},
	} );
};
