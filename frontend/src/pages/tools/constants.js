import { __, sprintf } from 'lib/i18n';
import { getCountryOptions } from '../../lib/countries';
import { systemTypeLabel } from '../../lib/securityEventLabels';

// The `?subpage=` slugs. `live-traffic` and `ip-detection` are linked from the
// Dashboard checklist and the undeclared-proxy notice, so they never change —
// IP Detection is a section of Settings now, reached through `TAB_ALIASES`.
// Whois Lookup, Password Tool and Visitor Lockout are no longer tabs: their
// slugs open the header's panels (`PANEL_SUBPAGES` in `hooks/useToolsPage.js`).
export const TABS = {
	SETTINGS: 'settings',
	LIVE_TRAFFIC: 'live-traffic',
	AUDIT_LOG: 'audit-log',
	WHOIS_LOOKUP: 'whois-lookup',
	IP_DETECTION: 'ip-detection',
	PASSWORD_TOOL: 'password-tool',
	VISITOR_LOCKOUT: 'visitor-lockout',
	SITE_INFORMATION: 'site-information',
	DATABASE: 'database',
	IMPORT_EXPORT: 'import-export',
};

// Email Notifications moved to Settings; a link to its old tab still lands on
// that card (see `index.jsx`) — the anchor Settings gives it.
export const MOVED_TABS = {
	'email-notifications': 'email-notifications',
};

// A `?subpage=` this page answers with another tab: IP Detection became the
// Client IP detection card of Settings, whose Detected IP block keeps the
// `#current-detection` anchor the links carry.
export const TAB_ALIASES = {
	[ TABS.IP_DETECTION ]: TABS.SETTINGS,
};

// Settings' Detected IP block: the anchor the Dashboard checklist, the PHP
// notice and Site Information's "Client IP settings" land on.
export const CURRENT_DETECTION_ID = 'current-detection';

export const TAB_LABELS = {
	[ TABS.SETTINGS ]: __( 'Settings' ),
	[ TABS.LIVE_TRAFFIC ]: __( 'Live Traffic' ),
	[ TABS.AUDIT_LOG ]: __( 'Audit Log' ),
	[ TABS.SITE_INFORMATION ]: __( 'Site Information' ),
	[ TABS.DATABASE ]: __( 'Database' ),
	[ TABS.IMPORT_EXPORT ]: __( 'Import/Export' ),
};

// The page title and subtitle each tab gives the header (Tools design boards).
// Live Traffic keeps the page's own header.
export const TAB_HEADERS = {
	[ TABS.SETTINGS ]: {
		title: __( 'Tools Settings' ),
		subtitle: __(
			'Configure traffic logging, visitor IP detection and maintenance mode'
		),
	},
	[ TABS.LIVE_TRAFFIC ]: {
		title: __( 'Live Traffic' ),
		subtitle: __(
			'Monitor requests in real time and manage suspicious IP addresses'
		),
	},
	[ TABS.AUDIT_LOG ]: {
		title: __( 'Audit Log' ),
		subtitle: __(
			'Track sign-ins, account changes, updates and settings changes'
		),
	},
	[ TABS.SITE_INFORMATION ]: {
		title: __( 'Site Information' ),
		subtitle: __(
			'Server, WordPress and Durabl details for troubleshooting and support requests'
		),
	},
	[ TABS.DATABASE ]: {
		title: __( 'Database' ),
		subtitle: __(
			'Review storage, create database backups and manage bulk replacements'
		),
	},
	[ TABS.IMPORT_EXPORT ]: {
		title: __( 'Import/Export' ),
		subtitle: __(
			'Transfer Durabl settings between sites, and export or import .htaccess and wp-config.php files'
		),
	},
};

export const GROUP_BY_OPTIONS = [
	{ value: '', label: __( 'No grouping' ) },
	{ value: 'ip', label: __( 'IP' ) },
	{ value: 'uri', label: __( 'URL' ) },
	{ value: 'system_type', label: __( 'Type' ) },
	{ value: 'response_status', label: __( 'HTTP Response Code' ) },
];

export const GROUP_VALUE_LABELS = {
	ip: __( 'IP' ),
	uri: __( 'URL' ),
	system_type: __( 'Type' ),
	response_status: __( 'HTTP Response Code' ),
};

export const GROUPED_COLUMNS = [
	{ column: 'group_value', label: __( 'Group' ) },
	{ column: 'requests', label: __( 'Requests' ) },
	{ column: 'proxied', label: __( 'Allowed' ) },
	{ column: 'blocked', label: __( 'Blocked' ) },
	{ column: 'challenged', label: __( 'Challenged' ) },
	{ column: 'last_seen', label: __( 'Last seen' ) },
];

/**
 * Returns the badge tone key for a system_type value: `badge-allow` (green),
 * `badge-block` (red) or `badge-challenge` (yellow). The keys are not CSS module
 * classes — `useLogDetails` maps them onto `BadgeTones`.
 *
 * @param {string} systemType the log row's system_type
 * @return {string} the tone key
 */
export const systemTypeBadgeClass = ( systemType ) => {
	if ( ! systemType || systemType === 'proxy' ) {
		return 'badge-allow';
	}
	if ( systemType.startsWith( 'challenge' ) ) {
		return 'badge-challenge';
	}
	return 'badge-block';
};

// The verdicts the plugin's own firewall records (`RequestLogType::SYSTEM_TYPES`
// without `proxy`), in the order the Security Event filter lists them. Each is
// named by the shared system type labels (`lib/securityEventLabels`), as on
// every other screen.
const LOCAL_VERDICTS = [
	'coraza_waf',
	'block_by_ip',
	'block_by_country',
	'block_by_custom_rule',
	'block_by_rate_limit',
	'block_by_ai_crawler',
	'block_by_login_limit',
	'block_by_missing_headers',
	'block_by_recaptcha',
	'challenge',
	'challenge_by_ip',
	'challenge_by_country',
	'challenge_by_custom_rule',
	'challenge_by_rate_limit',
];

const DOT_CLASS_BY_TONE = {
	'badge-allow': 'dot-green',
	'badge-block': 'dot-red',
	'badge-challenge': 'dot-yellow',
};

const HUMAN_DOT = { className: 'dot-green', tooltip: __( 'Human' ) };

// The dot a row's type draws: its colour follows the row's badge, its tooltip
// names the type.
export const ACTION_DOT = {
	proxy: HUMAN_DOT,
	'': HUMAN_DOT,
	...Object.fromEntries(
		LOCAL_VERDICTS.map( ( type ) => [
			type,
			{
				className: DOT_CLASS_BY_TONE[ systemTypeBadgeClass( type ) ],
				tooltip: systemTypeLabel( type ),
			},
		] )
	),
};

export const SYSTEM_TYPE_FILTER_OPTIONS = [
	{ value: 'proxy', label: __( 'Allowed' ) },
	...LOCAL_VERDICTS.map( ( value ) => ( {
		value,
		label: systemTypeLabel( value ),
	} ) ),
];

// What a request's result is called in its expanded row's header, by the tone
// key `systemTypeBadgeClass()` returns; the row's dot names the exact type.
export const RESULT_LABELS = {
	'badge-allow': __( 'Allowed' ),
	'badge-block': __( 'Blocked' ),
	'badge-challenge': __( 'Challenged' ),
};

// Filter chip definitions for the Live Traffic toolbar.
// `kind` controls what input the chip renders.
export const FILTER_DEFS = {
	ip: {
		label: __( 'IP' ),
		kind: 'text',
		placeholder: __( 'e.g. 192.168.1.1' ),
	},
	url: {
		label: __( 'URL' ),
		kind: 'text',
		placeholder: __( 'e.g. /wp-login.php' ),
	},
	system_type: {
		label: __( 'Security Event' ),
		kind: 'select',
		options: SYSTEM_TYPE_FILTER_OPTIONS,
	},
	response_status: {
		label: __( 'HTTP Response Code' ),
		kind: 'number',
		placeholder: __( 'e.g. 200' ),
	},
	user_id: {
		label: __( 'User ID' ),
		kind: 'number',
		placeholder: __( 'e.g. 1' ),
	},
	username: {
		label: __( 'Username' ),
		kind: 'text',
		placeholder: __( 'e.g. admin' ),
	},
	referer: {
		label: __( 'Referer' ),
		kind: 'text',
		placeholder: sprintf(
			/* translators: %s: an example domain. */
			__( 'e.g. %s' ),
			'example.com'
		),
	},
	user_agent: {
		label: __( 'User Agent' ),
		kind: 'text',
		placeholder: __( 'e.g. Mozilla/5.0' ),
	},
	country: {
		label: __( 'Country' ),
		kind: 'select',
		options: getCountryOptions(),
	},
	since: { label: __( 'From' ), kind: 'datetime', placeholder: '' },
	until: { label: __( 'To' ), kind: 'datetime', placeholder: '' },
};

// Display order for the Add Filter menu (and for chips when restoring state).
export const FILTER_ORDER = [
	'ip',
	'url',
	'system_type',
	'response_status',
	'user_id',
	'username',
	'referer',
	'user_agent',
	'country',
	'since',
	'until',
];
