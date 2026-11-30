import { FeatureKeys } from './featureKeys';
import { feature } from './requirements';

/**
 * Per-page access gate: the ordered `requires` list `useGate()` evaluates (see
 * `lib/requirements`). The resolved `reason` and `capability` drive the
 * `UpgradePremiumButton` CTA, which names the add-on granting that capability
 * from the panel's catalog — so there is no per-page add-on name to carry here,
 * and moving a capability between add-ons needs no edit.
 *
 * Keyed by page rather than capability, and each entry names the capability its
 * backend controller gates on. `domain`/`dns` require the edge capability itself:
 * connecting a domain is what Edge Protection sells. A free page with one paid
 * section keeps `requires: []` and gives the section an entry of its own
 * (`performanceTracked`), which the section's hooks read through `usePageGate()`.
 *
 * A page needing more than one check just lists more requirements (e.g. a
 * future `zoneConnected()` alongside `feature( … )`); nothing else changes.
 */
export const PAGE_GATES = {
	sslTls: {
		requires: [ feature( FeatureKeys.SSL_TLS ) ], // SslController
	},

	caching: {
		requires: [ feature( FeatureKeys.CACHING ) ], // CachingController
	},

	// The benchmark is free on every plan, with or without an account.
	performance: {
		requires: [],
	},

	// A section of the Performance page rather than a page: its tracked URLs. Only
	// they are paid (PerformanceController's tracked-URL writes).
	performanceTracked: {
		requires: [ feature( FeatureKeys.PERFORMANCE ) ],
	},

	// Gates the whole page (every tab), not just writes: without the capability
	// the entire CDN surface is closed, mirroring the backend gating every /cdn
	// route — except the two off-switches (`PUT /cdn/settings/enabled`,
	// `PUT /cdn/settings/link-replacement`), which are deliberately role-only so
	// a lapsed subscription can still stop URL rewriting. Nothing reaches them
	// from this page while it is inert; the backend switches both off by itself
	// on a downgrade (see `Service\FeatureTransitionService`), so the locked page
	// shows the true state.
	//
	// The capability is the whole gate: the storage belongs to the installation
	// and is served from its own system host, so no connected domain is required.
	cdn: {
		requires: [ feature( FeatureKeys.CDN ) ], // CdnController (all routes but the two off-switches)
	},

	crawlControl: {
		requires: [], // Crawl Control is free on every plan.
	},

	aiBotDetection: {
		requires: [ feature( FeatureKeys.AI_BOT_DETECTION ) ], // AiBotDetectionController
	},

	domain: {
		requires: [ feature( FeatureKeys.EDGE ) ], // DomainSettingsController::create_item
	},

	dns: {
		requires: [ feature( FeatureKeys.EDGE ) ], // DnsController
	},
};
