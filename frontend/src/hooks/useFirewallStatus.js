import { useQuery } from '@tanstack/react-query';
import { getFirewallStatus } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * `GET /firewall/status`: the readiness of the network's one firewall and where
 * protection runs (`edge`, `protection`, `local_pipeline_sites`). Shared by the
 * Dashboard score and the edge-settings tabs' notice. Network-scoped route —
 * mount it only on a screen that manages the network.
 *
 * @param {Object} [options] Extra `useQuery` options, e.g. `enabled`.
 */
export const useFirewallStatusQuery = ( options = {} ) =>
	useQuery( {
		...options,
		queryKey: queryKeys.firewallStatus(),
		queryFn: getFirewallStatus,
	} );
