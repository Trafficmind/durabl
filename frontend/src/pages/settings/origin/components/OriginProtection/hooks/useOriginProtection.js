import { useState } from '@wordpress/element';
import { listHosts } from '../../../networkSites/hostActionResult';
import { useOriginProtectionQuery } from '../../../hooks/useOriginProtectionApi';
import { useNetworkSitesQuery } from '../../../hooks/useNetworkSitesApi';
import { useNetworkSitesSettingsQuery } from 'hooks/useNetworkSitesSettingsQuery';
import {
	ACTION_INSTALL,
	SERVER_NGINX,
	buildApacheBlock,
	buildApacheFindNested,
	buildHtaccessPath,
	buildNginxFindServers,
	buildNginxServerExample,
	buildNginxWriteMap,
	buildNginxWriteSnippet,
	buildVerifyCommand,
	combineProxyState,
	defaultAction,
	hasEdgeRanges,
	NETWORK_PAGE_SIZE,
	networkProxyState,
	proxyNotice,
	saysNotServed,
} from '../originProtectionConfig';
import { useOriginLock } from './useOriginLock';

/**
 * The Origin Protection manual: which server and which half (install / roll
 * back) are shown, and the config text for them.
 *
 * The half follows the proxy state until the operator picks one
 * ({@link defaultAction}). `proxyState` arrives asynchronously, which is why the
 * pick is kept apart instead of seeding state.
 *
 * On a network with several hosts the state is the main site's *and* every
 * other host's ({@link networkProxyState}): the rules close the whole server,
 * not one host. The page is only asked for while the main host is not already
 * `off`, since nothing it says could then change the answer.
 *
 * Rollback needs no ranges and stays available whatever the read did; install
 * is withheld until the ranges exist, since an allowlist without the edge would
 * close the origin to the edge too.
 *
 * @param {Object}               root0
 * @param {'on'|'off'|'unknown'} root0.proxyState whether the edge serves the domain
 * @param {string}               root0.host       the site's host, for the commands
 */
export const useOriginProtection = ( { proxyState, host } ) => {
	const [ server, setServer ] = useState( SERVER_NGINX );
	const [ pickedAction, setAction ] = useState( null );

	const { data, isLoading, isError } = useOriginProtectionQuery();
	const wordpressPath = data?.wordpress_path ?? '';

	const settings = useNetworkSitesSettingsQuery();
	const multipleHosts = settings.data
		? !! settings.data.multiple_hosts
		: undefined;
	const sites = useNetworkSitesQuery(
		{ page: 1, perPage: NETWORK_PAGE_SIZE },
		multipleHosts === true && proxyState !== 'off'
	);
	const network = networkProxyState( {
		multipleHosts,
		sites: sites.data?.sites,
		total: sites.data?.total,
		panelAvailable: sites.data?.panel_available !== false,
	} );
	const effectiveState = combineProxyState( proxyState, network.state );

	// Shown only when the main host itself is proxied: otherwise the card's own
	// warning already says not to install.
	const bypassingHosts = proxyState === 'on' ? network.hosts : [];
	const action = pickedAction ?? defaultAction( effectiveState );
	const rangesReady = hasEdgeRanges( data );
	const installing = action === ACTION_INSTALL;
	// The origin lock, whose switch sits in the card's header and whose
	// warnings open its body: one state for both.
	const lock = useOriginLock( {
		notServedShown: saysNotServed( effectiveState, bypassingHosts ),
	} );

	return {
		lock,
		proxyState: effectiveState,
		bypassingHosts,
		// The notice about the proxy (`proxyNotice()`) and the hosts it names.
		notice: proxyNotice( effectiveState, bypassingHosts ),
		bypassingList: listHosts( bypassingHosts ),
		multipleHosts: multipleHosts === true,
		server,
		setServer,
		action,
		setAction,
		// The two install-only states: the read failed (the page banner says why),
		// or it answered before the daily preset refresh has landed.
		showRangesError: installing && isError,
		showRangesMissing:
			installing && ! isLoading && ! isError && ! rangesReady,
		showSteps: ! installing || rangesReady,
		showNotes: installing && rangesReady,
		cfg: {
			nginxWriteMap: rangesReady ? buildNginxWriteMap( data ) : '',
			nginxWriteSnippet: buildNginxWriteSnippet(),
			nginxFindServers: buildNginxFindServers( host ),
			nginxServerExample: buildNginxServerExample( host ),
			apacheBlock: rangesReady ? buildApacheBlock( data ) : '',
			htaccessPath: buildHtaccessPath( wordpressPath ),
			apacheFindNested: buildApacheFindNested( wordpressPath ),
			verifyCommand: buildVerifyCommand( host ),
		},
	};
};
