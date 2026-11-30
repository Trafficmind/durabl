import { useFirewallStatusQuery } from 'hooks/useFirewallStatus';
import { __ } from 'lib/i18n';
import { canManageNetwork } from 'lib/networkScope';

const { adminUrls = {} } = window.durabl ?? {};
const settingsUrl = adminUrls.settings ?? 'admin.php?page=durabl-settings';
const plansUrl = adminUrls.plans ?? 'admin.php?page=durabl-plans';

// The plan's refresh cadence sentence: daily with `threat_intel_daily`.
const planKey = ( isPremium ) => ( isPremium ? 'premium' : 'free' );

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
 * where every paywall leads.
 *
 * @param {boolean} isPremium Whether the plan has `threat_intel_daily`.
 */
export const useThreatIntelCard = ( isPremium ) => {
	const managesNetwork = canManageNetwork();
	// Network-scoped route: asked only where the network is managed.
	const { data } = useFirewallStatusQuery( { enabled: managesNetwork } );
	const layerOff = 'off' === data?.ip_blacklist_state;
	const canUpgrade = ! layerOff && ! isPremium && managesNetwork;

	return {
		textKey: layerOff ? 'off' : planKey( isPremium ),
		canEnable: layerOff && managesNetwork,
		canUpgrade,
		upgradeLabel: __( 'Get daily updates' ),
		handleEnable: () =>
			window.location.assign( `${ settingsUrl }#privacy` ),
		handleUpgrade: () => window.location.assign( plansUrl ),
	};
};
