import { __, _n, sprintf } from 'lib/i18n';

import isoBadge from 'assets/brand/IsoIec27001.svg';
import socBadge from 'assets/brand/Soc2.svg';
import pciBadge from 'assets/brand/PciDss.svg';
import fadpBadge from 'assets/brand/SwissFadp.svg';
import gdprBadge from 'assets/brand/EuGdpr.svg';
import hipaaBadge from 'assets/brand/Hipaa.svg';
import macosLogo from 'assets/brand/MacOS.png';
import windowsLogo from 'assets/brand/Windows.svg';
import appleLogo from 'assets/brand/Apple.svg';
import androidLogo from 'assets/brand/Android.svg';
import chromeLogo from 'assets/brand/Chrome.svg';
import firefoxLogo from 'assets/brand/FireFox.svg';
import edgeLogo from 'assets/brand/Edge.svg';

/*
 * The page's static content, as the mockup ("VPN Security", the design canvas)
 * shows it. Builders rather than constants so every string is translated at
 * render time, once the locale data is loaded. The coupon counts are the
 * panel's (`GET /vpn/promo-codes`), passed in by the sections that read them.
 */

const DOWNLOADS_URL = 'https://www.apexguard.com/downloads/';

/**
 * The coupon cards' section: where a coupon is revealed and redeemed, and where
 * the closing call to action takes the admin.
 */
export const COUPONS_ID = 'vpn-coupons';

export { PLAN_COUPONS } from 'lib/vpnOffer';

/** The sample code the redeem guide's app screens show. */
export const SAMPLE_CODE = 'APX-9K71-M8AS';

/**
 * "Get five one-month ApexGuard VPN coupons" — the offer's headline.
 *
 * @param {number} total coupons the plan includes
 */
export const offerTitle = ( total ) =>
	5 === total
		? __( 'Get five one-month ApexGuard VPN coupons' )
		: sprintf(
				/* translators: %d: coupons the plan includes, one month each. */
				_n(
					'Get %d one-month ApexGuard VPN coupon',
					'Get %d one-month ApexGuard VPN coupons',
					total
				),
				total
		  );

/**
 * "3 of 5 left" — the offer's count.
 *
 * @param {number} available coupons not redeemed yet
 * @param {number} total     coupons the plan includes
 */
export const couponsLeft = ( available, total ) =>
	sprintf(
		/* translators: 1: coupons not redeemed yet, 2: coupons the plan includes. */
		__( '%1$d of %2$d left' ),
		available,
		total
	);

/**
 * "5 coupons · 1 month each" — under the offer's count.
 *
 * @param {number} total coupons the plan includes
 */
export const couponTerms = ( total ) =>
	sprintf(
		/* translators: %d: coupons the plan includes. */
		_n( '%d coupon · 1 month each', '%d coupons · 1 month each', total ),
		total
	);

/**
 * "5 free coupons · 1 month each · 3 available now" — the closing banner; the
 * part after the terms only once the panel has said how many are left.
 *
 * @param {number}  total     coupons the plan includes
 * @param {?number} available coupons not redeemed yet, null while unknown
 */
export const claimSummary = ( total, available ) => {
	const summary = {
		known: sprintf(
			/* translators: 1: coupons the plan includes, 2: coupons not redeemed yet. */
			_n(
				'%1$d free coupon · 1 month each · %2$d available now',
				'%1$d free coupons · 1 month each · %2$d available now',
				total
			),
			total,
			available ?? 0
		),
		unknown: sprintf(
			/* translators: %d: coupons the plan includes. */
			_n(
				'%d free coupon · 1 month each',
				'%d free coupons · 1 month each',
				total
			),
			total
		),
	};

	return summary[ null === available ? 'unknown' : 'known' ];
};

/** "How ApexGuard VPN works" — the list beside the diagram. `icon` names a glyph. */
export const aboutPoints = () => [
	{
		key: 'encrypt',
		icon: 'lock',
		title: __( 'Encrypts VPN traffic' ),
		text: __( 'Your traffic is encrypted before it leaves the device' ),
	},
	{
		key: 'wifi',
		icon: 'wifi',
		title: __( 'Protection on public Wi-Fi' ),
		text: __( 'Helps to secure your data on unsecured networks' ),
	},
	{
		key: 'ip',
		icon: 'eye',
		title: __( 'Masks your IP address' ),
		text: __( 'Websites see the VPN server’s public IP instead' ),
	},
	{
		key: 'devices',
		icon: 'devices',
		title: __( 'Available across your devices' ),
		text: __( 'macOS, Windows, iOS, and Android are supported' ),
	},
];

/** The three numbered stages above the tunnel diagram. */
export const tunnelSteps = () => [
	{
		key: 'connect',
		title: __( 'Devices connect' ),
		text: __(
			'Supported laptops, desktops and phones connect to an ApexGuard VPN server'
		),
	},
	{
		key: 'encrypt',
		title: __( 'Traffic is encrypted' ),
		text: __( 'VPN traffic is routed through ApexGuard servers' ),
	},
	{
		key: 'reach',
		title: __( 'Reach the internet' ),
		text: __( 'Sites and apps are accessed through the VPN connection' ),
	},
];

/** "How to redeem your free month" — the three steps over their app screens. */
export const redeemSteps = () => [
	{
		key: 'choose',
		title: __( 'Choose a coupon' ),
		text: __( 'Copy one of the available promotion codes' ),
	},
	{
		key: 'redeem',
		title: __( 'Redeem in ApexGuard' ),
		text: __(
			'Open ApexGuard, sign in or create an account, and redeem the code'
		),
	},
	{
		key: 'connect',
		title: __( 'Connect on any device' ),
		text: __(
			'Install a supported app or extension, then connect to the VPN'
		),
	},
];

/** "ApexGuard VPN benefits" tiles. `icon` names a glyph. */
export const benefits = () => [
	{
		key: 'encryption',
		icon: 'lock',
		title: __( 'Encrypted connection' ),
		text: __( 'AES-256 encryption helps protect VPN traffic in transit' ),
	},
	{
		key: 'private',
		icon: 'eye',
		title: __( 'Private browsing' ),
		text: __( 'Masks your public IP address from destination websites' ),
	},
	{
		key: 'wifi',
		icon: 'wifi',
		title: __( 'Public Wi-Fi protection' ),
		text: __(
			'Helps protect connections on public Wi-Fi in hotels, airports and cafés'
		),
	},
	{
		key: 'global',
		icon: 'globe',
		title: __( 'Global access' ),
		text: __(
			'Connect through available servers in more than 125 countries'
		),
	},
];

/** "Security and trust" tiles, in grid order. */
export const certifications = () => [
	{
		key: 'iso',
		badge: isoBadge,
		title: __( 'ISO/IEC 27001' ),
		text: __( 'Information security management' ),
	},
	{
		key: 'soc2',
		badge: socBadge,
		title: __( 'SOC 2 Type II' ),
		text: __( 'Independently audited controls' ),
	},
	{
		key: 'pci',
		badge: pciBadge,
		title: __( 'PCI DSS' ),
		text: __( 'Payment card data security' ),
	},
	{
		key: 'fadp',
		badge: fadpBadge,
		title: __( 'Swiss FADP' ),
		text: __( 'Swiss data protection' ),
	},
	{
		key: 'gdpr',
		badge: gdprBadge,
		title: __( 'EU GDPR' ),
		text: __( 'European data protection' ),
	},
	{
		key: 'hipaa',
		badge: hipaaBadge,
		title: __( 'HIPAA' ),
		text: __( 'Healthcare data safeguards' ),
	},
];

/**
 * "Available on every device" tiles. Each logo keeps the mockup's own box;
 * `low` marks the one glyph the mockup sets lower in its tile (Android);
 * `url` is the platform's ApexGuard download page.
 */
export const devices = () => [
	{
		key: 'macos',
		logo: macosLogo,
		width: 46,
		height: 46,
		name: 'macOS',
		url: `${ DOWNLOADS_URL }macos/`,
	},
	{
		key: 'windows',
		logo: windowsLogo,
		width: 44,
		height: 44,
		name: 'Windows',
		url: `${ DOWNLOADS_URL }windows/`,
	},
	{
		key: 'ios',
		logo: appleLogo,
		width: 38.25,
		height: 46.57,
		name: 'iOS',
		url: `${ DOWNLOADS_URL }iphone/`,
	},
	{
		key: 'android',
		logo: androidLogo,
		width: 47.03,
		height: 26.82,
		name: 'Android',
		low: true,
		url: `${ DOWNLOADS_URL }android/`,
	},
	{
		key: 'chrome',
		logo: chromeLogo,
		width: 44,
		height: 44,
		name: 'Chrome',
		url: `${ DOWNLOADS_URL }chrome/`,
	},
	{
		key: 'firefox',
		logo: firefoxLogo,
		width: 44,
		height: 44,
		name: 'Firefox',
		url: `${ DOWNLOADS_URL }firefox/`,
	},
	{
		key: 'edge',
		logo: edgeLogo,
		width: 44,
		height: 44,
		name: 'Edge',
		url: `${ DOWNLOADS_URL }edge/`,
	},
];
