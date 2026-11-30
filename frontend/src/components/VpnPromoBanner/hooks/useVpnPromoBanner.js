import { useState } from '@wordpress/element';

import { assetUrl } from 'lib/assets';
import { PLAN_COUPONS } from 'lib/vpnOffer';
import { vpnSecurityUrl } from 'lib/vpnPromoBanner';

import { useDismissVpnPromoBannerMutation } from './useVpnPromoBannerApi';

// The banner's artwork, as layers over the sky the stylesheet paints, bottom to
// top: the hills, the "VPN" lettering and the ApexGuard logo (Figma 12389:438838,
// 12389:437247 and 12436:444162). Runtime files under the plugin's `assets/`, not
// imports: an imported SVG becomes a base64 data URI inside the bundle, and at
// ~180KB the hills would ride in the JavaScript of every page. Each layer's size
// is its file's own; where it sits is the stylesheet's (one class per `key`).
const LAYERS = [
	{
		key: 'hills',
		file: 'promo/apexguard-vpn-hills.svg',
		width: 495,
		height: 553,
	},
	{
		key: 'lettering',
		file: 'promo/apexguard-vpn-lettering.svg',
		width: 278.65,
		height: 96,
	},
	{ key: 'logo', file: 'promo/apexguard-logo.svg', width: 121, height: 44 },
];

/**
 * The VPN promo banner's state. The mount site (`lib/mountApp.js`) has already
 * decided the banner opens on this page (`vpnPromoBannerShown()`), so it starts
 * open. Closing it and following its call to action both dismiss it: hidden at
 * once, and remembered by the backend for the WordPress login session.
 *
 * @return {{ open: boolean, layers: Array<{ key: string, url: string, width: number, height: number }>, ctaUrl: string, coupons: number, handleClose: Function, handleTry: Function }} The banner's state.
 */
export const useVpnPromoBanner = () => {
	const [ open, setOpen ] = useState( true );
	const dismissal = useDismissVpnPromoBannerMutation();

	const dismiss = () => {
		setOpen( false );
		dismissal.mutate();
	};

	return {
		open,
		layers: LAYERS.map( ( { key, file, width, height } ) => ( {
			key,
			url: assetUrl( file ),
			width,
			height,
		} ) ),
		ctaUrl: vpnSecurityUrl(),
		coupons: PLAN_COUPONS,
		handleClose: dismiss,
		// The link's own navigation goes ahead: the banner is only hidden, so the
		// link stays in the document (one removed during its click cannot
		// navigate). A Ctrl/Cmd-click opening a new tab leaves this page without
		// the banner too.
		handleTry: dismiss,
	};
};
