import { __ } from 'lib/i18n';

/**
 * Step keys — mirror `OnboardingService::STEP_*`. The backend decides `done`
 * from each step's own signal; this module only names and links them.
 */
export const OnboardingStepKeys = {
	OWASP: 'owasp_block',
	IP_DETECTION: 'ip_detection',
	FIRST_SCAN: 'first_scan',
	PRIVACY: 'privacy',
	FIREWALL: 'configure_firewall',
	SCANNER: 'scanner_schedule',
	LIVE_TRAFFIC: 'live_traffic',
	CONNECT: 'connect',
};

// Every string translated up front and chosen by key — a ternary between two
// `__()` calls folds into one call with a non-literal argument in the minified
// bundle, and both strings drop out of the catalogue.
const STEP_COPY = {
	[ OnboardingStepKeys.OWASP ]: {
		title: __( 'Switch the OWASP firewall to Blocking' ),
		description: __(
			'The firewall is installed and inspecting requests, but it only blocks attacks once WAF mode is set to Blocking.'
		),
		action: __( 'Open OWASP settings' ),
		urlKey: 'waf',
		// The WAF Rules tab's "WAF mode" card scrolls itself into view.
		hash: 'owasp-mode',
	},
	[ OnboardingStepKeys.IP_DETECTION ]: {
		title: __( 'Check that visitor IPs are detected correctly' ),
		description: __(
			'Behind a proxy or load balancer every visitor can look like one address. Confirm the detected IP matches your own.'
		),
		action: __( 'Open IP Detection' ),
		urlKey: 'ipDetection',
		// The tab's "Current detection" card scrolls itself into view.
		hash: 'current-detection',
	},
	[ OnboardingStepKeys.FIRST_SCAN ]: {
		title: __( 'Run a security scan' ),
		description: __(
			'No scan has run yet. Run one now to see malware, vulnerability and configuration findings.'
		),
		action: __( 'Open Vulnerability Scanner' ),
		urlKey: 'scan',
	},
	[ OnboardingStepKeys.PRIVACY ]: {
		title: __( 'Review the privacy switches' ),
		description: __(
			'Choose which optional data lookups and sharing the plugin may use. Everything is off until you turn it on.'
		),
		action: __( 'Open Privacy and data' ),
		urlKey: 'settings',
		// Settings' Privacy and data card scrolls itself into view and highlights
		// itself (`hooks/useScrollToHash`).
		hash: 'privacy',
	},
	[ OnboardingStepKeys.FIREWALL ]: {
		title: __( 'Configure Web Firewall' ),
		description: __( 'Review and configure your firewall rules' ),
		action: __( 'Open Web Firewall' ),
		urlKey: 'waf',
		// Done while the OWASP mode is not Off; switching OWASP to Blocking finishes it.
	},
	[ OnboardingStepKeys.SCANNER ]: {
		title: __( 'Configure Malware Scanning' ),
		description: __( 'Choose scan options and a schedule' ),
		action: __( 'Open Vulnerability Scanner settings' ),
		// Scan → Settings, where the schedule switch is.
		urlKey: 'scanSettings',
	},
	[ OnboardingStepKeys.LIVE_TRAFFIC ]: {
		title: __( 'Enable live traffic monitoring' ),
		description: __( 'Record and review incoming requests' ),
		action: __( 'Open Live Traffic' ),
		urlKey: 'liveTraffic',
		// The All traffic tile of the Logging mode card — the choice that
		// completes the step (`ALL_TRAFFIC_ANCHOR`).
		hash: 'all-traffic',
	},
	[ OnboardingStepKeys.CONNECT ]: {
		title: __( 'Connect a free account' ),
		// Only what a free connection adds. The IP blacklist runs without an
		// account once its consent is granted (`IpBlacklistFirewall::is_enabled()`),
		// and the trusted-proxy ranges are fetched without one too, so neither
		// belongs here.
		description: __(
			'Sends scan reports through the Trafficmind email service and lets you add a subscription and the Trafficmind edge. Everything above works without it.'
		),
		action: __( 'Connect in Settings' ),
		urlKey: 'settings',
		// Settings' activation banner, whose first step is connecting, scrolls
		// itself into view.
		hash: 'connection',
		// Once connected the row stays, green, and says what it now adds.
		done: {
			title: __( 'Account connected' ),
			description: __(
				'Scan reports are sent through the Trafficmind email service.'
			),
			action: __( 'Open Settings' ),
		},
	},
};

const FALLBACK_URLS = {
	waf: 'admin.php?page=durabl-waf',
	ipDetection: 'admin.php?page=durabl-tools&subpage=ip-detection',
	scan: 'admin.php?page=durabl-scan',
	scanSettings: 'admin.php?page=durabl-scan&subpage=settings',
	settings: 'admin.php?page=durabl-settings',
	liveTraffic: 'admin.php?page=durabl-tools',
};

const withHash = ( url, hash ) => ( hash ? `${ url }#${ hash }` : url );

// The backend's list in its order (required steps, then the optional one),
// minus keys this build has no copy for.
const knownSteps = ( steps ) =>
	steps.filter( ( step ) => STEP_COPY[ step?.key ] );

/**
 * Join the backend's step list with its copy and link. Unknown keys (a newer
 * backend) are dropped rather than rendered without text.
 *
 * @param {Array}  steps     `status.steps` from `GET /onboarding`.
 * @param {Object} adminUrls `window.durabl.adminUrls`.
 * @return {Array} Step view models, in the backend's order.
 */
export const buildOnboardingSteps = ( steps, adminUrls = {} ) =>
	knownSteps( Array.isArray( steps ) ? steps : [] ).map( ( step ) => {
		const base = STEP_COPY[ step.key ];
		const copy = step.done && base.done ? { ...base, ...base.done } : base;
		return {
			key: step.key,
			title: copy.title,
			description: copy.description,
			actionLabel: copy.action,
			href: withHash(
				adminUrls[ copy.urlKey ] ?? FALLBACK_URLS[ copy.urlKey ],
				copy.hash
			),
			done: !! step.done,
			optional: !! step.optional,
			applicable: !! step.applicable,
		};
	} );

/**
 * Progress over every step, the optional connect step included — the design's
 * "N of 8". The backend's `complete` still counts the required steps alone.
 *
 * @param {Array} steps View models from {@see buildOnboardingSteps}.
 * @return {{done: number, total: number}} Steps done / total.
 */
export const onboardingProgress = ( steps ) => ( {
	done: steps.filter( ( step ) => step.done ).length,
	total: steps.length,
} );
