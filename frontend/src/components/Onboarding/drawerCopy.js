import { __, _n, sprintf } from 'lib/i18n';
import {
	AdditionalKeys,
	SetupDrawerGroups,
	SetupDrawerSteps,
} from './onboardingSteps';

// Every string translated up front and chosen by key — a ternary between two
// `__()` calls folds into one call with a non-literal argument in the minified
// bundle, and both strings drop out of the catalogue.

export const GROUP_TITLES = {
	[ SetupDrawerGroups.FIREWALL ]: __( 'Firewall' ),
	[ SetupDrawerGroups.SIGN_IN ]: __( 'Sign-in security' ),
	[ SetupDrawerGroups.HARDENING ]: __( 'WordPress hardening' ),
	[ SetupDrawerGroups.MONITORING ]: __( 'Monitoring' ),
};

// Each step's title, and its line while pending and once done.
export const STEP_COPY = {
	[ SetupDrawerSteps.IP_DETECTION ]: {
		title: __( 'Configure visitor IP detection' ),
		pending: __(
			'Confirm that visitor IP addresses are detected correctly and configure trusted proxies if you use a proxy or CDN'
		),
		done: __( 'Visitor IP addresses are detected correctly' ),
	},
	[ SetupDrawerSteps.FIREWALL ]: {
		title: __( 'Set firewall mode to Blocking' ),
		pending: __(
			'The firewall is in Detection Only mode. Matching requests are logged but not blocked'
		),
		done: __( 'The firewall blocks matching requests' ),
	},
	[ SetupDrawerSteps.TWO_FACTOR ]: {
		title: __( 'Set up two-factor authentication' ),
		pending: __(
			'Your account does not have two-factor authentication enabled'
		),
		done: __( 'Your account has two-factor authentication enabled' ),
	},
	[ SetupDrawerSteps.ADMIN_TWO_FACTOR ]: {
		title: __( 'Require 2FA for administrators' ),
		// Without the per-role count (a large network).
		pending: __(
			'Two-factor authentication is optional for administrators'
		),
		done: __( 'Administrators must use two-factor authentication' ),
	},
	[ SetupDrawerSteps.BRUTE_FORCE ]: {
		title: __( 'Enable brute-force protection' ),
		pending: __(
			'Block IP addresses after repeated failed sign-in attempts'
		),
		done: __(
			'IP addresses are blocked after repeated failed sign-in attempts'
		),
	},
	[ SetupDrawerSteps.HARDENING ]: {
		title: __( 'Apply site hardening' ),
		pending: __( 'Recommended hardening settings are turned off' ),
		done: __( 'Recommended hardening settings are turned on' ),
	},
	[ SetupDrawerSteps.SECURITY_HEADERS ]: {
		title: __( 'Enable essential security headers' ),
		pending: __(
			'X-Content-Type-Options, X-Frame-Options and Referrer-Policy are not sent on public pages'
		),
		done: __(
			'X-Content-Type-Options, X-Frame-Options and Referrer-Policy are sent on public pages'
		),
	},
	[ SetupDrawerSteps.FIRST_SCAN ]: {
		title: __( 'Run a security scan' ),
		pending: __(
			'Check for malware, vulnerabilities and configuration issues'
		),
		done: __( 'A security scan has run on this site' ),
	},
	[ SetupDrawerSteps.UPLOAD_CHECK ]: {
		title: __( 'Block malware uploads' ),
		pending: __(
			'Refuse uploaded code files that match a known malware signature'
		),
		done: __(
			'Uploaded code files that match a known malware signature are refused'
		),
	},
};

/**
 * A pending step's line where it has a count or a state of its own to say.
 *
 * @param {Object} step {@see buildSetupSteps}
 * @return {?string} the line, or `null` to use the step's own
 */
export const countedLine = ( step ) => {
	if ( SetupDrawerSteps.FIREWALL === step.key && step.off ) {
		return FIREWALL_OFF;
	}
	if ( SetupDrawerSteps.ADMIN_TWO_FACTOR === step.key && step.count ) {
		return sprintf(
			/* translators: 1: administrators without two-factor authentication, 2: all administrators */
			__( 'Administrators without 2FA: %1$d of %2$d' ),
			step.count.without,
			step.count.total
		);
	}
	if ( SetupDrawerSteps.HARDENING === step.key && step.count > 0 ) {
		return sprintf(
			/* translators: %d: number of recommended hardening settings turned off */
			_n(
				'%d recommended hardening setting is turned off',
				'%d recommended hardening settings are turned off',
				step.count
			),
			step.count
		);
	}
	return null;
};

const FIREWALL_OFF = __(
	'The firewall is off. Requests are not inspected or blocked'
);

// What a confirmed Apply says, per step.
export const APPLIED = {
	[ SetupDrawerSteps.FIREWALL ]: __( 'Firewall set to Blocking' ),
	[ SetupDrawerSteps.ADMIN_TWO_FACTOR ]: __(
		'Two-factor authentication required for administrators'
	),
	[ SetupDrawerSteps.BRUTE_FORCE ]: __( 'Brute force protection enabled' ),
	[ SetupDrawerSteps.HARDENING ]: __( 'Site hardening applied' ),
	[ SetupDrawerSteps.SECURITY_HEADERS ]: __(
		'Recommended security headers turned on'
	),
	[ SetupDrawerSteps.UPLOAD_CHECK ]: __( 'Malware uploads are blocked' ),
};

export const ADDITIONAL_COPY = {
	[ AdditionalKeys.CONNECT ]: {
		title: __( 'Connect your account' ),
		description: __( 'Enable account-based features and synchronization' ),
	},
	[ AdditionalKeys.RECONNECT ]: {
		title: __( 'Reconnect your account' ),
		description: __(
			'Trafficmind rejected the connection token. Reconnect to restore cloud features'
		),
	},
	[ AdditionalKeys.EDGE ]: {
		title: __( 'Enable edge protection' ),
		description: __(
			'DDoS protection, edge firewall, AI bot detection, edge caching and a free SSL certificate'
		),
	},
	[ AdditionalKeys.CDN ]: {
		title: __( 'Add a CDN' ),
		description: __( 'Serve static files from locations near visitors' ),
	},
	[ AdditionalKeys.FILE_SECURITY ]: {
		title: __( 'Enable File Security' ),
		description: __(
			'Full malware analysis and daily threat intelligence updates'
		),
	},
};

export const BUTTON_LABEL = {
	apply: __( 'Apply' ),
	applying: __( 'Applying…' ),
	scan: __( 'Scan now' ),
	scanning: __( 'Scanning…' ),
};
