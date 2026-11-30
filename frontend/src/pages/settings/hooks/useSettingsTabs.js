import { useState } from '@wordpress/element';
import { syncSubpageParam } from 'lib/subpageTab';
import {
	SETTINGS_TAB_KEYS,
	SettingsTabs,
	TAB_LABEL,
	initialSettingsTab,
} from '../tabs';

/**
 * Settings' open tab, mirrored into `?subpage=` like every other tabbed page,
 * and the tabs opened so far: those stay mounted (hidden) so an edit not yet
 * saved survives a look at another tab, and the "Unsaved changes" bar keeps
 * offering it.
 *
 * `setTab( key, section )` also asks the tab to bring one of its sections into
 * view: `landing` is `{ tab, section, seq }`, a new `seq` on every request, so a
 * tab that stays mounted sees a second request for the same section too.
 */
export const useSettingsTabs = () => {
	const [ tab, setTabState ] = useState( () =>
		initialSettingsTab( window.location.search, window.location.hash )
	);
	const [ visited, setVisited ] = useState( () => new Set( [ tab ] ) );
	const [ landing, setLanding ] = useState( null );

	const setTab = ( key, section ) => {
		if ( ! SETTINGS_TAB_KEYS.includes( key ) ) {
			return;
		}
		setTabState( key );
		setLanding( ( prev ) =>
			section ? { tab: key, section, seq: ( prev?.seq ?? 0 ) + 1 } : null
		);
		setVisited( ( prev ) =>
			prev.has( key ) ? prev : new Set( [ ...prev, key ] )
		);
		syncSubpageParam( key, SettingsTabs.GENERAL );
	};

	return {
		tab,
		setTab,
		tabs: SETTINGS_TAB_KEYS.map( ( key ) => ( {
			key,
			label: TAB_LABEL[ key ],
		} ) ),
		mounted: SETTINGS_TAB_KEYS.filter( ( key ) => visited.has( key ) ),
		landing,
	};
};
