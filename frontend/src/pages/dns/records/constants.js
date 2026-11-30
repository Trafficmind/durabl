import { __, sprintf } from 'lib/i18n';

export const DNS_RECORD_TYPES = {
	A: 'A',
	AAAA: 'AAAA',
	CAA: 'CAA',
	CERT: 'CERT',
	CNAME: 'CNAME',
	DNSKEY: 'DNSKEY',
	DS: 'DS',
	HTTPS: 'HTTPS',
	LOC: 'LOC',
	MX: 'MX',
	NAPTR: 'NAPTR',
	NS: 'NS',
	PTR: 'PTR',
	SMIMEA: 'SMIMEA',
	SRV: 'SRV',
	SSHFP: 'SSHFP',
	SVCB: 'SVCB',
	TLSA: 'TLSA',
	TXT: 'TXT',
	URI: 'URI',
};

export const FIELDS_BY_DNS_RECORD_TYPE = {
	[ DNS_RECORD_TYPES.A ]: [ 'content', 'proxy_status' ],
	[ DNS_RECORD_TYPES.AAAA ]: [ 'content' ],
	[ DNS_RECORD_TYPES.CAA ]: [ 'flags', 'tag', 'value' ],
	[ DNS_RECORD_TYPES.CERT ]: [
		'cert_type',
		'key_tag',
		'algorithm',
		'certificate',
	],
	[ DNS_RECORD_TYPES.CNAME ]: [ 'content', 'proxy_status' ],
	[ DNS_RECORD_TYPES.DNSKEY ]: [
		'flags',
		'protocol',
		'algorithm',
		'public_key',
	],
	[ DNS_RECORD_TYPES.DS ]: [
		'key_tag',
		'algorithm',
		'digest_type',
		'digest',
	],
	[ DNS_RECORD_TYPES.HTTPS ]: [ 'priority', 'target', 'value' ],
	[ DNS_RECORD_TYPES.LOC ]: [ 'loc_fields' ],
	[ DNS_RECORD_TYPES.MX ]: [ 'priority', 'target' ],
	[ DNS_RECORD_TYPES.NAPTR ]: [
		'order',
		'preference',
		'flags',
		'service',
		'regex',
		'replacement',
	],
	[ DNS_RECORD_TYPES.NS ]: [ 'content' ],
	[ DNS_RECORD_TYPES.PTR ]: [ 'content' ],
	[ DNS_RECORD_TYPES.SMIMEA ]: [
		'usage',
		'selector',
		'matching_type',
		'certificate',
	],
	[ DNS_RECORD_TYPES.SRV ]: [ 'priority', 'weight', 'port', 'target' ],
	[ DNS_RECORD_TYPES.SSHFP ]: [
		'algorithm',
		'fingerprint_type',
		'fingerprint',
	],
	[ DNS_RECORD_TYPES.SVCB ]: [ 'priority', 'target', 'value' ],
	[ DNS_RECORD_TYPES.TLSA ]: [
		'usage',
		'selector',
		'matching_type',
		'certificate',
	],
	[ DNS_RECORD_TYPES.TXT ]: [ 'content' ],
	[ DNS_RECORD_TYPES.URI ]: [ 'priority', 'weight', 'target' ],
};

export const CONTENT_FIELD_LABELS_BY_TYPE = {
	[ DNS_RECORD_TYPES.A ]: __( 'IPv4 address' ),
	[ DNS_RECORD_TYPES.AAAA ]: __( 'IPv6 address' ),
	[ DNS_RECORD_TYPES.CNAME ]: __( 'Target' ),
	[ DNS_RECORD_TYPES.HTTPS ]: __( 'Target' ),
	[ DNS_RECORD_TYPES.NS ]: __( 'Nameserver' ),
	[ DNS_RECORD_TYPES.PTR ]: __( 'Domain name' ),
	[ DNS_RECORD_TYPES.SVCB ]: __( 'Target' ),
};

// Whole sentences, one per label above: a placeholder built as "Enter" plus the
// label cannot be translated.
export const CONTENT_FIELD_PLACEHOLDERS_BY_TYPE = {
	[ DNS_RECORD_TYPES.A ]: __( 'Enter IPv4 address' ),
	[ DNS_RECORD_TYPES.AAAA ]: __( 'Enter IPv6 address' ),
	[ DNS_RECORD_TYPES.CNAME ]: __( 'Enter target' ),
	[ DNS_RECORD_TYPES.HTTPS ]: __( 'Enter target' ),
	[ DNS_RECORD_TYPES.NS ]: __( 'Enter nameserver' ),
	[ DNS_RECORD_TYPES.PTR ]: __( 'Enter domain name' ),
	[ DNS_RECORD_TYPES.SVCB ]: __( 'Enter target' ),
};

export const NUMERIC_FIELD_CONFIG_BY_NAME = {
	cert_type: {
		label: __( 'Cert. type' ),
		placeholder: '0 - 65535',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	key_tag: {
		label: __( 'Key tag' ),
		placeholder: '0 - 65535',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	algorithm: {
		label: __( 'Algorithm' ),
		placeholder: '0 - 255',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 255, message: __( 'Maximum value is 255' ) },
		},
	},
	priority: {
		label: __( 'Priority' ),
		placeholder: '0 - 65535',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	lat_degrees: {
		label: __( 'Degrees' ),
		placeholder: '0 - 90',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 90, message: __( 'Maximum value is 90' ) },
		},
	},
	lat_minutes: {
		label: __( 'Minutes' ),
		placeholder: '0 - 60',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 60, message: __( 'Maximum value is 60' ) },
		},
	},
	lat_seconds: {
		label: __( 'Seconds' ),
		placeholder: '0 - 60',
		validation: {
			required: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 60, message: __( 'Maximum value is 60' ) },
		},
	},
	long_degrees: {
		label: __( 'Degrees' ),
		placeholder: '0 - 180',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 180, message: __( 'Maximum value is 180' ) },
		},
	},
	long_minutes: {
		label: __( 'Minutes' ),
		placeholder: '0 - 60',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 60, message: __( 'Maximum value is 60' ) },
		},
	},
	long_seconds: {
		label: __( 'Seconds' ),
		placeholder: '0 - 60',
		validation: {
			required: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 60, message: __( 'Maximum value is 60' ) },
		},
	},
	precision_horz: {
		label: __( 'Horizontal' ),
		placeholder: '0.01 - 65535',
		validation: {
			required: true,
			min: { value: 0.01, message: __( 'Minimum value is 0.01' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	precision_vert: {
		label: __( 'Vertical' ),
		placeholder: '0.01 - 65535',
		validation: {
			required: true,
			min: { value: 0.01, message: __( 'Minimum value is 0.01' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	altitude: {
		label: __( 'Altitude' ),
		placeholder: __( 'from -100000 to 42949672.95' ),
		validation: {
			required: true,
			min: { value: -100000, message: __( 'Minimum value is -100000' ) },
			max: {
				value: 42949672.95,
				message: __( 'Maximum value is 42949672.95' ),
			},
		},
	},
	size: {
		label: __( 'Size' ),
		placeholder: '0.01 - 65535',
		validation: {
			required: true,
			min: { value: 0.01, message: __( 'Minimum value is 0.01' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	order: {
		label: __( 'Order' ),
		placeholder: '0 - 65535',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	preference: {
		label: __( 'Preference' ),
		placeholder: '0 - 65535',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	usage: {
		label: __( 'Usage' ),
		placeholder: '0 - 255',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 255, message: __( 'Maximum value is 255' ) },
		},
	},
	selector: {
		label: __( 'Selector' ),
		placeholder: '0 - 255',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 255, message: __( 'Maximum value is 255' ) },
		},
	},
	matching_type: {
		label: __( 'Matching type' ),
		placeholder: '0 - 255',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 255, message: __( 'Maximum value is 255' ) },
		},
	},
	weight: {
		label: __( 'Weight' ),
		placeholder: '0 - 65535',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	port: {
		label: __( 'Port' ),
		placeholder: '0 - 65535',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 65535, message: __( 'Maximum value is 65535' ) },
		},
	},
	fingerprint_type: {
		label: __( 'Fingerprint type' ),
		placeholder: '0 - 255',
		validation: {
			required: true,
			integer: true,
			min: { value: 0, message: __( 'Minimum value is 0' ) },
			max: { value: 255, message: __( 'Maximum value is 255' ) },
		},
	},
};

export const TTL_SELECT_OPTIONS = {
	AUTO: { value: 0, label: __( 'Auto' ) },
	ONE_MINUTE: { value: 60, label: __( '1 min' ) },
	TWO_MINUTES: { value: 120, label: __( '2 min' ) },
	FIVE_MINUTES: { value: 300, label: __( '5 min' ) },
	TEN_MINUTES: { value: 600, label: __( '10 min' ) },
	FIFTEEN_MINUTES: { value: 900, label: __( '15 min' ) },
	THIRTY_MINUTES: { value: 1800, label: __( '30 min' ) },
	ONE_HOUR: { value: 3600, label: __( '1 hr' ) },
	TWO_HOURS: { value: 7200, label: __( '2 hr' ) },
	FIVE_HOURS: { value: 18000, label: __( '5 hr' ) },
	TWELVE_HOURS: { value: 43200, label: __( '12 hr' ) },
	ONE_DAY: { value: 86400, label: __( '1 Day' ) },
};

export const TAG_SELECT_OPTIONS = {
	ISSUE: { value: 'issue', label: __( 'Only allow specific hostnames' ) },
	ISSUEWILD: { value: 'issuewild', label: __( 'Only allow wildcards' ) },
	IODEF: {
		value: 'iodef',
		label: __(
			'Send violation reports to URL (http:, https:, or mailto:)'
		),
	},
};

export const PROTOCOL_SELECT_OPTIONS = {
	DNSSEC: { value: 3, label: __( '3 - DNSSEC' ) },
};

export const DIGEST_TYPE_SELECT_OPTIONS = {
	SHA_1: { value: 1, label: __( '1 - SHA-1' ) },
	SHA_256: { value: 2, label: __( '2 - SHA-256' ) },
	GOST_R_34: { value: 3, label: __( '3 – GOST R 34,11–94' ) },
	SHA_384: { value: 4, label: __( '4 - SHA-384' ) },
};

export const LATITUDE_DIRECTION_SELECT_OPTIONS = {
	NORTH: { value: 'N', label: __( 'North' ) },
	SOUTH: { value: 'S', label: __( 'South' ) },
};

export const LONGITUDE_DIRECTION_SELECT_OPTIONS = {
	NORTH: { value: 'E', label: __( 'East' ) },
	SOUTH: { value: 'W', label: __( 'West' ) },
};

export const MAIN_DNS_RECORD_FIELDS = [
	'record_name',
	'content',
	'type',
	'ttl',
	'proxy_status',
	'comment',
];

export const NUMERIC_FIELD_KEYS = [
	...Object.keys( NUMERIC_FIELD_CONFIG_BY_NAME ),
	'protocol',
	'digest_type',
];

export const STRING_FIELD_CONFIG_BY_NAME = {
	record_name: {
		label: __( 'Record name' ),
		placeholder: __( 'Use @ for root' ),
		validation: { required: true },
	},
	comment: {
		label: __( 'Comment' ),
		placeholder: __( 'Add a note…' ),
		validation: {
			maxLength: {
				value: 100,
				message: __( 'Comment cannot exceed 100 characters' ),
			},
		},
	},
	target: {
		label: __( 'Target' ),
		placeholder: __( 'Enter target' ),
		validation: { required: true },
	},
	value: {
		label: __( 'Value' ),
		placeholder: __(
			'E.g. alpn="h3,h2" ipv4hint="127.0.0.1" ipv6hint="::1"'
		),
		validation: {},
	},
	service: {
		label: __( 'Service' ),
		placeholder: __( 'E.g. E2U+sip' ),
		validation: { required: true },
	},
	regex: {
		label: __( 'RegEx' ),
		placeholder: sprintf(
			/* translators: %s: an example NAPTR regular expression. */
			__( 'E.g. %s' ),
			'!^.*$!sip:info@example.com!'
		),
		validation: {},
	},
	replacement: {
		label: __( 'Replacement' ),
		placeholder: __( 'Enter domain or .' ),
		validation: { required: true },
	},
};

export const SELECT_FIELD_CONFIG_BY_NAME = {
	type: {
		label: __( 'Type' ),
		options: Object.entries( DNS_RECORD_TYPES ).map( ( [ key, value ] ) => [
			key,
			{ value, label: value },
		] ),
	},
	ttl: {
		label: __( 'TTL' ),
		options: Object.entries( TTL_SELECT_OPTIONS ),
	},
	protocol: {
		label: __( 'Protocol' ),
		options: Object.entries( PROTOCOL_SELECT_OPTIONS ),
	},
	tag: {
		label: __( 'Tag' ),
		options: Object.entries( TAG_SELECT_OPTIONS ),
	},
	digest_type: {
		label: __( 'Digest' ),
		options: Object.entries( DIGEST_TYPE_SELECT_OPTIONS ),
	},
	lat_direction: {
		label: __( 'Direction' ),
		options: Object.entries( LATITUDE_DIRECTION_SELECT_OPTIONS ),
	},
	long_direction: {
		label: __( 'Direction' ),
		options: Object.entries( LONGITUDE_DIRECTION_SELECT_OPTIONS ),
	},
};
