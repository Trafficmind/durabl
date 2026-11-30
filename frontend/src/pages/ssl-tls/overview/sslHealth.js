import { __, _n, sprintf } from 'lib/i18n';

// Pure derivations over the SSL Labs report the server stores
// (`SslLabsReport::from_host()`): what the SSL Health cards show and in which order.

export const SEVERITY = {
	HIGH: 'high',
	MEDIUM: 'medium',
	LOW: 'low',
};

export const SEVERITY_LABELS = {
	[ SEVERITY.HIGH ]: __( 'High' ),
	[ SEVERITY.MEDIUM ]: __( 'Medium' ),
	[ SEVERITY.LOW ]: __( 'Low' ),
};

export const ISSUE_ACTIONS = {
	DISABLE_LEGACY_TLS: 'disable_legacy_tls',
	ADD_CAA: 'add_caa',
};

// The protocol chips, newest first; only those the server offers are shown.
export const PROTOCOL_CHIPS = [ 'TLS 1.3', 'TLS 1.2', 'TLS 1.1', 'TLS 1.0' ];

const LEGACY_PROTOCOLS = [ 'SSL 2.0', 'SSL 3.0', 'TLS 1.0', 'TLS 1.1' ];

export const isLegacyProtocol = ( name ) => LEGACY_PROTOCOLS.includes( name );

export const SCORE_ROWS = [
	{ key: 'certificate', label: __( 'Certificate' ) },
	{ key: 'protocol', label: __( 'Protocol support' ) },
	{ key: 'key_exchange', label: __( 'Key exchange' ) },
	{ key: 'cipher', label: __( 'Cipher strength' ) },
];

export const CHECK_GROUPS = [
	{
		key: 'certificate',
		title: __( 'Certificate' ),
		items: [
			{ key: 'trusted', label: __( 'Trusted by major browsers' ) },
			{ key: 'not_revoked', label: __( 'Not revoked' ) },
			{
				key: 'cert_transparency',
				label: __( 'Certificate Transparency' ),
			},
		],
	},
	{
		key: 'configuration',
		title: __( 'Configuration' ),
		items: [
			{ key: 'tls13', label: __( 'TLS 1.3 supported' ) },
			{
				key: 'old_tls_disabled',
				label: __( 'Old TLS versions disabled' ),
			},
			{ key: 'strong_ciphers', label: __( 'Strong ciphers only' ) },
			{ key: 'post_quantum', label: __( 'Post-quantum key exchange' ) },
			{ key: 'forward_secrecy', label: __( 'Forward secrecy' ) },
			{ key: 'hsts', label: __( 'HSTS enabled' ) },
			{ key: 'hsts_preloaded', label: __( 'HSTS preloaded' ) },
			{ key: 'ocsp_stapling', label: __( 'OCSP stapling' ) },
			{ key: 'caa', label: __( 'DNS CAA record' ) },
			{
				key: 'downgrade_prevention',
				label: __( 'Downgrade attack prevention' ),
			},
		],
	},
	{
		key: 'vulnerabilities',
		title: __( 'Known vulnerabilities' ),
		items: [
			{ key: 'heartbleed', label: __( 'Heartbleed' ) },
			{ key: 'poodle', label: __( 'POODLE' ) },
			{ key: 'robot', label: __( 'ROBOT' ) },
			{ key: 'ticketbleed', label: __( 'Ticketbleed' ) },
			{ key: 'openssl_ccs', label: __( 'OpenSSL CCS' ) },
			{ key: 'padding_oracle', label: __( 'OpenSSL Padding Oracle' ) },
			{ key: 'beast', label: __( 'BEAST' ) },
		],
	},
];

const VULNERABILITIES = CHECK_GROUPS[ 2 ].items.filter(
	( item ) => 'beast' !== item.key
);

// Who answered for the host when the report was taken (`SslLabsService::served_by()`);
// absent when that could not be told.
export const SERVED_BY = {
	EDGE: 'edge',
	ORIGIN: 'origin',
};

const LETS_ENCRYPT = /let.?s\s*encrypt/i;

const issuedByLetsEncrypt = ( report ) =>
	LETS_ENCRYPT.test( report?.certificate?.issuer ?? '' );

// Why a check does not apply to the certificate in the report, by check key.
const INAPPLICABLE_REASONS = {
	ocsp_stapling: __(
		'Let’s Encrypt discontinued OCSP in 2025, so an OCSP response is not available for stapling'
	),
};

/**
 * The checks that do not apply to the report's certificate, with the reason:
 * OCSP stapling for a Let's Encrypt certificate. Such a check is neither counted
 * nor reported as an issue; with any other issuer it is an ordinary check.
 *
 * @param {Object} report the stored SSL Labs report
 * @return {Object<string, string>} reason by check key
 */
export const inapplicableChecks = ( report ) =>
	issuedByLetsEncrypt( report )
		? { ocsp_stapling: INAPPLICABLE_REASONS.ocsp_stapling }
		: {};

/**
 * How many of the listed checks passed. An inconclusive check counts toward the
 * total and not toward the passed ones, so it never reads as a pass; one that
 * does not apply counts toward neither.
 *
 * @param {Object}        checks       report `checks`
 * @param {Array<string>} inapplicable keys of the checks that do not apply
 * @return {{passed: number, total: number}} the two counts
 */
export const countPassed = ( checks = {}, inapplicable = [] ) => {
	const keys = CHECK_GROUPS.flatMap( ( group ) =>
		group.items.map( ( item ) => item.key )
	).filter( ( key ) => ! inapplicable.includes( key ) );

	return {
		passed: keys.filter( ( key ) => true === checks[ key ] ).length,
		total: keys.length,
	};
};

// Every fixed issue title, translated once: a title is looked up, never chosen
// between two `__()` calls, which the minifier would fold out of the catalogue.
const ISSUE_TITLES = {
	trusted: __( 'The certificate is not trusted by browsers' ),
	not_revoked: __( 'The certificate has been revoked' ),
	old_tls_10_11: __( 'Outdated TLS 1.0 and TLS 1.1 protocols are enabled' ),
	beast: __( 'BEAST mitigation is unavailable for TLS 1.0' ),
	chain: __( 'The certificate chain has issues' ),
	forward_secrecy: __( 'Forward secrecy is not supported' ),
	hsts: __( 'HSTS is not enabled' ),
	ocsp_stapling: __( 'OCSP stapling is off' ),
	tls13: __( 'TLS 1.3 is not supported' ),
	downgrade_prevention: __( 'Downgrade attack prevention is missing' ),
	caa: __( 'No DNS CAA record found' ),
	hsts_preloaded: __( 'HSTS preload is not enabled' ),
	cert_transparency: __(
		'The certificate carries no Certificate Transparency proof'
	),
	post_quantum: __( 'No post-quantum key exchange' ),
};

// Checks whose failure is one fixed issue, in the order they are listed.
const SIMPLE_ISSUES = [
	{ key: 'trusted', severity: SEVERITY.HIGH },
	{ key: 'not_revoked', severity: SEVERITY.HIGH },
];

const LATE_ISSUES = [
	{ key: 'beast', severity: SEVERITY.MEDIUM },
	{ key: 'forward_secrecy', severity: SEVERITY.MEDIUM },
	{ key: 'hsts', severity: SEVERITY.MEDIUM },
	{ key: 'tls13', severity: SEVERITY.LOW },
	{ key: 'downgrade_prevention', severity: SEVERITY.LOW },
	{ key: 'ocsp_stapling', severity: SEVERITY.LOW },
	{ key: 'caa', severity: SEVERITY.LOW, action: ISSUE_ACTIONS.ADD_CAA },
	{ key: 'cert_transparency', severity: SEVERITY.LOW },
	{ key: 'post_quantum', severity: SEVERITY.LOW },
];

const legacyTitle = ( names ) => {
	const listed = sprintf(
		/* translators: %s: comma-separated protocol names, e.g. "TLS 1.0" */
		_n(
			'Outdated protocol is enabled: %s',
			'Outdated protocols are enabled: %s',
			names.length
		),
		names.join( ', ' )
	);
	const isTls10And11 =
		2 === names.length &&
		names.includes( 'TLS 1.0' ) &&
		names.includes( 'TLS 1.1' );

	return isTls10And11 ? ISSUE_TITLES.old_tls_10_11 : listed;
};

// Where the weak suites can be changed, by who served the host.
const WEAK_SUITES_NOTES = {
	[ SERVED_BY.EDGE ]: __(
		'Cipher suites are managed at the Trafficmind edge and cannot be changed in Durabl'
	),
	[ SERVED_BY.ORIGIN ]: __(
		'Cipher suites are chosen by your hosting server. Ask your hosting provider to remove the weak ones.'
	),
};

const WEAK_SUITES_NOTE_UNKNOWN = __(
	'Cipher suites are chosen by the server that terminates HTTPS: the Trafficmind edge for a proxied domain, your hosting otherwise. They cannot be changed from this plugin.'
);

const weakSuitesIssue = ( suites, servedBy ) => {
	const onTls12 = suites.filter( ( suite ) => 'TLS 1.2' === suite.protocol );
	const names = new Set( suites.map( ( suite ) => suite.name ) );
	const onTls12Title = sprintf(
		/* translators: %d: number of cipher suites */
		_n(
			'%d weak cipher suite on TLS 1.2',
			'%d weak cipher suites on TLS 1.2',
			onTls12.length
		),
		onTls12.length
	);
	const anyTitle = sprintf(
		/* translators: %d: number of cipher suites */
		_n( '%d weak cipher suite', '%d weak cipher suites', names.size ),
		names.size
	);

	return {
		key: 'weak_suites',
		severity: suites.some( ( suite ) => suite.insecure )
			? SEVERITY.HIGH
			: SEVERITY.MEDIUM,
		title: onTls12.length > 0 ? onTls12Title : anyTitle,
		note: WEAK_SUITES_NOTES[ servedBy ] ?? WEAK_SUITES_NOTE_UNKNOWN,
	};
};

const SEVERITY_ORDER = [ SEVERITY.HIGH, SEVERITY.MEDIUM, SEVERITY.LOW ];

const vulnerabilityTitle = ( label ) =>
	sprintf(
		/* translators: %s: vulnerability name, e.g. "Heartbleed" */
		__( 'Vulnerable to %s' ),
		label
	);

/**
 * The failed checks as issues, most severe first.
 *
 * @param {Object} report the stored SSL Labs report
 * @return {Array<{key: string, severity: string, title: string, action?: string, note?: string}>} issues
 */
export const buildIssues = ( report ) => {
	if ( ! report ) {
		return [];
	}

	const checks = report.checks ?? {};
	const inapplicable = inapplicableChecks( report );
	const failed = ( key ) =>
		! ( key in inapplicable ) && false === checks[ key ];
	const fixed = ( list ) =>
		list
			.filter( ( item ) => failed( item.key ) )
			.map( ( item ) => ( {
				...item,
				title: ISSUE_TITLES[ item.key ],
			} ) );

	const issues = fixed( SIMPLE_ISSUES );

	const legacy = ( report.protocols ?? [] ).filter( isLegacyProtocol );
	if ( legacy.length > 0 ) {
		issues.push( {
			key: 'old_tls',
			severity: SEVERITY.HIGH,
			title: legacyTitle( [ ...legacy ].reverse() ),
			action: ISSUE_ACTIONS.DISABLE_LEGACY_TLS,
		} );
	}

	VULNERABILITIES.filter( ( item ) => failed( item.key ) ).forEach(
		( item ) =>
			issues.push( {
				key: item.key,
				severity: SEVERITY.HIGH,
				title: vulnerabilityTitle( item.label ),
			} )
	);

	if ( ( report.weak_suites ?? [] ).length > 0 ) {
		issues.push( weakSuitesIssue( report.weak_suites, report.served_by ) );
	}
	if ( false === report.chain_ok ) {
		issues.push( {
			key: 'chain',
			severity: SEVERITY.MEDIUM,
			title: ISSUE_TITLES.chain,
		} );
	}

	issues.push( ...fixed( LATE_ISSUES ) );

	// Not being on the preload list is only worth saying about a site that sends HSTS.
	if ( true === checks.hsts && failed( 'hsts_preloaded' ) ) {
		issues.push( {
			key: 'hsts_preloaded',
			severity: SEVERITY.LOW,
			title: ISSUE_TITLES.hsts_preloaded,
		} );
	}

	return issues
		.map( ( issue, index ) => ( { issue, index } ) )
		.sort(
			( a, b ) =>
				SEVERITY_ORDER.indexOf( a.issue.severity ) -
					SEVERITY_ORDER.indexOf( b.issue.severity ) ||
				a.index - b.index
		)
		.map( ( { issue } ) => issue );
};

/**
 * The chain as the card shows it: the leaf and the first intermediate, the root,
 * and whatever lies between them folded into a count until it is expanded.
 *
 * @param {Array}   chain    report `chain`, leaf first
 * @param {boolean} expanded show every certificate
 * @return {{head: Array, hidden: Array, tail: Array}} the three parts
 */
export const splitChain = ( chain = [], expanded = false ) => {
	if ( expanded || chain.length <= 3 ) {
		return { head: chain, hidden: [], tail: [] };
	}

	return {
		head: chain.slice( 0, 2 ),
		hidden: chain.slice( 2, -1 ),
		tail: chain.slice( -1 ),
	};
};
