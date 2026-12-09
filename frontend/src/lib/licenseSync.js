import { useEffect } from '@wordpress/element';
import { syncLicense } from '@api';
import { queryClient } from 'lib/queryClient';
import { queryKeys } from 'lib/queryKeys';
import { canManageNetwork } from 'lib/networkScope';

export const LICENSE_SYNC_INTERVAL_MS = 60 * 1000;

const STORAGE_KEY = 'durabl_license_synced_at';

let started = false;
let fired = false;

/**
 * Reads the stamp: `true` when a sync started within the last
 * `LICENSE_SYNC_INTERVAL_MS`. Storage that cannot be read (private mode,
 * blocked site data) never counts as recent — the server's own guard in
 * `LicenseService::sync()` still collapses bursts.
 *
 * @param now Current time in ms.
 */
const syncedRecently = ( now ) => {
	try {
		const last = Number( window.localStorage.getItem( STORAGE_KEY ) );
		return (
			!! last && now - last >= 0 && now - last < LICENSE_SYNC_INTERVAL_MS
		);
	} catch {
		return false;
	}
};

/**
 * Stamps the window before the call, so another tab opened meanwhile does not
 * fire its own. Unwritable storage is ignored.
 *
 * @param now Current time in ms.
 */
const stampSyncWindow = ( now ) => {
	try {
		window.localStorage.setItem( STORAGE_KEY, String( now ) );
	} catch {
		// No storage — no client-side throttle.
	}
};

/**
 * Whether this screen may pull the license at all. The licence is the
 * installation's, and none of the gated surfaces is reachable in a locked state
 * from a subsite screen, so only a screen that manages the network (always true
 * on single-site) spends a panel round-trip on it.
 */
const eligible = () =>
	canManageNetwork() &&
	!! window.durabl?.license?.has_installation_token &&
	! new URLSearchParams( window.location.search ).has( 'tm_checkout' );

const run = () => {
	fired = true;
	stampSyncWindow( Date.now() );

	// A write to the license query while the call is in flight (the checkout
	// return, a lifecycle mutation, or a plain re-read such as the one after the
	// account view) may be newer than this pull, or may have read the options
	// before this pull wrote them — so it is neither overwritten nor trusted: the
	// licence is read again, after both.
	const countAtStart =
		queryClient.getQueryState( queryKeys.license() )?.dataUpdateCount ?? 0;

	syncLicense()
		.then( ( data ) => {
			const count =
				queryClient.getQueryState( queryKeys.license() )
					?.dataUpdateCount ?? 0;
			if ( count !== countAtStart ) {
				queryClient.invalidateQueries( {
					queryKey: queryKeys.license(),
				} );
				return;
			}
			queryClient.setQueryData( queryKeys.license(), data );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.subscriptions(),
			} );
		} )
		.catch( () => {} );
};

/**
 * Page-load sync, once per page load from `mountApp`/`mountShadowApp`: at most
 * one panel round-trip per browser per `LICENSE_SYNC_INTERVAL_MS`.
 */
export const initLicenseSync = () => {
	if ( started ) {
		return;
	}
	started = true;

	if ( fired || ! eligible() || syncedRecently( Date.now() ) ) {
		return;
	}
	run();
};

/**
 * Sync for a premium-gated surface: ignores the client-side window, because
 * that is where a just-bought (or just-cancelled) add-on has to show without
 * waiting a minute. Once per page load — if the page-load sync already fired,
 * its answer is the fresh one. The server's `SYNC_MIN_INTERVAL` guard collapses
 * bursts across tabs.
 */
export const syncLicenseForGatedPage = () => {
	if ( fired || ! eligible() ) {
		return;
	}
	run();
};

/**
 * Mount hook for the gated page shells. Runs once per mount; the module-level
 * guard makes remounts (tab switches) free.
 */
export const useGatedPageLicenseSync = () => {
	useEffect( () => {
		syncLicenseForGatedPage();
	}, [] );
};
