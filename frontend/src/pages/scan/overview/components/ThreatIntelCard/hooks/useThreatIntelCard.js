import { useFirewallStatusQuery } from 'hooks/useFirewallStatus';
import { __ } from 'lib/i18n';
import { canManageNetwork } from 'lib/networkScope';
import { reconnectUrl } from 'lib/installationState';
import {
	useHeldByAnotherAccount,
	useReconnectRequired,
} from 'hooks/useLicense';

const { adminUrls = {} } = window.durabl ?? {};
const settingsUrl = adminUrls.settings ?? 'admin.php?page=durabl-settings';
const plansUrl = adminUrls.plans ?? 'admin.php?page=durabl-plans';

// The plan's refresh cadence sentence: daily with `threat_intel_daily`.
const planKey = ( isPremium ) => ( isPremium ? 'premium' : 'free' );

// What the card says: that the layer is off, else — while the token is rejected
// and the licence reads free whatever the plan — the rejected token in place of a
// plan it cannot know, else the plan's cadence.
const textKeyFor = ( { layerOff, reconnect, isPremium } ) => {
	if ( layerOff ) {
		return 'off';
	}
	return reconnect ? 'reconnect' : planKey( isPremium );
};

/**
 * Firewall Threat Intelligence card logic. Whether the IP blacklist layer is off
 * comes from `GET /firewall/status`'s `ip_blacklist_state`
 * (`FirewallStatusService::ip_blacklist_state()`): `off` while the IP reputation
 * consent is not granted. The card describes the plan's refresh cadence, or —
 * only for a status that says the layer is off — that it does not run, in its
 * place: the cadence sentence claims the firewall blocks with the list (`textKey`).
 * A status that has not answered claims nothing. The actions are offered only to
 * someone who can take them — Settings lives in the network admin — as on Domain
 * Reputation's note. The upgrade, "Get daily updates", leads to the Plans page,
 * where every paywall leads — and while the panel rejects the token, where the
 * plan may already include daily updates, it is "Reconnect account" to Settings.
 *
 * @param {boolean} isPremium Whether the plan has `threat_intel_daily`.
 */
export const useThreatIntelCard = ( isPremium ) => {
	const managesNetwork = canManageNetwork();
	// Network-scoped route: asked only where the network is managed.
	const { data } = useFirewallStatusQuery( { enabled: managesNetwork } );
	const layerOff = 'off' === data?.ip_blacklist_state;
	const reconnect = useReconnectRequired();
	// Another account's key: that account changes the plan; nothing to buy here.
	const elsewhere = useHeldByAnotherAccount();
	const canUpgrade =
		! layerOff && ! isPremium && managesNetwork && ! elsewhere;
	// Each translated unconditionally; only the value is chosen.
	const getDaily = __( 'Get daily updates' );
	const reconnectLabel = __( 'Reconnect account' );

	return {
		textKey: textKeyFor( { layerOff, reconnect, isPremium } ),
		canEnable: layerOff && managesNetwork,
		canUpgrade,
		upgradeLabel: reconnect ? reconnectLabel : getDaily,
		handleEnable: () =>
			window.location.assign( `${ settingsUrl }#privacy` ),
		handleUpgrade: () =>
			window.location.assign( reconnect ? reconnectUrl() : plansUrl ),
	};
};
