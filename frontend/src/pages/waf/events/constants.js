// System types the events-statistics endpoint accepts as a `service` filter —
// mirrors the backend enum RequestLogType::SYSTEM_TYPES, minus `proxy` (not a
// security event, so it never appears in this log). Any value NOT in this list
// is rejected by the REST arg validation with a 400. Keep in sync with the PHP.
export const FILTERABLE_SERVICE_SYSTEM_TYPES = [
	'challenge',
	'coraza_waf',
	'block_by_ip',
	'block_by_country',
	'challenge_by_ip',
	'challenge_by_country',
	'block_by_custom_rule',
	'challenge_by_custom_rule',
	'block_by_rate_limit',
	'challenge_by_rate_limit',
	'block_by_ai_crawler',
	'block_by_login_limit',
	'block_by_missing_headers',
	'block_by_recaptcha',
];
