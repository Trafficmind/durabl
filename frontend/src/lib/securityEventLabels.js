import { __ } from 'lib/i18n';
import { humanizeKey, ownLabel } from './humanizeKey';

/*
 * The one place the plugin names a request's `system_type` (the component that
 * decided it) and a security event's action and summary fields. Security
 * Events, WAF Events, the Dashboard's Firewall Events card, Live Traffic, the
 * Analytics overview and the shared chart labels (`lib/mappings`) all read
 * these maps; never declare a second copy on a page.
 *
 * The wording is the canonical one both the plugin and the panel use (TM-3406).
 * The edge's values are the `system_type` enum of the panel's `nginx_logs`
 * table; `test/systemTypeLabels.test.js` holds the list. The plugin's own
 * firewall adds the layers the edge does not have (AI crawlers, Login
 * Security).
 */

// Security services: a `system_type` that is a security event.
export const SERVICE_LABELS_BY_SYSTEM_TYPE = {
	coraza_waf: __( 'OWASP Rules' ),
	block_by_coraza_waf_bot: __( 'Bot Shield: Block' ),
	challenge_by_coraza_waf_bot: __( 'Bot Shield: Challenge' ),
	rate_limit: __( 'Rate Limiting' ),
	block_by_rate_limit: __( 'Rate Limiting: Block' ),
	challenge_by_rate_limit: __( 'Rate Limiting: Challenge' ),
	block_by_ip: __( 'Access Rules: Block by IP' ),
	block_by_country: __( 'Access Rules: Block by Country' ),
	block_by_subnet: __( 'Access Rules: Block by IP Range' ),
	challenge_by_ip: __( 'Access Rules: Challenge by IP' ),
	challenge_by_country: __( 'Access Rules: Challenge by Country' ),
	challenge_by_subnet: __( 'Access Rules: Challenge by IP Range' ),
	challenge_by_domain: __( 'Under Attack Mode: Challenge' ),
	// A legacy type the edge no longer sets; the plugin's own Under Attack Mode
	// still records it.
	challenge: __( 'Managed Challenge' ),
	block_by_custom_rule: __( 'Custom Rules: Block' ),
	challenge_by_custom_rule: __( 'Custom Rules: Challenge' ),
	block_by_bot_detection: __( 'AI Bot Detection: Block' ),
	challenge_by_bot_detection: __( 'AI Bot Detection: Challenge' ),
	rate_limit_by_bot_detection: __( 'AI Bot Detection: Rate Limit' ),
	block_by_ai_bot: __( 'Block AI Bots' ),
	block_by_ai_crawl_control: __( 'AI Crawl Control: Block' ),
	block_by_global_ban: __( 'Global Ban: Block' ),
	block_by_waf_autoban: __( 'WAF Autoban: Block' ),
	block_by_waf_body_policy: __( 'WAF Body Inspection: Block' ),
	challenge_by_browser_integrity: __( 'Browser Integrity Check: Challenge' ),
	jwt_gateway: __( 'JWT Gateway: Block' ),
	// The plugin's own firewall only.
	block_by_ai_crawler: __( 'Block AI Crawlers' ),
	block_by_login_limit: __( 'Login Security: Brute Force Lockout' ),
	block_by_missing_headers: __( 'Login Security: Missing Headers' ),
	block_by_recaptcha: __( 'Login Security: reCAPTCHA' ),
};

// Platform and serving types: the edge handled the request without a security
// verdict. `proxy` and the cache results are not here: what they are called
// depends on the context (`systemTypeLabel()` below, and the cache status
// labels in `lib/mappings`).
export const PLATFORM_LABELS_BY_SYSTEM_TYPE = {
	cdn: __( 'CDN Storage' ),
	robots_managed: __( 'Managed robots.txt' ),
	block_by_maintenance: __( 'Maintenance Mode' ),
	block_by_disabled_domain: __( 'Disabled Domain' ),
	zero_trust: __( 'Zero Trust Access' ),
	error: __( 'Edge Processing Error' ),
	base: __( 'Unclassified' ),
	block: __( 'Block' ),
	cache: __( 'Cache' ),
	internal_challenge: __( 'Internal: Challenge Service' ),
	internal_metrics: __( 'Internal: Performance Metrics' ),
	internal_zt: __( 'Internal: Zero Trust Portal' ),
	internal_jsf: __( 'Internal: Browser Fingerprinting' ),
};

// Served without a mitigation: by the origin, or from the cache.
export const NOT_MITIGATED_SYSTEM_TYPES = [
	'proxy',
	'cache_hit',
	'cache_miss',
	'cache_expired',
];

// The one series a mitigation breakdown draws for every type above.
export const NOT_MITIGATED = 'not_mitigated';

const NOT_MITIGATED_LABEL = __( 'Not Mitigated' );
const UNKNOWN_LABEL = __( 'Unknown' );

/**
 * The key a mitigation breakdown groups a `system_type` under: the type itself,
 * or `NOT_MITIGATED` for every type served without a mitigation, so they make
 * one series rather than several that read the same.
 *
 * @param {string} type the `system_type`
 * @return {string} the series key
 */
export const mitigationKeyOf = ( type ) =>
	NOT_MITIGATED_SYSTEM_TYPES.includes( type ) ? NOT_MITIGATED : type;

/**
 * What a `system_type` is called where the question is which component handled
 * the request (the mitigation context): a security service, a platform type, or
 * "Not Mitigated" for the origin and the cache. A value no map names yet is
 * shown in its readable form (`humanizeKey`), never as the raw key.
 *
 * @param {string} type the `system_type`, or `NOT_MITIGATED`
 * @return {string} the label
 */
export const systemTypeLabel = ( type ) => {
	const key = String( type ?? '' );
	if ( ! key ) {
		return UNKNOWN_LABEL;
	}
	if ( NOT_MITIGATED === mitigationKeyOf( key ) ) {
		return NOT_MITIGATED_LABEL;
	}
	return (
		ownLabel( SERVICE_LABELS_BY_SYSTEM_TYPE, key ) ??
		ownLabel( PLATFORM_LABELS_BY_SYSTEM_TYPE, key ) ??
		humanizeKey( key )
	);
};

// The action a security event shows: `lib/securityEventAction` → `actionKeyOf`
// (challenge, block, log — `SECURITY_EVENT_ACTIONS`, what the events endpoint
// filters on), and `allow` for a request Live Traffic's firewall decision
// shows an allow rule let through. `challenge` and `block` are system types
// too: a surface that shows a system type reads `systemTypeLabel()`, never a
// map merged with this one.
export const ACTION_LABELS_BY_SYSTEM_TYPE = {
	challenge: __( 'Managed Challenge' ),
	block: __( 'Block' ),
	log: __( 'Log' ),
	allow: __( 'Allow' ),
};

export const EVENT_SUMMARY_SOURCES = {
	ACTION: 'action',
	HOST: 'host',
	COUNTRY_CODE: 'geoip2_data_country_code',
	REMOTE_ADDR: 'remote_addr',
	URI: 'uri',
	SYSTEM_TYPE: 'system_type',
	REQUEST_METHOD: 'request_method',
	SERVER_PROTOCOL: 'server_protocol',
};

export const EVENT_SUMMARY_SOURCE_LABELS = {
	[ EVENT_SUMMARY_SOURCES.ACTION ]: __( 'Action' ),
	[ EVENT_SUMMARY_SOURCES.HOST ]: __( 'Host' ),
	[ EVENT_SUMMARY_SOURCES.COUNTRY_CODE ]: __( 'Country' ),
	[ EVENT_SUMMARY_SOURCES.REMOTE_ADDR ]: __( 'Source IP' ),
	[ EVENT_SUMMARY_SOURCES.URI ]: __( 'Path' ),
	[ EVENT_SUMMARY_SOURCES.SYSTEM_TYPE ]: __( 'Service' ),
	[ EVENT_SUMMARY_SOURCES.REQUEST_METHOD ]: __( 'HTTP Method' ),
	[ EVENT_SUMMARY_SOURCES.SERVER_PROTOCOL ]: __( 'HTTP Version' ),
};
