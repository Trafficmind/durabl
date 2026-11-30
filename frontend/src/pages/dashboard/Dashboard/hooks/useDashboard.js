import { useState } from '@wordpress/element';
import { useGate } from 'hooks/useFeatureGate';
import { PAGE_GATES } from 'lib/pageGates';
import { DEFAULT_PERIOD } from 'constants/periods';

/**
 * Page-level dashboard state. Holds the selected period so the header selector
 * and the KPI queries share one source of truth. Also gates the CDN section
 * through `PAGE_GATES.cdn` — the same declared gate the standalone CDN page
 * evaluates, mirroring the one `$caching_gate` the backend applies to every
 * `/cdn` route — so an unlicensed site's CDN cards stay mounted (blurred, no
 * fetch) behind an upsell overlay instead of gating the whole dashboard.
 * Reading the page gate rather than a local feature check keeps the two in
 * step when `cdn.requires` gains a requirement.
 *
 * The AI bot card (RequestsTrend) is gated the same way on
 * `PAGE_GATES.aiBotDetection` — the gate its analytics query
 * (`useBotDetectionAnalyticsApi`) already evaluates, so the overlay and the
 * disabled fetch cannot disagree. The Crawl Control card beside it has no
 * gate: the crawler list and both status writes are free on every plan
 * (TM-2942).
 */
export const useDashboard = () => {
	const [ period, setPeriod ] = useState( DEFAULT_PERIOD );
	const {
		unlocked: cdnUnlocked,
		reason: cdnUpgradeReason,
		capability: cdnUpgradeCapability,
		loading: cdnGateLoading,
	} = useGate( PAGE_GATES.cdn.requires );
	// `cdnUnlocked` itself fails closed while the gate is still resolving
	// (correct for `isInitialized` below, which must not fire a forbidden
	// request before the license is known) — but using it to decide "should
	// the CDN row show sample data" would flash fabricated numbers at a
	// licensed user for the first frames of every page load. Preview needs a
	// *settled* locked verdict, same rule as `usePageGate`'s `preview` field.
	const cdnShowPreview = ! cdnGateLoading && ! cdnUnlocked;

	const {
		unlocked: botsUnlocked,
		reason: botsUpgradeReason,
		capability: botsUpgradeCapability,
		loading: botsGateLoading,
	} = useGate( PAGE_GATES.aiBotDetection.requires );
	const botsShowPreview = ! botsGateLoading && ! botsUnlocked;

	return {
		period,
		setPeriod,
		cdnUnlocked,
		cdnUpgradeReason,
		cdnUpgradeCapability,
		cdnShowPreview,
		botsUnlocked,
		botsUpgradeReason,
		botsUpgradeCapability,
		botsShowPreview,
	};
};
