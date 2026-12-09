import { FeatureKeys } from 'lib/featureKeys';
import { domainLinkHref } from 'components/DomainLinkNotice';
import { useFirewallStatusQuery } from 'hooks/useFirewallStatus';
import {
	useHeldByAnotherAccount,
	useLicenseQuery,
	useReconnectRequired,
} from 'hooks/useLicense';
import { reconnectUrl } from 'lib/installationState';

const { adminUrls = {} } = window.durabl ?? {};

/**
 * DDoS mitigation runs at the Trafficmind edge, so the protection is on once
 * the edge serves the site: `GET /firewall/status`'s `protection` reads `edge`.
 * Then the header says "Active"; otherwise it offers the way there. Neither
 * shows while the answers are pending, so a protected site never flashes the
 * offer.
 *
 * The way there depends on the plan. A plan with the `edge` capability already
 * pays for the protection: when the site is served locally (`local`) what is
 * missing is the domain setup, so the header leads to it (`finishUrl`,
 * Settings, like the other edge pages' "Finish domain setup"; null on a screen
 * that does not manage the network). Such a plan gets no button while the
 * status is `mixed` (the main site is at the edge, other sites of the network
 * are not: Settings has no step to finish there) or could not be read. Any
 * other plan is offered the purchase, also when the status read failed, on the
 * Plans page, where plans are bought — the same
 * target as `UpgradePremiumButton`. The URL is server-built
 * (`adminUrls.plans`), never assembled here; the literal is only the fallback
 * for a missing bootstrap. The page is network-admin only, which is what the
 * route requires. While the panel rejects the token the licence reads free
 * whatever the plan, so neither is offered: the header leads to the reconnect
 * (`reconnectHref`). Nor is the purchase while the plan is another account's.
 *
 * @return {{ enableUrl: string, active: boolean, offer: boolean, finishUrl: ?string, reconnectHref: ?string }} Header state.
 */
export const useDdosProtection = () => {
	const { data, isError } = useFirewallStatusQuery();
	const license = useLicenseQuery();
	const active = 'edge' === data?.protection;
	const known = undefined !== data?.protection;
	const pending = ! active && ( known || isError ) && ! license.isLoading;
	const edge = ( license.data?.features ?? [] ).includes( FeatureKeys.EDGE );
	const reconnect = useReconnectRequired();
	// Another account's key: that account changes the plan, so no purchase.
	const elsewhere = useHeldByAnotherAccount();

	return {
		enableUrl: adminUrls.plans ?? 'admin.php?page=durabl-plans',
		active,
		offer: pending && ! edge && ! reconnect && ! elsewhere,
		finishUrl:
			pending && edge && 'local' === data?.protection
				? domainLinkHref()
				: null,
		reconnectHref: pending && reconnect ? reconnectUrl() : null,
	};
};
