import { __ } from 'lib/i18n';

export const RULE_TYPES = {
	URI_FULL: 'uri_full',
	URI: 'uri',
	URI_PATH: 'uri_path',
	URI_QUERY_STRING: 'uri_query_string',
	COOKIE: 'cookie',
	HOSTNAME: 'hostname',
	REFERER: 'referer',
	HTTP_VERSION: 'http_version',
	USER_AGENT: 'user_agent',
	X_FORWARDED_FOR: 'x_forwarded_for',
	FILE_EXTENSION: 'file_extension',
};

export const RULE_TYPES_LABELS = {
	[ RULE_TYPES.URI_FULL ]: __( 'URI full' ),
	[ RULE_TYPES.URI ]: __( 'URI' ),
	[ RULE_TYPES.URI_PATH ]: __( 'URI path' ),
	[ RULE_TYPES.URI_QUERY_STRING ]: __( 'URI query string' ),
	[ RULE_TYPES.COOKIE ]: __( 'Cookie' ),
	[ RULE_TYPES.HOSTNAME ]: __( 'Hostname' ),
	[ RULE_TYPES.REFERER ]: __( 'Referer' ),
	[ RULE_TYPES.HTTP_VERSION ]: __( 'HTTP version' ),
	[ RULE_TYPES.USER_AGENT ]: __( 'User Agent' ),
	[ RULE_TYPES.X_FORWARDED_FOR ]: __( 'X-Forwarded-For' ),
	[ RULE_TYPES.FILE_EXTENSION ]: __( 'File extension' ),
};

export const EXPRESSION_OPERATORS = {
	EQUALS: '==',
	DOES_NOT_EQUAL: '!=',
	CONTAINS: 'contains',
	DOES_NOT_CONTAIN: 'not contains',
	MATCHES_REGEX: 'matches',
	DOES_NOT_MATCH_REGEX: 'not matches',
	STARTS_WITH: 'startsWith',
	DOES_NOT_START_WITH: 'not startsWith',
	ENDS_WITH: 'endsWith',
	DOES_NOT_END_WITH: 'not endsWith',
	IS_IN: 'in',
	IS_NOT_IN: 'not in',
	GREATER_THAN: '>',
	LESS_THAN: '<',
	GREATER_THAN_OR_EQUAL_TO: '>=',
	LESS_THAN_OR_EQUAL_TO: '<=',
};

export const EXPRESSION_OPERATOR_LABELS = {
	'==': __( 'equals' ),
	'!=': __( 'does not equal' ),
	contains: __( 'contains' ),
	'not contains': __( 'does not contain' ),
	matches: __( 'matches regex' ),
	'not matches': __( 'does not match regex' ),
	startsWith: __( 'starts with' ),
	'not startsWith': __( 'does not start with' ),
	endsWith: __( 'ends with' ),
	'not endsWith': __( 'does not end with' ),
	in: __( 'is in' ),
	'not in': __( 'is not in' ),
	'>': __( 'greater than' ),
	'<': __( 'less than' ),
	'>=': __( 'greater than or equal to' ),
	'<=': __( 'less than or equal to' ),
};

const createBaseOperatorsList = ( extraOperators = [] ) => [
	EXPRESSION_OPERATORS.EQUALS,
	EXPRESSION_OPERATORS.DOES_NOT_EQUAL,
	EXPRESSION_OPERATORS.CONTAINS,
	EXPRESSION_OPERATORS.DOES_NOT_CONTAIN,
	EXPRESSION_OPERATORS.MATCHES_REGEX,
	EXPRESSION_OPERATORS.DOES_NOT_MATCH_REGEX,
	EXPRESSION_OPERATORS.STARTS_WITH,
	EXPRESSION_OPERATORS.DOES_NOT_START_WITH,
	EXPRESSION_OPERATORS.ENDS_WITH,
	EXPRESSION_OPERATORS.DOES_NOT_END_WITH,
	...extraOperators,
];

export const FIELD_OPERATORS = {
	[ RULE_TYPES.URI_FULL ]: createBaseOperatorsList(),
	[ RULE_TYPES.URI ]: createBaseOperatorsList(),
	[ RULE_TYPES.URI_PATH ]: createBaseOperatorsList( [
		EXPRESSION_OPERATORS.IS_IN,
		EXPRESSION_OPERATORS.IS_NOT_IN,
	] ),
	[ RULE_TYPES.URI_QUERY_STRING ]: createBaseOperatorsList(),
	[ RULE_TYPES.COOKIE ]: createBaseOperatorsList(),
	[ RULE_TYPES.FILE_EXTENSION ]: [
		EXPRESSION_OPERATORS.EQUALS,
		EXPRESSION_OPERATORS.DOES_NOT_EQUAL,
		EXPRESSION_OPERATORS.IS_IN,
		EXPRESSION_OPERATORS.IS_NOT_IN,
	],
	[ RULE_TYPES.HOSTNAME ]: createBaseOperatorsList( [
		EXPRESSION_OPERATORS.IS_IN,
		EXPRESSION_OPERATORS.IS_NOT_IN,
	] ),
	[ RULE_TYPES.REFERER ]: createBaseOperatorsList(),
	[ RULE_TYPES.HTTP_VERSION ]: [
		EXPRESSION_OPERATORS.EQUALS,
		EXPRESSION_OPERATORS.DOES_NOT_EQUAL,
		EXPRESSION_OPERATORS.IS_IN,
		EXPRESSION_OPERATORS.IS_NOT_IN,
	],
	[ RULE_TYPES.USER_AGENT ]: createBaseOperatorsList(),
	[ RULE_TYPES.X_FORWARDED_FOR ]: createBaseOperatorsList(),
};

export const FIELD_EXAMPLES = {
	[ RULE_TYPES.URI_FULL ]: {
		default: 'https://example.com/login?user=1',
		[ EXPRESSION_OPERATORS.MATCHES_REGEX ]:
			'https://test.com/docs/0[7-8]/$',
		[ EXPRESSION_OPERATORS.DOES_NOT_MATCH_REGEX ]:
			'https://test.com/docs/0[7-8]/$',
	},
	[ RULE_TYPES.URI ]: {
		default: '/content?page=1234',
		[ EXPRESSION_OPERATORS.MATCHES_REGEX ]: '?count=[0-9]',
		[ EXPRESSION_OPERATORS.DOES_NOT_MATCH_REGEX ]: '?count=[0-9]',
	},
	[ RULE_TYPES.URI_PATH ]: {
		default: '/content',
		[ EXPRESSION_OPERATORS.MATCHES_REGEX ]: '^/articles/200[7-8]/',
		[ EXPRESSION_OPERATORS.DOES_NOT_MATCH_REGEX ]: '^/articles/200[7-8]/',
	},
	[ RULE_TYPES.URI_QUERY_STRING ]: {
		default: 'page=1234',
		[ EXPRESSION_OPERATORS.MATCHES_REGEX ]: 'page=[0-9]',
		[ EXPRESSION_OPERATORS.DOES_NOT_MATCH_REGEX ]: 'page=[0-9]',
	},
	[ RULE_TYPES.FILE_EXTENSION ]: { default: 'mp3' },
	[ RULE_TYPES.COOKIE ]: {
		default: 'name = value',
		[ EXPRESSION_OPERATORS.MATCHES_REGEX ]: '_authverify=.*[0-5]{4}',
		[ EXPRESSION_OPERATORS.DOES_NOT_MATCH_REGEX ]: '_authverify=.*[0-5]{4}',
	},
	[ RULE_TYPES.HOSTNAME ]: {
		default: 'example.com',
		[ EXPRESSION_OPERATORS.MATCHES_REGEX ]: '(www.|blog.|).test.com',
		[ EXPRESSION_OPERATORS.DOES_NOT_MATCH_REGEX ]: '(www.|blog.|).test.com',
	},
	[ RULE_TYPES.REFERER ]: {
		default: 'example.com',
		[ EXPRESSION_OPERATORS.MATCHES_REGEX ]: '^http://test.com/page/(.*)',
		[ EXPRESSION_OPERATORS.DOES_NOT_MATCH_REGEX ]:
			'^http://test.com/page/(.*)',
	},
	[ RULE_TYPES.USER_AGENT ]: {
		default: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)...',
		[ EXPRESSION_OPERATORS.MATCHES_REGEX ]: '.*NT [6-9].*',
		[ EXPRESSION_OPERATORS.DOES_NOT_MATCH_REGEX ]: '.*NT [6-9].*',
	},
	[ RULE_TYPES.X_FORWARDED_FOR ]: { default: '192.0.2.0, 192.0.4.0' },
};

export const HTTP_VERSION_OPTIONS = [
	'HTTP/1.0',
	'HTTP/1.1',
	'HTTP/1.2',
	'HTTP/2',
	'HTTP/3',
	'SPDY/3.1',
];

export const RULE_TYPE_OPTIONS = Object.keys( RULE_TYPES ).map( ( key ) => ( {
	value: RULE_TYPES[ key ],
	label: RULE_TYPES_LABELS[ RULE_TYPES[ key ] ],
} ) );

export const DEFAULT_VALUES_BY_FIELD = {
	[ RULE_TYPES.HTTP_VERSION ]: HTTP_VERSION_OPTIONS[ 0 ],
};

export const CACHE_ELIGIBILITY_TYPES = {
	BYPASS: 'bypass',
	ELIGIBLE: 'eligible',
};

export const CACHE_ELIGIBILITY_OPTIONS = [
	{ value: CACHE_ELIGIBILITY_TYPES.BYPASS, label: __( 'Bypass cache' ) },
	{
		value: CACHE_ELIGIBILITY_TYPES.ELIGIBLE,
		label: __( 'Eligible for cache' ),
	},
];

export const MATCH_TYPES = { CUSTOM: 'custom', ALL: 'all' };

export const MATCH_TYPE_OPTIONS = [
	{ value: MATCH_TYPES.CUSTOM, label: __( 'Custom filter expression' ) },
	{ value: MATCH_TYPES.ALL, label: __( 'All incoming requests' ) },
];

export const EDGE_TTL_MODE_TYPES = {
	BYPASS_BY_DEFAULT: 'bypass_dy_default',
	RESPECT_ORIGIN: 'respect_origin',
	OVERRIDE_ORIGIN: 'override_origin',
};

export const BROWSER_TTL_MODE_TYPES = {
	BYPASS: 'bypass',
	RESPECT_ORIGIN: 'respect_origin',
	OVERRIDE_ORIGIN: 'override_origin',
};

export const RULES_BROWSER_TTL_OPTIONS = [
	{ value: 7200, label: __( '2 hours' ) },
	{ value: 10800, label: __( '3 hours' ) },
	{ value: 14400, label: __( '4 hours' ) },
	{ value: 18000, label: __( '5 hours' ) },
	{ value: 28800, label: __( '8 hours' ) },
	{ value: 43200, label: __( '12 hours' ) },
	{ value: 57600, label: __( '16 hours' ) },
	{ value: 72000, label: __( '20 hours' ) },
	{ value: 86400, label: __( '1 day' ) },
	{ value: 172800, label: __( '2 days' ) },
	{ value: 259200, label: __( '3 days' ) },
	{ value: 345600, label: __( '4 days' ) },
	{ value: 432000, label: __( '5 days' ) },
	{ value: 518400, label: __( '6 days' ) },
	{ value: 604800, label: __( '7 days' ) },
	{ value: 1209600, label: __( '14 days' ) },
	{ value: 2592000, label: __( '1 month' ) },
	{ value: 15552000, label: __( '6 months' ) },
	{ value: 31536000, label: __( '1 year' ) },
];

export const RULES_EDGE_TTL_OPTIONS = RULES_BROWSER_TTL_OPTIONS;

export const EDGE_TTL_MODE_OPTIONS = [
	{
		value: EDGE_TTL_MODE_TYPES.BYPASS_BY_DEFAULT,
		label: __( 'Use cache-control header if present, bypass if not' ),
	},
	{
		value: EDGE_TTL_MODE_TYPES.RESPECT_ORIGIN,
		label: __(
			'Use cache-control header if present, use default TTL if not'
		),
	},
	{
		value: EDGE_TTL_MODE_TYPES.OVERRIDE_ORIGIN,
		label: __( 'Ignore cache-control header and use this TTL' ),
	},
];

export const BROWSER_TTL_MODE_OPTIONS = [
	{ value: BROWSER_TTL_MODE_TYPES.BYPASS, label: __( 'Bypass cache' ) },
	{
		value: BROWSER_TTL_MODE_TYPES.RESPECT_ORIGIN,
		label: __( 'Respect origin TTL' ),
	},
	{
		value: BROWSER_TTL_MODE_TYPES.OVERRIDE_ORIGIN,
		label: __( 'Override origin and use this TTL' ),
	},
];

export const CACHE_RULE_TEMPLATES = [
	{
		type: 'cache-everything',
		title: __( 'Full content caching' ),
		description: __(
			'Apply caching rules to all requests for maximum coverage'
		),
		matchType: MATCH_TYPES.ALL,
		showOnEditPage: true,
		expression: '',
		cacheAction: CACHE_ELIGIBILITY_TYPES.ELIGIBLE,
	},
	{
		type: 'bypass-cache-everything',
		title: __( 'Bypass all caching' ),
		description: __(
			'Serve every request directly from the origin without using cache'
		),
		matchType: MATCH_TYPES.ALL,
		showOnEditPage: true,
		expression: '',
		cacheAction: CACHE_ELIGIBILITY_TYPES.BYPASS,
	},
	{
		type: 'cache-file-extensions',
		title: __( 'Common extension caching' ),
		description: __(
			'Restrict caching to standard file types using page-level logic'
		),
		matchType: MATCH_TYPES.CUSTOM,
		showOnEditPage: true,
		expression:
			'(file_extension in ["7z","avi","avif","apk","bin","bmp","bz2","class","css","csv","doc","docx","dmg","ejs","eot","eps","exe","flac","gif","gz","ico","iso","jar","jpg","jpeg","js","mid","midi","mkv","mp3","mp4","ogg","otf","pdf","pict","pls","png","ppt","pptx","ps","rar","svg","svgz","swf","tar","tif","tiff","ttf","webm","webp","woff","woff2","xls","xlsx","zip","zst"])',
		cacheAction: CACHE_ELIGIBILITY_TYPES.ELIGIBLE,
	},
	{
		type: 'bypass-cache-on-cookie',
		title: __( 'Bypass cache on cookie' ),
		description: __(
			'Bypass cache for requests containing specific cookies.'
		),
		matchType: MATCH_TYPES.CUSTOM,
		showOnEditPage: false,
		expression: '(cookie contains "test-cookie")',
		cacheAction: CACHE_ELIGIBILITY_TYPES.BYPASS,
	},
	{
		type: 'set-edge-cache-time',
		title: __( 'Set edge cache time' ),
		description: __(
			'Cache responses with status code between 200 and 599 on the Trafficmind edge.'
		),
		matchType: MATCH_TYPES.ALL,
		showOnEditPage: false,
		expression: '',
		cacheAction: CACHE_ELIGIBILITY_TYPES.ELIGIBLE,
		edgeTTL: { mode: EDGE_TTL_MODE_TYPES.OVERRIDE_ORIGIN, default: 86400 },
	},
	{
		type: 'set-browser-cache-time',
		title: __( 'Set browser cache time' ),
		description: __( 'Adjust how long a browser should cache a resource.' ),
		matchType: MATCH_TYPES.ALL,
		showOnEditPage: false,
		expression: '',
		cacheAction: CACHE_ELIGIBILITY_TYPES.ELIGIBLE,
		browserTTL: {
			mode: BROWSER_TTL_MODE_TYPES.OVERRIDE_ORIGIN,
			default: 86400,
		},
	},
];
