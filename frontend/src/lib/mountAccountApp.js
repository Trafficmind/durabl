import { createRoot } from '@wordpress/element';
import { QueryClientProvider } from '@tanstack/react-query';
import { queryClient } from 'lib/queryClient';
import { initNonceRefresh } from 'lib/nonce';
import { framedByAnotherOrigin, stackedLayout } from 'lib/accountSurface';
import { ErrorBoundary } from 'components/ErrorBoundary';
import { ToastProvider } from 'components/Toast';

// The element reset and the one shared component stylesheet these sections use
// (`Dropdown`, behind the passkey row menu), injected into every shadow root for the
// reason `lib/mountShadowApp.js` gives: the page keeps its baseline even when the
// stylesheet link fails. Its other raw sheets serve components these sections do not
// render.
import resetCSS from '!!raw-loader!../assets/reset.css';
import dropdownCSS from '!!raw-loader!../components/Dropdown/dropdown.css';

/** The mount points `LoginSecurity\CustomerSurface::render()` prints. */
export const ACCOUNT_SELECTOR = '[data-durabl-account]';

/**
 * The root modifier the pages' grids read: one column where the container asks for it.
 * `tmRoot` is what scopes `assets/reset.css`.
 *
 * @param {boolean} stacked one column
 * @return {string} the class list of the element the app renders into
 */
export const accountRootClass = ( stacked ) =>
	stacked ? 'tmRoot tmStacked' : 'tmRoot';

/**
 * Mount the account's own sections on a front-end page — one shadow root per mount
 * point, so neither the theme's CSS nor ours crosses the boundary.
 *
 * The admin shell is deliberately not here: no status strip, no subscription notice,
 * no license sync — none of it is the account holder's. Each root carries its own
 * query, toast and error boundary.
 *
 * @param {Function} render         section name → the element to render
 * @param {Object}   options
 * @param {string}   options.cssUrl URL of the built stylesheet, linked in every root
 */
export const mountAccountApp = ( render, { cssUrl } ) => {
	const hosts = Array.from( document.querySelectorAll( ACCOUNT_SELECTOR ) );
	if ( 0 === hosts.length || framedByAnotherOrigin() ) {
		return;
	}

	initNonceRefresh();

	hosts.forEach( ( host ) => {
		// A container already holding a root is never mounted twice.
		if ( host.shadowRoot ) {
			return;
		}

		const shadow = host.attachShadow( { mode: 'open' } );

		const style = document.createElement( 'style' );
		style.textContent = [ resetCSS, dropdownCSS ].join( '\n' );
		shadow.appendChild( style );

		const mount = document.createElement( 'div' );
		mount.className = accountRootClass(
			stackedLayout( host.dataset.stacked )
		);
		shadow.appendChild( mount );

		const draw = () =>
			createRoot( mount ).render(
				<QueryClientProvider client={ queryClient }>
					<ToastProvider>
						<ErrorBoundary page="account-security">
							{ render( host.dataset.section ) }
						</ErrorBoundary>
					</ToastProvider>
				</QueryClientProvider>
			);

		if ( cssUrl ) {
			const link = document.createElement( 'link' );
			link.rel = 'stylesheet';
			link.href = cssUrl;
			link.onload = draw;
			link.onerror = draw;
			shadow.appendChild( link );
		} else {
			draw();
		}
	} );
};
