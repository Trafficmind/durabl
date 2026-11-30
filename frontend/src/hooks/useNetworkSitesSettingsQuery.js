import { useQuery } from '@tanstack/react-query';
import { getNetworkSitesSettings } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * Whether the network runs on more than one host (`multiple_hosts`). A
 * panel-free read, shared by Origin protection and the Bot Detection log, which
 * both change what they show for a single-host network.
 */
export const useNetworkSitesSettingsQuery = () =>
	useQuery( {
		queryKey: queryKeys.networkSitesSettings(),
		queryFn: getNetworkSitesSettings,
	} );
