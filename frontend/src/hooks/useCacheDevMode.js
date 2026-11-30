import { useMutation, useQueryClient } from '@tanstack/react-query';
import { getCacheDevModeStatus, setCacheDevModeStatus } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { useGatedQuery } from 'hooks/useGatedQuery';

// Caching → Configuration's Development mode: behind the Caching plan gate,
// like the tab's other reads, so a locked page sends no request.
export const useCacheDevModeQuery = () =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.cacheDevMode(),
		queryFn: getCacheDevModeStatus,
	} );

export const useSetCacheDevModeMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( params ) => setCacheDevModeStatus( params ),
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.cacheDevMode(),
			} );
		},
	} );
};
