import { useCurrentDomain } from 'hooks/useCurrentDomain';
import { useDomainBinding } from 'hooks/useDomainBinding';
import { useDomainAssignment } from '../../hooks/useDomainAssignment';
import { domainSetupFlags } from '../../hooks/domainSetupFlags';
import { proxyStateFrom } from '../../components/OriginProtection/originProtectionConfig';

/**
 * What the Origin protection tab needs from the domain: the host the manual
 * writes into its commands and whether the edge serves it.
 *
 * **Not behind the subscription, on purpose.** The rollback half is how an
 * operator reopens a server once the edge stops forwarding, and a lapsed plan —
 * or a disconnected account, which reads as never linked — must not take it
 * away. The tab therefore stays reachable in every binding state.
 *
 * Its reads are network-scoped (`/detect-proxy/origin-*`, `/network-sites`);
 * the Settings page is registered in the network admin only, so every screen
 * that shows this tab may read them.
 *
 * The proxy state is three-way (`proxyStateFrom()`), from the two tones
 * `domainSetupFlags()` derives from the cached assignment status.
 *
 * @return {{visible: boolean, proxyState: string, host: string}} the tab's state.
 */
export const useSettingsOrigin = () => {
	const {
		data,
		domain: zoneName,
		connectedHost,
		registered,
		isLoading,
	} = useCurrentDomain();
	const { lapsed } = useDomainBinding();
	const assignment = useDomainAssignment();
	const { syncStatusTone, proxyStatusTone } = domainSetupFlags( {
		registered,
		assignment,
	} );

	// The host that was connected, not the zone it was bound in (the two differ on
	// every third-level connect) — the same name General's Domain card shows.
	const bound = registered || ( lapsed && !! data?.zone_bound );

	return {
		visible: ! isLoading,
		proxyState: proxyStateFrom( {
			registered,
			syncTone: syncStatusTone,
			proxyTone: proxyStatusTone,
		} ),
		host: ( bound && connectedHost ) || zoneName,
	};
};
