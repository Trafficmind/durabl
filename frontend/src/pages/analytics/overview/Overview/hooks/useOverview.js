import { useGate } from 'hooks/useFeatureGate';
import { PAGE_GATES } from 'lib/pageGates';

/**
 * Overview tab state. The period is driven by the page-level header selector
 * (passed in), so the tab itself only signals that it's ready to fetch.
 */
export const useOverview = () => {
	// The Bandwidth row is cache savings — a Caching-subscription feature, so it
	// locks with the Caching page (see `useDataTransferAnalyticsApi`, which keeps
	// its query off and hands the cards a sample on the same verdict).
	const {
		unlocked: bandwidthUnlocked,
		reason: bandwidthUpgradeReason,
		capability: bandwidthUpgradeCapability,
		loading: bandwidthGateLoading,
	} = useGate( PAGE_GATES.caching.requires );

	return {
		isInitialized: true,
		bandwidthUnlocked,
		bandwidthUpgradeReason,
		bandwidthUpgradeCapability,
		// A *settled* locked verdict — never the badge while the gate resolves.
		bandwidthShowPreview: ! bandwidthGateLoading && ! bandwidthUnlocked,
	};
};
