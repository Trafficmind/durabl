import { __ } from 'lib/i18n';

import { humanizeKey, ownLabel } from '../../lib/humanizeKey';
import { requestTypeLabel } from '../../lib/mappings';
import { WafSource } from '../../lib/wafSource';

// Re-exported so the page keeps one import; owned by `lib/wafSource`.
export { WafSource };

export const RULE_TYPES = {
	IP: 'ips',
	SUBNET: 'subnets',
	COUNTRY: 'countries',
};

export const RULE_TYPE_LABELS = {
	[ RULE_TYPES.IP ]: __( 'IP' ),
	[ RULE_TYPES.SUBNET ]: __( 'Subnet' ),
	[ RULE_TYPES.COUNTRY ]: __( 'Country' ),
};

export const RULE_ACTIONS = {
	BLOCK: 'block',
	ALLOW: 'allow',
	CHALLENGE: 'challenge',
};

// The one place a WAF rule action is named: access rules, custom rules, rate
// limits and the action badge all read it. Each rule type offers a subset
// (its `*_ACTIONS`); its `*_ACTION_LABELS` is picked from here, never retyped.
// The panel's web-server ban reaches the screens as `block`
// (`WafRuleMappingTrait`); its administrator-only network-level ban is outside
// the plugin's contract (`WafActionContractTest`) and is not named here.
export const WAF_ACTION_LABELS = {
	block: __( 'Block' ),
	challenge: __( 'Challenge' ),
	allow: __( 'Allow' ),
	log: __( 'Log' ),
};

const actionLabelsOf = ( actions ) =>
	Object.fromEntries(
		Object.values( actions ).map( ( action ) => [
			action,
			WAF_ACTION_LABELS[ action ],
		] )
	);

export const RULE_ACTION_LABELS = actionLabelsOf( RULE_ACTIONS );

export const RULE_SCOPES = {
	ZONE: 'zone',
	ACCOUNT: 'account',
};

export const RULE_SCOPE_LABELS = {
	[ RULE_SCOPES.ZONE ]: __( 'Zone' ),
	[ RULE_SCOPES.ACCOUNT ]: __( 'Account' ),
};

// The access-rule sources each rule set's source filter offers, in its order.
// The label maps below only name a source; a source they name is never offered
// for that reason alone (`advanced/hooks/sourceOptions.js`).
export const LOCAL_RULE_SOURCES = [ 'manual', 'auto', 'ip_blacklist' ];

export const REMOTE_RULE_SOURCES = [
	'manual',
	'manual_custom',
	'script',
	'web_server',
	'bot_detection',
	'manual_bot_detection',
	'waf_autoban',
];

// Access-rule sources of the plugin's own rule set.
export const LOCAL_RULE_SOURCE_LABELS = {
	manual: __( 'Manual' ),
	auto: __( 'Automatic' ),
	ip_blacklist: __( 'IP Blacklist' ),
};

// Access-rule sources the panel reports for a connected site.
export const REMOTE_RULE_SOURCE_LABELS = {
	manual: __( 'Manual' ),
	manual_custom: __( 'Manual (custom rule)' ),
	script: __( 'Script' ),
	web_server: __( 'Web server' ),
	bot_detection: __( 'Bot detection' ),
	manual_bot_detection: __( 'Bot detection (manual)' ),
	waf_autoban: __( 'WAF Autoban' ),
};

// Every source's label, for a rule's badge whichever set it comes from.
export const RULE_SOURCE_LABELS = {
	...LOCAL_RULE_SOURCE_LABELS,
	...REMOTE_RULE_SOURCE_LABELS,
};

const UNKNOWN_SOURCE = __( 'Unknown' );

/**
 * What an access rule's source badge reads: the source's label from either
 * set, matched exactly; a source neither set names yet in its readable form
 * (`lib/humanizeKey`, `new_source` → "New source"); an empty or missing
 * source as "Unknown". Never the raw key.
 *
 * @param {*} source the rule's `source`
 * @return {string} the label
 */
export const ruleSourceLabel = ( source ) =>
	ownLabel( RULE_SOURCE_LABELS, String( source ?? '' ) ) ??
	( humanizeKey( source ) || UNKNOWN_SOURCE );

export const CUSTOM_RULE_ACTIONS = {
	CHALLENGE: 'challenge',
	BLOCK: 'block',
	ALLOW: 'allow',
};

export const CUSTOM_RULE_ACTION_LABELS = actionLabelsOf( CUSTOM_RULE_ACTIONS );

export const CUSTOM_WAF_RULE_TYPES = {
	COUNTRY: 'ip.geoip.country',
	URI: 'http.request.uri',
	URI_PATH: 'http.request.uri.path',
	URI_QUERY_STRING: 'http.request.uri.query',
	COOKIE: 'http.cookie',
	IP: 'ip.src',
	REFERER: 'http.referer',
	REQUEST_METHOD: 'http.request.method',
	HTTP_VERSION: 'http.request.version',
	USER_AGENT: 'http.user_agent',
	X_FORWARDED_FOR: 'http.x_forwarded_for',
	MIME_TYPE: 'http.request.mime_type',
	// Read at the Trafficmind edge only: offered while the rules live in the zone.
	JA4: 'tls.ja4',
};

export const CUSTOM_WAF_RULE_TYPES_LABELS = {
	[ CUSTOM_WAF_RULE_TYPES.COUNTRY ]: __( 'Country' ),
	[ CUSTOM_WAF_RULE_TYPES.URI ]: __( 'URI' ),
	[ CUSTOM_WAF_RULE_TYPES.URI_PATH ]: __( 'URI Path' ),
	[ CUSTOM_WAF_RULE_TYPES.URI_QUERY_STRING ]: __( 'URI Query String' ),
	[ CUSTOM_WAF_RULE_TYPES.COOKIE ]: __( 'Cookie' ),
	[ CUSTOM_WAF_RULE_TYPES.IP ]: __( 'IP Address' ),
	[ CUSTOM_WAF_RULE_TYPES.REFERER ]: __( 'Referer' ),
	[ CUSTOM_WAF_RULE_TYPES.REQUEST_METHOD ]: __( 'Request Method' ),
	[ CUSTOM_WAF_RULE_TYPES.HTTP_VERSION ]: __( 'HTTP Version' ),
	[ CUSTOM_WAF_RULE_TYPES.USER_AGENT ]: __( 'User Agent' ),
	[ CUSTOM_WAF_RULE_TYPES.X_FORWARDED_FOR ]: __( 'X-Forwarded-For' ),
	[ CUSTOM_WAF_RULE_TYPES.MIME_TYPE ]: __( 'MIME Type' ),
	[ CUSTOM_WAF_RULE_TYPES.JA4 ]: __( 'JA4 Fingerprint' ),
};

export const RATE_LIMIT_WAF_TYPES = {
	EXPRESSION: 'expression',
	DOMAIN: 'domain',
	LINKS: 'links',
};

export const RATE_LIMIT_WAF_TYPE_LABELS = {
	[ RATE_LIMIT_WAF_TYPES.EXPRESSION ]: __( 'Custom Expression' ),
	[ RATE_LIMIT_WAF_TYPES.DOMAIN ]: __( 'Entire Domain' ),
	[ RATE_LIMIT_WAF_TYPES.LINKS ]: __( 'Specific Links' ),
};

export const EXPRESSION_OPERATORS = {
	EQ: 'eq',
	NEQ: 'ne',
	CONTAINS: 'contains',
	STARTS_WITH: 'starts_with',
	NOT_STARTS_WITH: 'not starts_with',
	ENDS_WITH: 'ends_with',
	MATCHES: 'matches',
	IN: 'in',
	NOT_IN: 'not in',
};

export const EXPRESSION_OPERATOR_LABELS = {
	[ EXPRESSION_OPERATORS.EQ ]: __( 'equals' ),
	[ EXPRESSION_OPERATORS.NEQ ]: __( 'does not equal' ),
	[ EXPRESSION_OPERATORS.CONTAINS ]: __( 'contains' ),
	[ EXPRESSION_OPERATORS.STARTS_WITH ]: __( 'starts with' ),
	[ EXPRESSION_OPERATORS.NOT_STARTS_WITH ]: __( 'does not start with' ),
	[ EXPRESSION_OPERATORS.ENDS_WITH ]: __( 'ends with' ),
	[ EXPRESSION_OPERATORS.MATCHES ]: __( 'matches regex' ),
	[ EXPRESSION_OPERATORS.IN ]: __( 'is in' ),
	[ EXPRESSION_OPERATORS.NOT_IN ]: __( 'is not in' ),
};

// Operators whose value is a list (rendered as a MultiSelect, stored/compiled
// as a `{...}` set) rather than a single scalar value.
export const MULTI_VALUE_OPERATORS = [
	EXPRESSION_OPERATORS.IN,
	EXPRESSION_OPERATORS.NOT_IN,
];

export const CUSTOM_RULES_FIELD_OPERATORS = {
	[ CUSTOM_WAF_RULE_TYPES.COUNTRY ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.IN,
		EXPRESSION_OPERATORS.NOT_IN,
	],
	[ CUSTOM_WAF_RULE_TYPES.URI ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.CONTAINS,
		EXPRESSION_OPERATORS.STARTS_WITH,
		EXPRESSION_OPERATORS.ENDS_WITH,
		EXPRESSION_OPERATORS.MATCHES,
	],
	[ CUSTOM_WAF_RULE_TYPES.URI_PATH ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.CONTAINS,
		EXPRESSION_OPERATORS.STARTS_WITH,
		EXPRESSION_OPERATORS.ENDS_WITH,
		EXPRESSION_OPERATORS.MATCHES,
	],
	[ CUSTOM_WAF_RULE_TYPES.URI_QUERY_STRING ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.CONTAINS,
		EXPRESSION_OPERATORS.MATCHES,
	],
	[ CUSTOM_WAF_RULE_TYPES.COOKIE ]: [
		EXPRESSION_OPERATORS.CONTAINS,
		EXPRESSION_OPERATORS.MATCHES,
	],
	[ CUSTOM_WAF_RULE_TYPES.IP ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.IN,
		EXPRESSION_OPERATORS.NOT_IN,
	],
	[ CUSTOM_WAF_RULE_TYPES.REFERER ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.CONTAINS,
		EXPRESSION_OPERATORS.MATCHES,
	],
	[ CUSTOM_WAF_RULE_TYPES.REQUEST_METHOD ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.IN,
		EXPRESSION_OPERATORS.NOT_IN,
	],
	[ CUSTOM_WAF_RULE_TYPES.HTTP_VERSION ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
	],
	[ CUSTOM_WAF_RULE_TYPES.USER_AGENT ]: [
		EXPRESSION_OPERATORS.CONTAINS,
		EXPRESSION_OPERATORS.STARTS_WITH,
		EXPRESSION_OPERATORS.ENDS_WITH,
		EXPRESSION_OPERATORS.MATCHES,
	],
	[ CUSTOM_WAF_RULE_TYPES.X_FORWARDED_FOR ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.IN,
		EXPRESSION_OPERATORS.NOT_IN,
		EXPRESSION_OPERATORS.CONTAINS,
	],
	[ CUSTOM_WAF_RULE_TYPES.MIME_TYPE ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.IN,
		EXPRESSION_OPERATORS.NOT_IN,
	],
	// A prefix of the first two parts matches a client whatever its extension
	// hash. `not starts_with` is offered for this field only: the server
	// compiles it for no other field.
	[ CUSTOM_WAF_RULE_TYPES.JA4 ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.STARTS_WITH,
		EXPRESSION_OPERATORS.NOT_STARTS_WITH,
		EXPRESSION_OPERATORS.IN,
		EXPRESSION_OPERATORS.NOT_IN,
	],
};

// Operators the server compiles for the listed fields only. A condition
// pairing one with another field is not parsed into the builder and stays in
// the raw editor.
export const FIELD_BOUND_OPERATORS = {
	[ EXPRESSION_OPERATORS.NOT_STARTS_WITH ]: [ CUSTOM_WAF_RULE_TYPES.JA4 ],
};

export const RATE_LIMIT_FIELD_OPERATORS = {
	[ CUSTOM_WAF_RULE_TYPES.COUNTRY ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.IN,
		EXPRESSION_OPERATORS.NOT_IN,
	],
	[ CUSTOM_WAF_RULE_TYPES.URI_PATH ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.CONTAINS,
		EXPRESSION_OPERATORS.STARTS_WITH,
		EXPRESSION_OPERATORS.ENDS_WITH,
		EXPRESSION_OPERATORS.MATCHES,
	],
	[ CUSTOM_WAF_RULE_TYPES.IP ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.IN,
		EXPRESSION_OPERATORS.NOT_IN,
	],
	[ CUSTOM_WAF_RULE_TYPES.USER_AGENT ]: [
		EXPRESSION_OPERATORS.EQ,
		EXPRESSION_OPERATORS.NEQ,
		EXPRESSION_OPERATORS.CONTAINS,
		EXPRESSION_OPERATORS.STARTS_WITH,
		EXPRESSION_OPERATORS.ENDS_WITH,
		EXPRESSION_OPERATORS.MATCHES,
	],
};

export const FIELD_EXAMPLES = {
	[ CUSTOM_WAF_RULE_TYPES.COUNTRY ]: {
		[ EXPRESSION_OPERATORS.EQ ]: 'US',
		[ EXPRESSION_OPERATORS.NEQ ]: 'CN',
		[ EXPRESSION_OPERATORS.IN ]: 'US, GB, DE',
		[ EXPRESSION_OPERATORS.NOT_IN ]: 'CN, RU',
	},
	[ CUSTOM_WAF_RULE_TYPES.IP ]: {
		[ EXPRESSION_OPERATORS.EQ ]: '192.168.1.1',
		[ EXPRESSION_OPERATORS.NEQ ]: '10.0.0.1',
		[ EXPRESSION_OPERATORS.IN ]: '192.168.1.1, 10.0.0.1',
		[ EXPRESSION_OPERATORS.NOT_IN ]: '1.1.1.1',
	},
	[ CUSTOM_WAF_RULE_TYPES.URI_PATH ]: {
		[ EXPRESSION_OPERATORS.EQ ]: '/admin',
		[ EXPRESSION_OPERATORS.NEQ ]: '/login',
		[ EXPRESSION_OPERATORS.CONTAINS ]: 'wp-admin',
		[ EXPRESSION_OPERATORS.STARTS_WITH ]: '/api/',
		[ EXPRESSION_OPERATORS.ENDS_WITH ]: '.php',
	},
	[ CUSTOM_WAF_RULE_TYPES.USER_AGENT ]: {
		[ EXPRESSION_OPERATORS.EQ ]: 'Mozilla/5.0',
		[ EXPRESSION_OPERATORS.NEQ ]: 'Googlebot/2.1',
		[ EXPRESSION_OPERATORS.CONTAINS ]: 'Mozilla/5.0',
		[ EXPRESSION_OPERATORS.STARTS_WITH ]: 'Mozilla',
		[ EXPRESSION_OPERATORS.ENDS_WITH ]: 'Safari',
		[ EXPRESSION_OPERATORS.MATCHES ]: '^Mozilla',
	},
	[ CUSTOM_WAF_RULE_TYPES.URI ]: {
		[ EXPRESSION_OPERATORS.EQ ]: '/api/v1/users',
		[ EXPRESSION_OPERATORS.NEQ ]: '/admin',
		[ EXPRESSION_OPERATORS.CONTAINS ]: 'wp-admin',
		[ EXPRESSION_OPERATORS.STARTS_WITH ]: '/api/',
		[ EXPRESSION_OPERATORS.ENDS_WITH ]: '.php',
		[ EXPRESSION_OPERATORS.MATCHES ]: '^/api/v[0-9]+/',
	},
	[ CUSTOM_WAF_RULE_TYPES.URI_QUERY_STRING ]: {
		[ EXPRESSION_OPERATORS.EQ ]: 'id=1',
		[ EXPRESSION_OPERATORS.NEQ ]: 'debug=true',
		[ EXPRESSION_OPERATORS.CONTAINS ]: 'token=',
		[ EXPRESSION_OPERATORS.MATCHES ]: '^id=[0-9]+',
	},
	[ CUSTOM_WAF_RULE_TYPES.COOKIE ]: {
		[ EXPRESSION_OPERATORS.CONTAINS ]: 'session=',
		[ EXPRESSION_OPERATORS.STARTS_WITH ]: 'auth_',
		[ EXPRESSION_OPERATORS.ENDS_WITH ]: '_token',
		[ EXPRESSION_OPERATORS.MATCHES ]: '^session=[a-z0-9]+',
	},
	[ CUSTOM_WAF_RULE_TYPES.REFERER ]: {
		[ EXPRESSION_OPERATORS.EQ ]: 'https://example.com',
		[ EXPRESSION_OPERATORS.NEQ ]: 'https://spam.com',
		[ EXPRESSION_OPERATORS.CONTAINS ]: 'example.com',
		[ EXPRESSION_OPERATORS.STARTS_WITH ]: 'https://',
		[ EXPRESSION_OPERATORS.ENDS_WITH ]: '.com',
	},
	[ CUSTOM_WAF_RULE_TYPES.X_FORWARDED_FOR ]: {
		[ EXPRESSION_OPERATORS.EQ ]: '203.0.113.1',
		[ EXPRESSION_OPERATORS.NEQ ]: '198.51.100.1',
		[ EXPRESSION_OPERATORS.IN ]: '203.0.113.1, 198.51.100.1',
		[ EXPRESSION_OPERATORS.NOT_IN ]: '10.0.0.1',
	},
	[ CUSTOM_WAF_RULE_TYPES.MIME_TYPE ]: {
		[ EXPRESSION_OPERATORS.EQ ]: 'application/json',
		[ EXPRESSION_OPERATORS.NEQ ]: 'text/html',
		[ EXPRESSION_OPERATORS.CONTAINS ]: 'application/',
	},
	[ CUSTOM_WAF_RULE_TYPES.JA4 ]: {
		[ EXPRESSION_OPERATORS.EQ ]: 't13d1516h2_8daaf6152771_02713d6af862',
		[ EXPRESSION_OPERATORS.NEQ ]: 't13d1516h2_8daaf6152771_02713d6af862',
		[ EXPRESSION_OPERATORS.STARTS_WITH ]: 't13d1516h2_8daaf6152771',
		[ EXPRESSION_OPERATORS.NOT_STARTS_WITH ]: 't13d1516h2_8daaf6152771',
		[ EXPRESSION_OPERATORS.IN ]: 't13d1516h2_8daaf6152771_02713d6af862',
		[ EXPRESSION_OPERATORS.NOT_IN ]: 't13d1516h2_8daaf6152771_02713d6af862',
	},
};

export const HTTP_METHODS = [
	'GET',
	'POST',
	'PUT',
	'PATCH',
	'DELETE',
	'HEAD',
	'OPTIONS',
];

export const HTTP_VERSION_OPTIONS = [
	{ value: 'HTTP/1.0', label: __( 'HTTP/1.0' ) },
	{ value: 'HTTP/1.1', label: __( 'HTTP/1.1' ) },
	{ value: 'HTTP/2.0', label: __( 'HTTP/2.0' ) },
	{ value: 'HTTP/3.0', label: __( 'HTTP/3.0' ) },
];

// The request types a rate limit rule can match, in the form's order. The
// shared request type vocabulary (`lib/mappings` → `requestTypeLabel()`) names
// them; it never decides which types the form offers.
export const RATE_LIMIT_REQUEST_TYPES = [
	'fetch',
	'doc',
	'css',
	'js',
	'font',
	'img',
	'media',
	'ws',
];

export const contentTypeOptions = RATE_LIMIT_REQUEST_TYPES.map( ( value ) => ( {
	value,
	label: requestTypeLabel( value ),
} ) );

export const requestsIntervalTimeOptions = [
	{ value: '100ms', label: __( '100 ms' ) },
	{ value: '500ms', label: __( '500 ms' ) },
	{ value: '1s', label: __( '1 second' ) },
	{ value: '5s', label: __( '5 seconds' ) },
	{ value: '10s', label: __( '10 seconds' ) },
	{ value: '30s', label: __( '30 seconds' ) },
	{ value: '1m', label: __( '1 minute' ) },
];

export const actionTimeOptions = [
	{ value: '5m', label: __( '5 minutes' ) },
	{ value: '10m', label: __( '10 minutes' ) },
	{ value: '15m', label: __( '15 minutes' ) },
	{ value: '30m', label: __( '30 minutes' ) },
	{ value: '1h', label: __( '1 hour' ) },
	{ value: '4h', label: __( '4 hours' ) },
	{ value: '12h', label: __( '12 hours' ) },
	{ value: '24h', label: __( '24 hours' ) },
];

export const LIMIT_RULE_ACTIONS = {
	BLOCK: 'block',
	CHALLENGE: 'challenge',
};

export const LIMIT_RULE_ACTION_LABELS = actionLabelsOf( LIMIT_RULE_ACTIONS );
