import { __ } from 'lib/i18n';
import { RATE_LIMIT_ACTION } from './rateLimit';

export {
	RATE_LIMIT_ACTION,
	RATE_LIMIT_DEFAULTS,
	RATE_LIMIT_THRESHOLD,
} from './rateLimit';

export const ACTION_TYPE_OPTIONS = [
	{ value: 'challenge', label: __( 'Challenge' ) },
	{ value: 'block', label: __( 'Block' ) },
];

// Rate limit is set by the scoring rule only, not by a manual action.
export const SCORING_ACTION_OPTIONS = [
	...ACTION_TYPE_OPTIONS,
	{ value: RATE_LIMIT_ACTION, label: __( 'Rate limit' ) },
];

// The same periods as the WAF rate limiting rules, in milliseconds.
export const RATE_LIMIT_INTERVAL_OPTIONS = [
	{ value: 100, label: __( '100 ms' ) },
	{ value: 500, label: __( '500 ms' ) },
	{ value: 1000, label: __( '1 second' ) },
	{ value: 5000, label: __( '5 seconds' ) },
	{ value: 10000, label: __( '10 seconds' ) },
	{ value: 30000, label: __( '30 seconds' ) },
	{ value: 60000, label: __( '1 minute' ) },
];

export const DURATION_OPTIONS = [
	{ value: 900, label: __( '15 min' ) },
	{ value: 1800, label: __( '30 min' ) },
	{ value: 3600, label: __( '1 hour' ) },
	{ value: 21600, label: __( '6 hours' ) },
	{ value: 43200, label: __( '12 hours' ) },
	{ value: 86400, label: __( '24 hours' ) },
	{ value: 604800, label: __( '7 days' ) },
	{ value: 2592000, label: __( '30 days' ) },
];

export const MODE_OPTIONS = [
	{ value: 'disabled', label: __( 'Disabled' ) },
	{ value: 'default', label: __( 'Use default' ) },
	{ value: 'custom', label: __( 'Custom' ) },
];

export const CATEGORY_TYPES = [
	{ value: 'ip', label: __( 'IP' ) },
	{ value: 'asn', label: __( 'ASN' ) },
];
