import { createRoot } from '@wordpress/element';
import { initNonceRefresh } from 'lib/nonce';
import { initLicenseSync } from 'lib/licenseSync';
import { wrap } from 'lib/mountApp';

// Raw-injected CSS: the element reset, plus the global (non-module) stylesheets
// of shared components whose class names a library generates and so cannot go
// through the CSS-modules pipeline. Page-specific/vendor CSS comes via
// `extraRawCss`.
//
// `assets/reset.css` is ALSO imported by every entry point — that import is what
// serves the three plain-mounted pages, which have no shadow root to inject into.
// It is repeated here so a shadow page keeps its baseline (box-sizing, form-
// control inheritance, block flow) even when the page stylesheet is missing or
// its <link> fails: `render` runs on `onerror` too, and without this the app
// would paint with no reset at all. The duplicate is ~4KB of identical rules at
// identical specificity, so it changes nothing when both arrive — the same
// arrangement `dropdown.css` already has.
import resetCSS from '!!raw-loader!../assets/reset.css';
import dropdownCSS from '!!raw-loader!../components/Dropdown/dropdown.css';
import multiSelectCSS from '!!raw-loader!../components/MultiSelect/MultiSelect.css';

/**
 * Mount a Shadow-DOM admin page. Isolates the app from wp-admin's CSS,
 * injects the shared raw stylesheet (+ any page-specific extraRawCss), then the
 * built CSS-module file via <link>, mounting React only after it loads — some
 * widgets (echarts) need final container dimensions from CSS at first render.
 * @param children                the page element to render
 * @param root0
 * @param root0.rootId            id of the shadow host element
 * @param root0.cssUrl            URL of the built page CSS (window.durabl.<page>CssUrl)
 * @param root0.extraRawCss       page-specific raw CSS strings (e.g. vendor CSS)
 * @param root0.ownsExpiredNotice same as `mountApp` — no shadow page uses it
 *                                today; kept so both mounts share one contract.
 * @param root0.ownsVpnOffer      same as `mountApp` — VPN Security sets it.
 */
export const mountShadowApp = (
	children,
	{
		rootId,
		cssUrl,
		extraRawCss = [],
		ownsExpiredNotice = false,
		ownsVpnOffer = false,
	}
) => {
	const host = document.getElementById( rootId );
	if ( ! host ) {
		return;
	}

	initNonceRefresh();
	initLicenseSync();

	const shadow = host.attachShadow( { mode: 'open' } );

	const style = document.createElement( 'style' );
	style.textContent = [
		resetCSS,
		dropdownCSS,
		multiSelectCSS,
		...extraRawCss,
	].join( '\n' );
	shadow.appendChild( style );

	// `tmRoot` is what scopes assets/reset.css — see its header. Both mounts set
	// it on the element the app renders into.
	const mount = document.createElement( 'div' );
	mount.className = 'tmRoot';
	shadow.appendChild( mount );

	const render = () =>
		createRoot( mount ).render(
			wrap( children, rootId, {
				expiredNotice: ! ownsExpiredNotice,
				vpnPromo: ! ownsVpnOffer,
			} )
		);

	if ( cssUrl ) {
		const link = document.createElement( 'link' );
		link.rel = 'stylesheet';
		link.href = cssUrl;
		link.onload = render;
		link.onerror = render;
		shadow.appendChild( link );
	} else {
		render();
	}
};
