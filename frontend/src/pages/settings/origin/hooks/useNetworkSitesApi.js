import { useQuery } from '@tanstack/react-query';
import { getNetworkSites } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * One page of the network's hosts with the panel's verdict on each.
 * @param root0
 * @param root0.page
 * @param root0.perPage
 * @param enabled
 */
export const useNetworkSitesQuery = ( { page, perPage }, enabled = true ) =>
	useQuery( {
		queryKey: queryKeys.networkSites( { page, perPage } ),
		queryFn: () => getNetworkSites( { page, perPage } ),
		enabled,
	} );
