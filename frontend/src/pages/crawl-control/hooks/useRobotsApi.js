import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getRobotsStatus, switchRobotsPolicy } from '@api';
import { queryKeys } from 'lib/queryKeys';

export const useRobotsStatusQuery = ( params ) => {
	return useQuery( {
		queryKey: queryKeys.robotsStatus(),
		queryFn: () => getRobotsStatus( params ),
	} );
};

export const useSwitchRobotsPolicyMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( params ) => switchRobotsPolicy( params ),
		onSuccess: () => {
			// Re-query both robots reads so the toggle position and the
			// availability table's status column reflect the backend truth.
			// The availability rows carry the policy in their `status` field
			// (a real HTTP code when unmanaged, a "trafficmind_managed"
			// sentinel while managed), so they go stale the moment the policy
			// changes — without this they keep the cached pre-toggle status.
			qc.invalidateQueries( {
				queryKey: queryKeys.robotsAvailabilityAll(),
			} );
			// Returned, so the save stays pending until the switch's own read
			// is back: the switch keeps its answer meanwhile
			// (`crawlEdgeConfiguration`'s `saving`).
			return qc.invalidateQueries( {
				queryKey: queryKeys.robotsStatus(),
			} );
		},
	} );
};
