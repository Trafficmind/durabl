import { accountSettingsUrl, isAccountSurface } from 'lib/accountSurface';

import { useLoginSecurityTabs } from '../tabs';
import { TABS } from '../constants';

/**
 * How a tab offers to open Login Security → Settings, or `null` where it cannot.
 *
 * Settings describes the whole installation's login form, so on a network it is
 * registered in the network admin alone — a subsite screen does not have the tab and
 * its routes would answer 403. The verdict is read off the screen's own tab list
 * rather than from `canManageNetwork()` a second time, so the button and the tab bar
 * can never disagree.
 *
 * On a front-end page there is no tab bar: the settings are a link, handed only to a
 * viewer who may change them (`accountSettingsUrl()`).
 *
 * @return {Function|null} opens the Settings tab, or null when this screen has none.
 */
export const useManageSettings = () => {
	const { hasTab, goToTab } = useLoginSecurityTabs();

	if ( isAccountSurface() ) {
		const url = accountSettingsUrl();

		return url ? () => window.location.assign( url ) : null;
	}

	return hasTab( TABS.SETTINGS ) ? () => goToTab( TABS.SETTINGS ) : null;
};
