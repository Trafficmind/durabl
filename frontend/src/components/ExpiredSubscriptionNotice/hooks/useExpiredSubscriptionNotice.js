import { useLicenseQuery } from 'hooks/useLicense';
import { canManageNetwork } from 'lib/networkScope';
import { resolveExpiredNoticeVisibility } from 'lib/subscriptionStatus';
import { domainBindingFrom } from 'lib/domainBinding';

const { adminUrls = {}, installationStatus = null } = window.durabl ?? {};
// The plan ended: the notice leads where one is bought again.
const plansUrl = adminUrls.plans ?? 'admin.php?page=durabl-plans';
// Read off the page's bootstrap, not the polled status query: this notice mounts on
// every admin page and must stay free of requests. A lapse is a standing state, so
// the value the page loaded with is current enough.
const { lapsed } = domainBindingFrom( installationStatus );

/**
 * Resolve whether the current site has a confirmed expired subscription.
 * The lifecycle state comes from the local heartbeat-backed license snapshot;
 * this global component never loads the remote account inventory. The visibility
 * decision itself is a pure function in `lib/subscriptionStatus`.
 *
 * A subsite administrator needs the notice — the lapse is why their screens are
 * locked — but not the action: only a network administrator can renew. Then
 * `plansUrl` is `null` and the component drops the link.
 *
 * `zoneStillDelegated` adds the one thing an expiry does not switch off: a zone
 * still bound (`lib/domainBinding` → `lapsed`) keeps answering for the domain wherever
 * its nameservers point to it — which is not known locally, so the line names the
 * link and makes the delegation conditional. It says so and points to the DNS page, where those records stay readable and
 * exportable, before the nameservers are changed. Only a network administrator can
 * act on it, so it follows the same reach as the link.
 */
export const useExpiredSubscriptionNotice = () => {
	const license = useLicenseQuery();
	const manages = canManageNetwork();

	return {
		visible: resolveExpiredNoticeVisibility( license ),
		plansUrl: manages ? plansUrl : null,
		zoneStillDelegated: manages && lapsed,
	};
};
