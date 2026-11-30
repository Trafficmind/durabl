import { __ } from 'lib/i18n';

import {
	ActivityIcon,
	CheckLucideIcon,
	CircleGaugeIcon,
	CircleHelpIcon,
	ClockLucideIcon,
	GlobeLucideIcon,
	LinkLucideIcon,
	NetworkIcon,
	ServerIcon,
	XIcon,
} from 'assets/icons';

import nttLogo from 'assets/brand/partners/ntt.svg';
import equinixLogo from 'assets/brand/partners/equinix.svg';
import zayoLogo from 'assets/brand/partners/zayo.svg';
import cogentLogo from 'assets/brand/partners/cogent.svg';
import retnLogo from 'assets/brand/partners/retn.svg';
import ciscoLogo from 'assets/brand/partners/cisco.svg';
import lumenLogo from 'assets/brand/partners/lumen.svg';
import arelionLogo from 'assets/brand/partners/arelion.svg';
import heLogo from 'assets/brand/partners/he.svg';

/*
 * The page's static content, as the design canvas ("DDoS Protection · New
 * layout") shows it. Builders rather than constants so every string is
 * translated at render time, once the locale data is loaded.
 */

/** What the edge does with each request, in the diagram's order. */
export const decisions = () => [
	{ key: 'block', Icon: XIcon, label: __( 'Block' ) },
	{ key: 'challenge', Icon: CircleHelpIcon, label: __( 'Challenge' ) },
	{ key: 'limit', Icon: CircleGaugeIcon, label: __( 'Rate limit' ) },
	{ key: 'allow', Icon: CheckLucideIcon, label: __( 'Allow' ) },
];

/** "How DDoS protection works" — four numbered steps. */
export const steps = () => [
	{
		key: 'route',
		title: __( 'Route' ),
		text: __(
			'Anycast routes traffic to a nearby Trafficmind edge location'
		),
	},
	{
		key: 'identify',
		title: __( 'Identify' ),
		text: __(
			'Traffic patterns, protocol behavior and request rates are evaluated'
		),
	},
	{
		key: 'mitigate',
		title: __( 'Mitigate' ),
		text: __(
			'Suspected attack traffic may be blocked, challenged or rate-limited'
		),
	},
	{
		key: 'continue',
		title: __( 'Continue' ),
		text: __(
			'Allowed requests continue to WordPress and its Durabl security controls'
		),
	},
];

/** "Protection across network layers" tiles. */
export const layers = () => [
	{
		key: 'l3',
		Icon: NetworkIcon,
		title: __( 'Layer 3 · Network' ),
		text: __(
			'Mitigates ICMP floods, fragmentation abuse and bandwidth-targeting reflection attacks'
		),
	},
	{
		key: 'l4',
		Icon: LinkLucideIcon,
		title: __( 'Layer 4 · Transport' ),
		text: __(
			'Mitigates TCP flood attacks, UDP floods and amplification traffic'
		),
	},
	{
		key: 'l7',
		Icon: GlobeLucideIcon,
		title: __( 'Layer 7 · Application' ),
		text: __(
			'Filters HTTP/HTTPS floods, API abuse and automated request floods'
		),
	},
];

/** The chips under the global network's pitch. */
export const networkFeatures = () => [
	{ key: 'distributed', label: __( 'Distributed mitigation' ) },
	{ key: 'adaptive', label: __( 'Adaptive traffic controls' ) },
	{ key: 'visibility', label: __( 'Visibility in Durabl' ) },
];

/**
 * The map's region pins: each chip's top left corner on the map's 689 × 292
 * box (Figma 11418:310329).
 */
export const regions = () => [
	{ key: 'na', label: __( 'North America' ), left: 24, top: 76 },
	{ key: 'sa', label: __( 'South America' ), left: 73, top: 193 },
	{ key: 'eu', label: __( 'Europe' ), left: 403, top: 44 },
	{ key: 'as', label: __( 'Asia' ), left: 507, top: 90 },
	{ key: 'au', label: __( 'Australia' ), left: 538, top: 205 },
];

/** The edge network's figures. */
export const edgeStats = () => [
	{
		key: 'mitigation',
		Icon: ClockLucideIcon,
		value: __( '< 3 s' ),
		label: __( 'Attack mitigation' ),
	},
	{
		key: 'latency',
		Icon: CircleGaugeIcon,
		value: __( '< 10 ms' ),
		label: __( 'Median edge latency' ),
	},
	{
		key: 'capacity',
		Icon: ServerIcon,
		value: __( '3.2 Tbps' ),
		label: __( 'Mitigation capacity' ),
	},
	{
		key: 'availability',
		Icon: ActivityIcon,
		value: __( '99.999%' ),
		label: __( 'Availability target' ),
	},
];

/** Infrastructure partners, in the design's order, each logo at its drawn size. */
export const PARTNERS = [
	{
		key: 'equinix',
		name: 'Equinix',
		logo: equinixLogo,
		width: 100,
		height: 48.36,
	},
	{
		key: 'lumen',
		name: 'Lumen',
		logo: lumenLogo,
		width: 99.21,
		height: 14.96,
	},
	{
		key: 'arelion',
		name: 'Arelion',
		logo: arelionLogo,
		width: 120,
		height: 45.41,
	},
	{
		key: 'cogent',
		name: 'Cogent',
		logo: cogentLogo,
		width: 100,
		height: 32.76,
	},
	{ key: 'retn', name: 'RETN', logo: retnLogo, width: 110, height: 22.89 },
	{ key: 'cisco', name: 'Cisco', logo: ciscoLogo, width: 92, height: 48.88 },
	{
		key: 'he',
		name: 'Hurricane Electric',
		logo: heLogo,
		width: 64,
		height: 64,
	},
	{ key: 'zayo', name: 'Zayo', logo: zayoLogo, width: 97.25, height: 32.11 },
	{ key: 'ntt', name: 'NTT', logo: nttLogo, width: 120, height: 39 },
];
