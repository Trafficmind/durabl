// The plugin's own entries in the WordPress admin menu of this screen — the one
// place a page's URL is already built for the admin that registers it.

/**
 * The plugin's pages as the admin menu of this screen lists them — exactly what
 * is registered here: on a network a subsite screen and the
 * network admin register different pages, and a subsite policy can withhold some
 * (see `Access\SubsiteAccessPolicy`). Read off the rendered menu rather than
 * rebuilt from slugs, which would offer links WordPress answers with `wp_die()`.
 *
 * @param {Document|null} root the document holding `#adminmenu`
 * @return {Array} `{ key, label, href }`, in menu order, without duplicates
 */
export const pagesFromAdminMenu = ( root ) => {
	const links = root?.querySelectorAll?.(
		'#toplevel_page_durabl .wp-submenu a[href]'
	);
	const seen = new Set();
	const pages = [];

	Array.from( links ?? [] ).forEach( ( link ) => {
		const href = link.href || link.getAttribute( 'href' );
		const label = link.textContent?.trim() ? link.textContent : '';
		if ( ! href || ! label || seen.has( href ) ) {
			return;
		}
		seen.add( href );
		pages.push( {
			key: href,
			label: label.replace( /\s+/g, ' ' ).trim(),
			href,
		} );
	} );

	return pages;
};

/**
 * The URL of one of the plugin's pages as this screen's admin menu links it,
 * with extra query arguments — `null` when the menu has no such page here.
 *
 * @param {Document|null} root   the document holding `#adminmenu`
 * @param {string}        slug   the page slug, e.g. `durabl-login-security`
 * @param {Object}        [args] query arguments to add, e.g. `{ subpage: 'my-2fa' }`
 * @return {string|null} the URL
 */
export const menuPageUrl = ( root, slug, args = {} ) => {
	const page = pagesFromAdminMenu( root ).find(
		( item ) =>
			new URL( item.href, 'http://localhost' ).searchParams.get(
				'page'
			) === slug
	);
	if ( ! page ) {
		return null;
	}
	const url = new URL( page.href, 'http://localhost' );
	Object.entries( args ).forEach( ( [ key, value ] ) =>
		url.searchParams.set( key, value )
	);
	return page.href.startsWith( 'http' )
		? url.toString()
		: `${ url.pathname }${ url.search }`;
};
