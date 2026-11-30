import { createContext, useContext } from '@wordpress/element';

/**
 * Which tabs this screen has, and how to open one from inside a tab.
 *
 * The tab list is state in `LoginSecurity.jsx` and the app never reloads, so a
 * deep link would be a navigation where a `setState` does. It carries `tabs`
 * rather than only `goToTab` because what a tab may *offer* follows from the
 * list: Settings is withheld on a subsite, and a button leading to a tab this
 * screen does not have is worse than no button.
 */
const LoginSecurityTabsContext = createContext( null );

export const LoginSecurityTabsProvider = LoginSecurityTabsContext.Provider;

/**
 * @return {{tabs: string[], hasTab: (key: string) => boolean, goToTab: (key: string) => void}} the screen's tabs
 */
export const useLoginSecurityTabs = () => {
	const value = useContext( LoginSecurityTabsContext );
	const tabs = value?.tabs ?? [];

	return {
		tabs,
		hasTab: ( key ) => tabs.includes( key ),
		goToTab: value?.goToTab ?? ( () => {} ),
	};
};
