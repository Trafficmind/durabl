import { MOVED_TABS, TAB_ALIASES } from './constants';

/**
 * Where a link to a tab that moved off this page now lands — the Settings card
 * it became, by its anchor — or `null` when the
 * link names a tab this page still has. The Settings URL is the server's
 * (`adminUrls.settings`), so the destination is in the admin that registers it.
 *
 * @param {string} search      the page's query string
 * @param {string} settingsUrl Settings' admin URL
 * @return {string|null} the URL to go to instead
 */
export const movedTabUrl = ( search, settingsUrl ) => {
	const subpage = new URLSearchParams( search ).get( 'subpage' );
	const target = MOVED_TABS[ subpage ];

	if ( ! target || ! settingsUrl ) {
		return null;
	}

	return `${ settingsUrl.split( '#' )[ 0 ] }#${ target }`;
};

/**
 * The query string a link to an aliased tab should have instead — the tab
 * that holds it now, the rest of the query and the hash kept by the caller —
 * or `null` when the link names no alias.
 *
 * @param {string} search the page's query string
 * @return {string|null} the query string to replace it with
 */
export const aliasedTabSearch = ( search ) => {
	const params = new URLSearchParams( search );
	const target = TAB_ALIASES[ params.get( 'subpage' ) ];

	if ( ! target ) {
		return null;
	}

	params.set( 'subpage', target );
	return `?${ params.toString() }`;
};
