/*
 * Whether the VPN promo banner (`components/VpnPromoBanner`) opens on this page,
 * and where its call to action leads.
 *
 * The backend decides the banner: `window.durabl.vpnPromoBanner.show` is true on
 * a screen that manages the network, in a WordPress login session that has not
 * closed it (`POST /vpn/promo-banner/dismiss`). A new sign-in opens it again.
 */

/**
 * Whether this page opens with the banner.
 *
 * @return {boolean} True when the banner should be mounted.
 */
export const vpnPromoBannerShown = () =>
	true === window.durabl?.vpnPromoBanner?.show;

/**
 * VPN Security's address, resolved by the backend to the admin that registers
 * the page. '' when the bootstrap does not name it.
 *
 * @param {Object} [adminUrls] `window.durabl.adminUrls`.
 * @return {string} The URL, or ''.
 */
export const vpnSecurityUrl = ( adminUrls = window.durabl?.adminUrls ?? {} ) =>
	adminUrls.vpnSecurity ?? '';
