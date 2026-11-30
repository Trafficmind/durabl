import { http } from './http';

/** Dismisses the VPN promo banner for the current WordPress login session. */
export const dismissVpnPromoBanner = () =>
	http.post( '/vpn/promo-banner/dismiss' );
