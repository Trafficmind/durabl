import { __ } from 'lib/i18n';
import {
	ActivityIcon,
	ChartSplineIcon,
	CheckLucideIcon,
	CircleAlertIcon,
	CircleGaugeIcon,
	CircleHelpIcon,
	FileTextIcon,
	FingerprintIcon,
	GlobeLucideIcon,
	LockLucideIcon,
	ShieldCheckIcon,
	SparklesIcon,
	XIcon,
} from 'assets/icons';

export const Tones = {
	SUCCESS: 'success',
	CAUTION: 'caution',
	CRITICAL: 'critical',
	ACCENT: 'accent',
};

// The design draws its icons at a 1.3px stroke whatever their size. Most are
// Lucide's 24-unit grid; `box` names another one. Device's fingerprint carries
// its own stroke.
export const iconStroke = ( size, box = 24 ) => ( 1.3 * box ) / size;

// Column labels across the top of the diagram, at the design's x offsets.
export const STAGES = [
	{ key: 'incoming', left: 0, label: __( 'Incoming traffic' ) },
	{ key: 'edge', left: 125, label: __( 'Trafficmind edge' ) },
	{ key: 'inspection', left: 298, label: __( 'Traffic inspection' ) },
	{ key: 'signals', left: 463, label: __( 'Bot signals' ) },
	{ key: 'decision', left: 649, label: __( 'Decision' ) },
	{ key: 'site', left: 821, label: __( 'Your WordPress site' ) },
];

export const VERDICTS = [
	{
		key: 'legitimate',
		Icon: CheckLucideIcon,
		tone: Tones.SUCCESS,
		label: __( 'Legitimate' ),
	},
	{
		key: 'suspicious',
		Icon: CircleAlertIcon,
		tone: Tones.CAUTION,
		label: __( 'Suspicious' ),
	},
	{
		key: 'malicious',
		Icon: XIcon,
		tone: Tones.CRITICAL,
		label: __( 'Malicious' ),
	},
];

export const SIGNALS = [
	{ key: 'behavior', Icon: ActivityIcon, label: __( 'Behavior' ) },
	{ key: 'device', Icon: FingerprintIcon, label: __( 'Device' ) },
	{ key: 'tls', Icon: LockLucideIcon, label: __( 'TLS' ) },
	{ key: 'ip', Icon: GlobeLucideIcon, label: __( 'IP reputation' ) },
];

export const DECISIONS = [
	{
		key: 'block',
		Icon: XIcon,
		tone: Tones.CRITICAL,
		label: __( 'Block' ),
	},
	{
		key: 'challenge',
		Icon: CircleHelpIcon,
		tone: Tones.CAUTION,
		label: __( 'Challenge' ),
	},
	{
		key: 'rate-limit',
		Icon: CircleGaugeIcon,
		tone: Tones.ACCENT,
		label: __( 'Rate limit' ),
	},
	{
		key: 'allow',
		Icon: CheckLucideIcon,
		tone: Tones.SUCCESS,
		label: __( 'Allow' ),
	},
];

export const STEPS = [
	{
		key: 'route',
		title: __( 'Route' ),
		text: __( 'Requests are routed to a nearby Trafficmind edge location' ),
	},
	{
		key: 'score',
		title: __( 'Score' ),
		text: __(
			'Behavioral, device, TLS and IP signals contribute to a bot score'
		),
	},
	{
		key: 'mitigate',
		title: __( 'Mitigate' ),
		text: __(
			'Suspicious bots may be blocked, challenged or rate-limited'
		),
	},
	{
		key: 'continue',
		title: __( 'Continue' ),
		text: __( 'Allowed visitors and verified bots continue to your site' ),
	},
];

export const BENEFITS = [
	{
		key: 'detection',
		Icon: SparklesIcon,
		title: __( 'AI-powered detection' ),
		text: __(
			'Identifies automated traffic that changes IP addresses or imitates browsers'
		),
	},
	{
		key: 'analytics',
		Icon: ChartSplineIcon,
		title: __( 'Traffic analytics' ),
		text: __( 'Compare requests by outcome during the selected period' ),
	},
	{
		key: 'logs',
		Icon: FileTextIcon,
		box: 18,
		title: __( 'Detection logs' ),
		text: __(
			'Review detection decisions, bot scores and contributing signals'
		),
	},
	{
		key: 'mitigation',
		Icon: ShieldCheckIcon,
		box: 18,
		title: __( 'Bot mitigation' ),
		text: __(
			'Mitigates scraping, credential stuffing and spam at the edge'
		),
	},
];
