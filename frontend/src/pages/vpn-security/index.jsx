import { VpnSecurity } from './VpnSecurity';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <VpnSecurity />, {
	rootId: 'durabl-vpn-security-root',
	cssUrl: window.durabl?.vpnSecurityCssUrl,
	// The page is the offer the global VPN promo banner advertises.
	ownsVpnOffer: true,
} );
