<?php
namespace Durabl\Plugin\RequestLog;

defined( 'ABSPATH' ) || exit;

/**
 * Vocabulary for the request_logs `system_type` column — the verdict a WAF
 * layer recorded for a request.
 *
 * Lives below both the WAF firewalls (which set these via
 * {@see \Durabl\Plugin\Http\Request::set_verdict()}) and the
 * repositories / controllers that query and validate against them, so neither
 * side has to depend on the other. These are stable string values persisted to
 * the database — do not rename without a migration.
 */
class RequestLogType {

	public const SYSTEM_TYPE_PROXY                    = 'proxy';
	public const SYSTEM_TYPE_CHALLENGE                = 'challenge';
	public const SYSTEM_TYPE_CORAZA_WAF               = 'coraza_waf';
	public const SYSTEM_TYPE_BLOCK_BY_IP              = 'block_by_ip';
	public const SYSTEM_TYPE_BLOCK_BY_COUNTRY         = 'block_by_country';
	public const SYSTEM_TYPE_CHALLENGE_BY_IP          = 'challenge_by_ip';
	public const SYSTEM_TYPE_CHALLENGE_BY_COUNTRY     = 'challenge_by_country';
	public const SYSTEM_TYPE_BLOCK_BY_CUSTOM_RULE     = 'block_by_custom_rule';
	public const SYSTEM_TYPE_CHALLENGE_BY_CUSTOM_RULE = 'challenge_by_custom_rule';
	public const SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT      = 'block_by_rate_limit';
	public const SYSTEM_TYPE_CHALLENGE_BY_RATE_LIMIT  = 'challenge_by_rate_limit';
	public const SYSTEM_TYPE_BLOCK_BY_AI_CRAWLER      = 'block_by_ai_crawler';
	public const SYSTEM_TYPE_BLOCK_BY_LOGIN_LIMIT     = 'block_by_login_limit';
	public const SYSTEM_TYPE_BLOCK_BY_MISSING_HEADERS = 'block_by_missing_headers';
	public const SYSTEM_TYPE_BLOCK_BY_RECAPTCHA       = 'block_by_recaptcha';

	public const SYSTEM_TYPES = array(
		self::SYSTEM_TYPE_PROXY,
		self::SYSTEM_TYPE_CHALLENGE,
		self::SYSTEM_TYPE_CORAZA_WAF,
		self::SYSTEM_TYPE_BLOCK_BY_IP,
		self::SYSTEM_TYPE_BLOCK_BY_COUNTRY,
		self::SYSTEM_TYPE_CHALLENGE_BY_IP,
		self::SYSTEM_TYPE_CHALLENGE_BY_COUNTRY,
		self::SYSTEM_TYPE_BLOCK_BY_CUSTOM_RULE,
		self::SYSTEM_TYPE_CHALLENGE_BY_CUSTOM_RULE,
		self::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT,
		self::SYSTEM_TYPE_CHALLENGE_BY_RATE_LIMIT,
		self::SYSTEM_TYPE_BLOCK_BY_AI_CRAWLER,
		self::SYSTEM_TYPE_BLOCK_BY_LOGIN_LIMIT,
		self::SYSTEM_TYPE_BLOCK_BY_MISSING_HEADERS,
		self::SYSTEM_TYPE_BLOCK_BY_RECAPTCHA,
	);

	public const SYSTEM_TYPES_CHALLENGE = array(
		self::SYSTEM_TYPE_CHALLENGE,
		self::SYSTEM_TYPE_CHALLENGE_BY_IP,
		self::SYSTEM_TYPE_CHALLENGE_BY_COUNTRY,
		self::SYSTEM_TYPE_CHALLENGE_BY_CUSTOM_RULE,
		self::SYSTEM_TYPE_CHALLENGE_BY_RATE_LIMIT,
	);

	public const SYSTEM_TYPES_BLOCK = array(
		self::SYSTEM_TYPE_CORAZA_WAF,
		self::SYSTEM_TYPE_BLOCK_BY_IP,
		self::SYSTEM_TYPE_BLOCK_BY_COUNTRY,
		self::SYSTEM_TYPE_BLOCK_BY_CUSTOM_RULE,
		self::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT,
		self::SYSTEM_TYPE_BLOCK_BY_AI_CRAWLER,
		self::SYSTEM_TYPE_BLOCK_BY_LOGIN_LIMIT,
		self::SYSTEM_TYPE_BLOCK_BY_MISSING_HEADERS,
		self::SYSTEM_TYPE_BLOCK_BY_RECAPTCHA,
	);
}
