import { __ } from 'lib/i18n';
import {
	CONNECTION_SECTION_ID,
	EMAIL_NOTIFICATIONS_SECTION_ID,
	PRIVACY_SECTION_ID,
	SCAN_REPORTS_SECTION_ID,
	ESSENTIAL_HEADERS_SECTION_ID,
	SITE_HARDENING_SECTION_ID,
} from './sections';

/**
 * Settings' tabs (Settings design, tabbed board). The keys double as the
 * `?subpage=` slug that deep-links a tab; General is the default and carries no
 * param.
 */
export const SettingsTabs = {
	GENERAL: 'general',
	HARDENING: 'hardening',
	HEADERS: 'headers',
	NOTIFICATIONS: 'notifications',
	ORIGIN: 'origin',
};

export const SETTINGS_TAB_KEYS = [
	SettingsTabs.GENERAL,
	SettingsTabs.HARDENING,
	SettingsTabs.HEADERS,
	SettingsTabs.NOTIFICATIONS,
	SettingsTabs.ORIGIN,
];

// The tab bar's labels, which are also the page title of the open tab, in
// sentence case as the design writes them (Figma 11205:88092).
export const TAB_LABEL = {
	[ SettingsTabs.GENERAL ]: __( 'General' ),
	[ SettingsTabs.HARDENING ]: __( 'Site hardening' ),
	[ SettingsTabs.HEADERS ]: __( 'Security headers' ),
	[ SettingsTabs.NOTIFICATIONS ]: __( 'Email notifications' ),
	[ SettingsTabs.ORIGIN ]: __( 'Origin protection' ),
};

export const TAB_SUBTITLE = {
	[ SettingsTabs.GENERAL ]: __(
		'Manage your Trafficmind connection and subscription'
	),
	[ SettingsTabs.HARDENING ]: __(
		'Disable WordPress features that may increase security risk'
	),
	[ SettingsTabs.HEADERS ]: __(
		'Content Security Policy and standard security headers'
	),
	[ SettingsTabs.NOTIFICATIONS ]: __(
		'Manage email alerts, reports and recipients'
	),
	[ SettingsTabs.ORIGIN ]: __(
		'Block direct requests to your origin server that bypass Trafficmind'
	),
};

// Section anchors other pages link to (the Dashboard checklist, the moved Tools
// tab, the country-detection notice), and the tab each section lives on now.
const ANCHOR_TAB = {
	[ CONNECTION_SECTION_ID ]: SettingsTabs.GENERAL,
	[ PRIVACY_SECTION_ID ]: SettingsTabs.GENERAL,
	[ EMAIL_NOTIFICATIONS_SECTION_ID ]: SettingsTabs.NOTIFICATIONS,
	[ SCAN_REPORTS_SECTION_ID ]: SettingsTabs.NOTIFICATIONS,
	[ ESSENTIAL_HEADERS_SECTION_ID ]: SettingsTabs.HEADERS,
	[ SITE_HARDENING_SECTION_ID ]: SettingsTabs.HARDENING,
};

/**
 * The tab a page load opens on: the `subpage` the URL names, else the tab
 * holding the section its anchor names, else General. The retired `general` and
 * `domain` slugs (the checkout return, `adminUrls.settingsDomain`) land on
 * General.
 *
 * @param {string} search the page's query string
 * @param {string} hash   the page's hash, with or without `#`
 * @return {string} a key of `SettingsTabs`
 */
export const initialSettingsTab = ( search, hash ) => {
	const subpage = new URLSearchParams( search ).get( 'subpage' );
	if ( SETTINGS_TAB_KEYS.includes( subpage ) ) {
		return subpage;
	}

	return (
		ANCHOR_TAB[ ( hash || '' ).replace( /^#/, '' ) ] ?? SettingsTabs.GENERAL
	);
};
