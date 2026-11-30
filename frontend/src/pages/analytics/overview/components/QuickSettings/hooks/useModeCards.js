import {
	useUnderAttackQuery,
	useUpdateUnderAttackMutation,
	useDevModeQuery,
	useUpdateDevModeMutation,
} from '../../../hooks/useOverviewApi';
import { PAGE_GATES } from 'lib/pageGates';
import { pendingEdgeNote } from 'lib/pendingEdge';
import { useGate } from 'hooks/useFeatureGate';
import { useWafEnforcementQuery } from 'hooks/useWafEnforcement';

const { adminUrls = {} } = window.durabl ?? {};

/**
 * Analytics Quick settings business logic (Under Attack Mode, Development Mode, DNS records link). Under Attack Mode is the global
 * challenge toggle; Development Mode is the cache dev-mode toggle (remote —
 * unavailable until a domain is connected, so its toggle is disabled then).
 * "Manage" links to the DNS page.
 *
 * Development Mode is mounted only under the Caching page's gate
 * (`PAGE_GATES.caching`, the entitlement `CachingController` requires): on a
 * plan without it the row links to the Caching page instead
 * (`developmentModeLocked`, `cachingUrl`), whose upsell names what is missing,
 * and the dev-mode read — which could only answer 402 — is not made. DNS
 * Shield's link is the same pattern and always shown.
 *
 * Under Attack Mode writes the zone's value once a zone is bound. The local
 * firewall follows it only once the local set has moved to the zone; until then
 * — and always on an installation of several networks, which keeps no local copy
 * — the row says the value applies once the domain is proxied
 * (`underAttackNote`, `lib/pendingEdge`).
 *
 * All three act on the shared edge zone, so the page mounts this only for a user
 * who may change it (see AnalyticsOverview).
 */
export const useModeCards = () => {
	const underAttackQuery = useUnderAttackQuery();
	const updateUnderAttack = useUpdateUnderAttackMutation();
	// Passive: the license is seeded from the page bootstrap, and this panel is
	// not the page that owns its refresh.
	const cachingGate = useGate( PAGE_GATES.caching.requires, {
		passive: true,
	} );
	const devModeQuery = useDevModeQuery( { enabled: cachingGate.unlocked } );
	const updateDevMode = useUpdateDevModeMutation();
	const { data: enforcement } = useWafEnforcementQuery();

	const underAttack = underAttackQuery.data?.enabled ?? false;
	const developmentMode = devModeQuery.data?.data?.status ?? false;

	return {
		underAttack,
		underAttackNote: pendingEdgeNote( enforcement ),
		// No answer yet (loading or a failed read): the switch shows the Toggle's
		// neutral state instead of a plausible value.
		underAttackUnknown: undefined === underAttackQuery.data,
		toggleUnderAttack: () => updateUnderAttack.mutate( ! underAttack ),
		// Disabled while loading/pending or when the feature is unavailable.
		underAttackDisabled:
			underAttackQuery.isLoading ||
			updateUnderAttack.isPending ||
			underAttackQuery.isError,

		developmentMode,
		// A settled lock only: while the license resolves the gate has no
		// reason yet, and the switch stays neutral and inert below.
		developmentModeLocked: null !== cachingGate.reason,
		cachingUrl: adminUrls.caching ?? 'admin.php?page=durabl-caching',
		developmentModeUnknown: undefined === devModeQuery.data,
		toggleDevelopmentMode: () => updateDevMode.mutate( ! developmentMode ),
		developmentModeDisabled:
			! cachingGate.unlocked ||
			devModeQuery.isLoading ||
			updateDevMode.isPending ||
			devModeQuery.isError,

		dnsUrl: adminUrls.dns ?? 'admin.php?page=durabl-dns',
	};
};
