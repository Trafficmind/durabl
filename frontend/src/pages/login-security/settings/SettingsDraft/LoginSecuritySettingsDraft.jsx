import { createContext, useContext } from '@wordpress/element';

import { useLoginSecuritySettingsDraft } from './hooks/useLoginSecuritySettingsDraft';

const SettingsDraftContext = createContext( null );

/**
 * Holds the Settings tab's draft around the whole page, so an edit outlives a
 * switch to another tab: the tab's cards edit it and its unsaved-changes bar
 * saves or discards it.
 *
 * @param {Object}  props
 * @param {boolean} props.active   the Settings tab is open
 * @param {Node}    props.children
 */
export const LoginSecuritySettingsDraft = ( { active, children } ) => {
	const draft = useLoginSecuritySettingsDraft( active );

	return (
		<SettingsDraftContext.Provider value={ draft }>
			{ children }
		</SettingsDraftContext.Provider>
	);
};

/** @return {Object} the draft from {@see useLoginSecuritySettingsDraft} */
export const useSettingsDraft = () => useContext( SettingsDraftContext );
