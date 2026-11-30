import { canManageNetwork } from 'lib/networkScope';

const { adminUrls = {} } = window.durabl ?? {};
const settingsUrl = adminUrls.settings ?? 'admin.php?page=durabl-settings';

/**
 * Whether the reputation checks are off for want of the "Site reputation checks"
 * consent (`permitted: false` in `GET /scanner/reputation`), and the way to turn
 * them on. A read that has not answered, or an older backend without the flag,
 * claims nothing.
 * Settings lives in the network admin, so the action is offered only there, as on
 * Firewall Threat Intelligence.
 *
 * @param {Object|undefined} data The reputation read.
 * @return {{off: boolean, onEnable: ?Function}} The card's off state.
 */
export const reputationOff = ( data ) => {
	const off = false === data?.permitted;

	return {
		off,
		onEnable:
			off && canManageNetwork()
				? () => window.location.assign( `${ settingsUrl }#privacy` )
				: null,
	};
};
