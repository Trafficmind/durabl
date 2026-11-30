import { __ } from 'lib/i18n';
import { humanizeKey, ownLabel } from '../../../../../lib/humanizeKey';

// Score details arrive from the platform with the raw module codes and
// condition keys its scorer used (out of ClickHouse, or out of the rule's
// trigger details). These maps are the only place that turns them into readable
// text — they mirror the platform's own catalog verbatim, so a key added
// there has to be added here too; until then the row shows the key in its
// readable form (`labelOf()` below), never the bare key.

export const MODULE_LABELS = {
	ja4: __( 'TLS fingerprint (JA4)' ),
	ip_blacklist: __( 'IP Blacklist' ),
	asn_blacklist: __( 'ASN blacklist' ),
	jsf: __( 'Browser fingerprint (JS)' ),
	coraza: __( 'WAF rules (Coraza)' ),
};

// The blacklist modules score by category, so their condition names come from
// the category catalog and are already readable — intentionally absent here.
export const CONDITION_LABELS = {
	// --- JA4: fingerprint presence and shape
	missing_ja4: __( 'No TLS fingerprint in the request' ),
	invalid_ja4_format: __( 'Malformed TLS fingerprint' ),
	ja4db_exact_bot_match: __( 'Fingerprint matches a known bot in JA4DB' ),
	ja4db_section_a_bot_match: __(
		'TLS parameters match a known bot in JA4DB'
	),
	ja4db_scripting_cipher: __( 'Cipher set typical of scripting libraries' ),
	browser_ua_unknown_cipher: __(
		'Browser user agent with an unknown cipher set'
	),
	ua_family_mismatch: __(
		'TLS fingerprint belongs to another browser family'
	),
	browser_ua_implausible_tls_version: __(
		'TLS version impossible for the claimed browser'
	),
	headless_browser_ua: __( 'Headless browser user agent' ),
	bot_ua_token: __( 'Bot keyword in the user agent' ),
	legacy_tls_version: __( 'Outdated TLS version' ),
	ip_literal_sni: __( 'Connected to an IP address instead of a hostname' ),
	no_alpn: __( 'No ALPN protocol negotiated' ),
	no_tls_extensions: __( 'No TLS extensions sent' ),
	quic_non_tls13: __( 'QUIC connection without TLS 1.3' ),
	empty_cipher_list: __( 'Empty cipher list' ),
	h2_over_legacy_tls: __( 'HTTP/2 over an outdated TLS version' ),
	h3_over_tcp: __( 'HTTP/3 announced over TCP' ),
	h2h3_ip_literal_sni: __(
		'Modern HTTP version requested for a bare IP address'
	),
	too_few_cipher_suites: __( 'Unusually short cipher list' ),
	too_many_cipher_suites: __( 'Unusually long cipher list' ),
	browser_ua_too_few_extensions: __(
		'Browser user agent with too few TLS extensions'
	),
	ja4_shared_many_ips: __( 'Fingerprint shared by many IP addresses' ),
	ja4_shared_many_ips_medium: __(
		'Fingerprint shared by a large number of IP addresses'
	),
	ja4_shared_many_ips_large: __(
		'Fingerprint shared by a very large number of IP addresses'
	),
	ip_ja4_rotation: __( 'IP address rotates its TLS fingerprint' ),
	ip_ja4_rotation_aggressive: __(
		'IP address rotates its TLS fingerprint aggressively'
	),
	cipher_hash_shared_many_ips: __( 'Cipher set shared by many IP addresses' ),
	cipher_hash_shared_many_ips_large: __(
		'Cipher set shared by a very large number of IP addresses'
	),

	// --- JSF: browser fingerprint collected by the JS probe
	no_jsf_traffic: __(
		'No browser fingerprint collected for this IP address'
	),
	many_unique_hashes: __(
		'Many different browser fingerprints from one IP address'
	),
	webdriver_flag: __( 'Browser reports automation (navigator.webdriver)' ),
	empty_canvas_hash: __( 'Empty canvas fingerprint' ),
	missing_webgl_info: __( 'No WebGL information' ),
	suspicious_webgl_renderer: __( 'WebGL renderer typical of emulators' ),
	suspicious_cpu_count: __( 'Implausible CPU core count' ),
	suspicious_device_memory: __( 'Implausible device memory' ),
	missing_screen_dimensions: __( 'No screen dimensions reported' ),
	small_screen_no_touch: __( 'Small screen without touch support' ),
	headless_screen_resolution: __(
		'Screen resolution typical of headless browsers'
	),
	abnormal_device_pixel_ratio: __( 'Abnormal device pixel ratio' ),
	win32_platform_ua_mismatch: __(
		'Platform does not match the Windows user agent'
	),
	linux_platform_ua_mismatch: __(
		'Platform does not match the Linux user agent'
	),
	mobile_ua_desktop_platform: __( 'Mobile user agent on a desktop platform' ),
	no_plugins: __( 'No browser plugins' ),
	too_few_fonts: __( 'Too few fonts available' ),
	missing_language: __( 'No language reported' ),
	language_ua_mismatch: __( 'Language does not match the user agent' ),
	unusual_color_depth: __( 'Unusual colour depth' ),
	missing_timezone: __( 'No timezone reported' ),

	// --- Coraza
	// How the anomaly became a score is the next line's job, not the label's.
	coraza_anomaly_score: __( 'WAF anomaly score' ),
};

// Why no action was applied even though the request was scored.
export const SKIP_REASON_LABELS = {
	domain_disabled: __( 'Bot detection is disabled for this domain' ),
	rule_not_enabled: __( 'The scoring rule is not enabled for this domain' ),
	score_below_threshold: __( 'Score below the domain threshold' ),
	domain_allow_rule: __(
		'An allow rule for this domain covers the IP address'
	),
	account_allow_rule: __(
		'An account-level allow rule covers the IP address'
	),
	whitelisted_by_bot_detection_rule: __( 'The IP address is whitelisted' ),
	active_rule_matches_action: __(
		'An action for this IP address is already active'
	),
	max_actions_per_tick_reached: __(
		'The action limit was reached before this IP address could be processed'
	),
	domain_not_found: __(
		'The domain could not be resolved when the action was due'
	),
	rule_save_failed: __( 'The action could not be saved' ),
};

// OWASP rule groups, keyed by the first three digits of the rule id — the same
// grouping the WAF rules screens list. Used to describe a rule the platform
// could not resolve against its catalog, which otherwise reads as a bare number.
const RULE_GROUP_LABELS = {
	911: __( 'Method Enforcement' ),
	913: __( 'Scanner Detection' ),
	920: __( 'Protocol Enforcement' ),
	921: __( 'Protocol Attack' ),
	922: __( 'Multipart Attack' ),
	930: __( 'LFI Attack' ),
	931: __( 'Remote File Inclusion' ),
	932: __( 'Remote Command Execution' ),
	933: __( 'PHP Injection' ),
	934: __( 'Generic Attack' ),
	941: __( 'XSS Filter' ),
	942: __( 'SQL Injection' ),
	943: __( 'Session Fixation' ),
	944: __( 'Java Rules' ),
};

const UNKNOWN = __( 'Unknown' );

/**
 * The label of a key in one of the maps above, matched exactly; a key the map
 * does not name yet in its readable form (`lib/humanizeKey`, `new_module` →
 * "New module"), which leaves an already readable name such as a blacklist
 * category's as it is; an empty or missing key "Unknown".
 *
 * @param {Object} labels the label map
 * @param {*}      key    the wire key
 * @return {string} the label
 */
const labelOf = ( labels, key ) =>
	ownLabel( labels, String( key ?? '' ) ) ??
	( humanizeKey( key ) || UNKNOWN );

export const moduleLabel = ( code ) => labelOf( MODULE_LABELS, code );
export const conditionLabel = ( name ) => labelOf( CONDITION_LABELS, name );
export const skipReasonLabel = ( reason ) =>
	labelOf( SKIP_REASON_LABELS, reason );

/**
 * Fallback description for a rule that carries none: its group, or a plain note
 * when the id belongs to no known group (a custom rule).
 *
 * @param {number|string} id OWASP rule id
 */
export const ruleGroupLabel = ( id ) => {
	const group = RULE_GROUP_LABELS[ Math.floor( Number( id ) / 1000 ) ];

	// `rule` is appended rather than interpolated so the group names above stay
	// the single source for the group half of the label.
	return group ? `${ group } ${ __( 'rule' ) }` : __( 'Custom rule' );
};

export const CORAZA_MODULE = 'coraza';

// A fixed order, so the same module sits in the same place on every row. Coraza
// always closes it: it is the one module with a nested rule list, and that block
// in the middle breaks the table apart.
export const MODULE_ORDER = [ 'ja4', 'ip_blacklist', 'asn_blacklist', 'jsf' ];

export const BLACKLIST_MODULES = [ 'ip_blacklist', 'asn_blacklist' ];

// Two decimals: with one, the Score column visibly disagreed with its own total
// (30.1 + 4.1 reads as 34.2 while the total said 34.3).
export const SHARE_DECIMALS = 2;
