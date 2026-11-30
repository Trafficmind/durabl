import { __ } from 'lib/i18n';

// Tab keys double as the `?subpage=` slug used to deep-link a tab
// (e.g. `?page=durabl-login-security&subpage=settings`). Their order here
// means nothing: `TAB_ORDER` in LoginSecurity.jsx sets the order, and the first
// tab the screen has is its default and carries no param.
export const TABS = {
	PASSKEYS: 'passkeys',
	MY_2FA: 'my-2fa',
	ACTIVITY: 'activity',
	SETTINGS: 'settings',
};

export const TAB_LABELS = {
	[ TABS.PASSKEYS ]: __( 'Passkeys' ),
	[ TABS.MY_2FA ]: __( 'Two-factor authentication (2FA)' ),
	[ TABS.ACTIVITY ]: __( 'Activity' ),
	[ TABS.SETTINGS ]: __( 'Settings' ),
};

// The shorter label a tab takes on a narrow screen, where the full one would not
// fit the tab bar (see `.labelShort` in common.module.css).
export const TAB_SHORT_LABELS = {
	[ TABS.MY_2FA ]: __( '2FA' ),
};
