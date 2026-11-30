import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getLockout, updateLockout } from '@api';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';

/**
 * Data hooks for the visitor lockout: the header's Maintenance Mode panel and
 * the Settings tab's Maintenance mode page card.
 */
export const useLockoutQuery = () =>
	useQuery( {
		queryKey: queryKeys.toolsLockout(),
		queryFn: getLockout,
	} );

const useLockoutMutation = ( meta ) => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: updateLockout,
		onSuccess: ( data ) =>
			queryClient.setQueryData( queryKeys.toolsLockout(), data ),
		meta,
	} );
};

export const useSaveLockoutMessageMutation = () =>
	useLockoutMutation( { successToast: __( 'Changes saved' ) } );

// A switch: saved quietly, like every other one.
export const useSetLockoutMutation = () => useLockoutMutation( undefined );
