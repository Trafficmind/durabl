/**
 * Which of a page's tabs a screen is offered.
 *
 * The pages a subsite keeps are not all-or-nothing: Crawl Control and Login
 * Security each mix what belongs to the blog or to the signed-in account with
 * configuration that belongs to the network, and the routes behind the second half require `manage_network_options`
 * for their reads too. Mounting one of those tabs on a subsite would only fetch a
 * 403, so the tab list is narrowed instead — and narrowed rather than disabled,
 * so a `?subpage=`/`?tab=` naming a tab this screen does not have falls back to
 * the default instead of landing on an empty panel.
 *
 * Presentation only. The route is what refuses the read or the write; this just
 * avoids offering a dead tab.
 */

/**
 * A tab is either a key or an object carrying one.
 *
 * @param {string|{key: string}} tab One entry of a page's tab list.
 * @return {string} Its key.
 */
const keyOf = ( tab ) =>
	null !== tab && 'object' === typeof tab ? tab.key : tab;

/**
 * @param {Array<string|{key: string}>} tabs        Every tab the page defines, in order.
 * @param {boolean}                     network     Whether this screen may manage what the network shares.
 * @param {string[]}                    subsiteKeys Keys a screen without that reach keeps.
 * @return {Array<string|{key: string}>} The tabs to render, in the given order.
 */
export const tabsForScope = ( tabs, network, subsiteKeys ) =>
	network
		? tabs
		: tabs.filter( ( tab ) => subsiteKeys.includes( keyOf( tab ) ) );
