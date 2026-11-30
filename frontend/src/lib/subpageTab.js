/**
 * Deep-linking helper for pages that render their sub-tabs inside a single
 * React root. The active tab is mirrored into the URL's `subpage` query param,
 * so reloading or bookmarking a tab reopens it instead of falling back to the
 * default.
 */

/**
 * Resolve the initial tab from the URL's `subpage` query param.
 *
 * @param {string[]} validKeys Tab keys allowed for this page.
 * @param {string}   fallback  Tab used when the param is absent or unknown.
 * @return {string} A key guaranteed to be one of validKeys (or fallback).
 */
export const getSubpageTab = ( validKeys, fallback ) => {
	const subpage = new URLSearchParams( window.location.search ).get(
		'subpage'
	);

	return validKeys.includes( subpage ) ? subpage : fallback;
};

/**
 * Mirror the active tab into the URL without reloading, so a refresh reopens
 * the same tab. The default tab clears the param, keeping the canonical page
 * URL clean.
 *
 * @param {string} key        Active tab key.
 * @param {string} defaultKey Tab whose URL carries no `subpage` param.
 */
export const syncSubpageParam = ( key, defaultKey ) => {
	const url = new URL( window.location.href );

	if ( key === defaultKey ) {
		url.searchParams.delete( 'subpage' );
	} else {
		url.searchParams.set( 'subpage', key );
	}

	window.history.replaceState( null, '', url );
};
