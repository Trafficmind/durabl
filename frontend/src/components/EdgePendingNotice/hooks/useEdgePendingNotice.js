import { useFirewallStatusQuery } from 'hooks/useFirewallStatus';
import { useDomainNotLinked } from 'hooks/usePageErrors';
import { canManageNetwork } from 'lib/networkScope';
import { edgeSettingsNotice } from 'lib/pendingEdge';

/**
 * The edge-settings notice for this screen, or null. Reads `GET /firewall/status`
 * — `LocalPipelineSites`' answer, the same one the WAF banner, the Dashboard
 * score and the status strip give — never the serving blog's own domain status,
 * which on the network admin is the main site's.
 *
 * The route is the network administrator's, and so is every tab this is mounted
 * on; the read is still skipped on any other screen, so a misplaced mount cannot
 * turn into a refused request. A failed or pending read shows nothing: the page's
 * own error banner reports a failure, and a notice is not one.
 *
 * Nothing either while the page's own reads say no domain is linked
 * (`useDomainNotLinked()`, which puts `DomainLinkNotice` above it): the two
 * describe consecutive steps and can only both be true for the length of one
 * poll — a link or unlink made in another tab, the firewall status being polled
 * while the page's reads are not — so the earlier step, which those reads have
 * just confirmed, is the one shown.
 *
 * Polled for `useWafEnforcementQuery`'s reason: the state behind it (a domain
 * finishing its DNS setup, a host leaving the edge) moves without the page doing
 * anything, and the app default is `refetchOnWindowFocus: false`, so a settings
 * tab left open would otherwise keep a stale notice for as long as it stayed open.
 * The interval is this observer's own — the Dashboard reading the same key is not
 * polled — and costs at most one panel call per five minutes on a proxied network
 * (`OWASPSettingsService::configured_mode()`'s cache).
 */
export const useEdgePendingNotice = () => {
	const { data } = useFirewallStatusQuery( {
		enabled: canManageNetwork(),
		refetchInterval: 60000,
	} );
	const domainNotLinked = useDomainNotLinked();

	return domainNotLinked ? null : edgeSettingsNotice( data );
};
