import { createRoot } from '@wordpress/element';
import { QueryClientProvider } from '@tanstack/react-query';
import { queryClient } from 'lib/queryClient';
import { initNonceRefresh } from 'lib/nonce';
import { initLicenseSync } from 'lib/licenseSync';
import { ErrorBoundary } from 'components/ErrorBoundary';
import { ExpiredSubscriptionNotice } from 'components/ExpiredSubscriptionNotice';
import { Footer } from 'components/Footer';
import { OnboardingSetup } from 'components/Onboarding';
import { ToastProvider } from 'components/Toast';
import { VpnPromoBanner } from 'components/VpnPromoBanner';
import { vpnPromoBannerShown } from 'lib/vpnPromoBanner';

// Every admin page gets the persistent subscription notice and the first-run
// setup banner (which renders only on a screen that manages the network —
// `useOnboardingSetup`) above its content and the shared Footer below it, all
// outside the page's ErrorBoundary so a crashed page still reports a lapsed
// subscription — otherwise the crash card's "reload usually fixes it" is the
// only thing left, and reloading does not fix an expired subscription. Each
// banner keeps a boundary of its own because it reads data: unguarded, its
// crash would take the whole root down. The fallback is `null` — a broken
// global banner should vanish quietly, not put a full-viewport card in a
// banner slot.
//
// `expiredNotice` is false for a page that renders its own expired-
// subscription surface (see `ownsExpiredNotice` below).
//
// The VPN promo banner floats over the page's corner and comes last in the
// DOM, so keyboard and screen-reader users meet the page before it. Whether it
// mounts is decided here, once (`vpnPromoBannerShown()`: a screen that manages
// the network, in a session that has not closed it), so a page without it runs
// none of its code; it has a boundary of its own for the same reason as the
// banners above. `vpnPromo` is false for the page the banner advertises (see
// `ownsVpnOffer` below).
//
// Exported for `lib/mountShadowApp.js`, which shares this shell. The two mounts
// live in separate modules so the shadow mount's raw-loader stylesheets stay
// out of the `settings`/`tools` bundles — those pages open no shadow root, so
// every byte of injected CSS there is dead weight. Keep the raw CSS imports out
// of this file.
//
// The split is bundle hygiene, not a size emergency: the three raw sheets total
// ~11KB today. It was worth far more before `assets/theme.css` (the 27k-line
// Falcon theme) was deleted, and the rule holds because the next global
// stylesheet added to that list costs the plain pages again.
export const wrap = (
	children,
	page,
	{ expiredNotice = true, vpnPromo = true } = {}
) => (
	<QueryClientProvider client={ queryClient }>
		<ToastProvider>
			{ expiredNotice && (
				<ErrorBoundary page={ page } fallback={ null }>
					<ExpiredSubscriptionNotice />
				</ErrorBoundary>
			) }
			<ErrorBoundary page={ page } fallback={ null }>
				<OnboardingSetup />
			</ErrorBoundary>
			<ErrorBoundary page={ page }>{ children }</ErrorBoundary>
			<Footer />
			{ vpnPromo && vpnPromoBannerShown() && (
				<ErrorBoundary page={ page } fallback={ null }>
					<VpnPromoBanner />
				</ErrorBoundary>
			) }
		</ToastProvider>
	</QueryClientProvider>
);

/**
 * Mount a plain (non-shadow) admin page. The entry module is expected to have
 * imported global.css so webpack bundles it for the page.
 * @param children                the page element to render
 * @param root0
 * @param root0.rootId            id of the host element to mount into
 * @param root0.ownsExpiredNotice the page renders its own expired-subscription
 *                                surface, so suppress the global banner here.
 *                                Opt-in at the entry point rather than a page
 *                                check inside the notice — the component must
 *                                not know about root ids.
 * @param root0.ownsVpnOffer      the page is the VPN offer itself (VPN Security),
 *                                so the VPN promo banner is not mounted here —
 *                                the same entry-point opt-out.
 */
export const mountApp = (
	children,
	{ rootId, ownsExpiredNotice = false, ownsVpnOffer = false }
) => {
	const container = document.getElementById( rootId );
	if ( ! container ) {
		return;
	}
	// `tmRoot` is what scopes assets/reset.css to our subtree — without it the
	// reset's bare element selectors would be inert here (and, unscoped, would
	// have restyled wp-admin).
	container.classList.add( 'tmRoot' );

	initNonceRefresh();
	initLicenseSync();
	createRoot( container ).render(
		wrap( children, rootId, {
			expiredNotice: ! ownsExpiredNotice,
			vpnPromo: ! ownsVpnOffer,
		} )
	);
};

// The Shadow-DOM mount lives in `lib/mountShadowApp.js` — it carries the raw
// stylesheet imports, which must not reach the plain-mount bundles.
