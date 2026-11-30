<?php

namespace Durabl\Plugin\Waf\AccessRules;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Model\AccessRule;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Waf\Challenge\ChallengeService;
use Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall;
use Durabl\Plugin\Waf\WafErrorPage;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

class AccessRulesFirewall {

	private const ACTION_ALLOW     = 'allow';
	private const ACTION_BLOCK     = 'block';
	private const ACTION_CHALLENGE = 'challenge';

	public const CONFIG_IPS        = 'ips';
	public const CONFIG_SUBNETS    = 'subnets';
	private const CONFIG_COUNTRIES = 'countries';

	/** @var Request */
	private $request;

	public static function inspect(): void {
		( new self( Request::instance() ) )->run();
	}

	/**
	 * Whether an `allow` rule covers the request — the predicate behind
	 * {@see WafExemptions::is_allowlisted()}, which every WAF layer, the login limiter and
	 * the reCAPTCHA gate read.
	 *
	 * **A match counts only for an address the client did not choose**
	 * ({@see Request::is_ip_vouched()}). Resolution is a best guess, good enough to count or
	 * block under, but an allow rule exempts the request from every layer: behind an
	 * undeclared private proxy the client can write the X-Forwarded-For hop it resolves to,
	 * and a forged X-Real-IP can land it on that proxy's own address, inside an allowlisted
	 * internal range. Every rule type needs it — a country is looked up from the same
	 * address. Block and challenge rules still match an unvouched address. A direct client
	 * and a declared proxy's forwarded client are vouched for, so the common setups keep
	 * their allowlist; behind an undeclared proxy, declaring it restores it.
	 */
	public static function is_allowed( Request $request ): bool {
		return null !== self::allow_rule( $request );
	}

	/**
	 * The `allow` rule that exempts this request, or `null`: the first matching
	 * one, and only for a vouched address ({@see self::is_allowed()}).
	 *
	 * @return \stdClass|null The stored rule row.
	 */
	public static function allow_rule( Request $request ) {
		$instance = new self( $request );
		$rules    = $instance->get_active_rules();
		if ( empty( $rules ) ) {
			return null;
		}
		$context = $instance->build_context();
		foreach ( $rules as $rule ) {
			if ( self::ACTION_ALLOW === (string) $rule->action && $instance->matches( $rule, $context ) ) {
				// Asked only on a match: no other allow rule can pass an address this one cannot.
				return $request->is_ip_vouched() ? $rule : null;
			}
		}
		return null;
	}

	public static function is_blocked( Request $request ): bool {
		$instance = new self( $request );
		$rules    = $instance->get_active_rules();
		if ( empty( $rules ) ) {
			return false;
		}
		$context = $instance->build_context();
		foreach ( $rules as $rule ) {
			if ( self::ACTION_BLOCK === (string) $rule->action && $instance->matches( $rule, $context ) ) {
				return true;
			}
		}
		return false;
	}

	public function __construct( Request $request ) {
		$this->request = $request;
	}

	public function run(): void {
		if ( WafExemptions::is_admin_request() ) {
			return;
		}

		// The scanner's own loopback self-requests must never be blocked — a
		// stale rate-limit auto-block on the loopback IP would otherwise kill
		// every scan step.
		if ( WafExemptions::is_self_request() ) {
			return;
		}

		if ( WafExemptions::is_challenge_endpoint( $this->request ) ) {
			return;
		}

		// The panel's signed push, its proxy-detection callback and its performance host
		// proof callback must reach their receivers even if a rule (e.g. a rate-limit
		// auto-block) covers the panel's IP.
		if ( WafExemptions::is_webhook_request( $this->request ) || WafExemptions::is_proxy_detection_callback( $this->request ) || WafExemptions::is_performance_host_proof( $this->request ) ) {
			return;
		}

		// Allow rules are evaluated first and win outright — through the shared
		// predicate, so the verdict this layer acts on is byte-for-byte the one
		// the other seven layers early-return on.
		if ( WafExemptions::is_allowlisted( $this->request ) ) {
			// Recorded here alone: the other layers read the same predicate, and
			// the request keeps its ordinary type (Request::set_allow_match()).
			$rule = WafExemptions::allowlist_rule( $this->request );
			if ( null !== $rule ) {
				$this->request->set_allow_match( array( 'layer' => 'access_rule' ) + self::rule_details( $rule ) );
			}
			return;
		}

		$rules = $this->get_active_rules();
		if ( empty( $rules ) ) {
			return;
		}

		$context = $this->build_context();

		foreach ( $rules as $rule ) {
			if ( self::ACTION_ALLOW === (string) $rule->action ) {
				continue;
			}

			if ( ! $this->matches( $rule, $context ) ) {
				continue;
			}

			$action  = (string) $rule->action;
			$details = self::rule_details( $rule );

			// Auto-block rules persist the originating rate-limit rule id in
			// `trigger_details` (see RateLimitFirewall::persist_auto_block).
			// Surface it in the log so the chain rate-limit-rule → access-rule
			// → block stays recoverable.
			if ( 'auto' === (string) $rule->source && ! empty( $rule->trigger_details ) ) {
				$decoded = json_decode( (string) $rule->trigger_details, true );
				if ( is_array( $decoded ) && isset( $decoded['rate_limit_rule_id'] ) ) {
					$details['rate_limit_rule_id'] = (string) $decoded['rate_limit_rule_id'];
				}
			}

			if ( AccessRule::ACCESS_RULE_SOURCE_IP_BLACKLIST === (string) $rule->source && ! empty( $rule->trigger_details ) ) {
				$decoded = json_decode( (string) $rule->trigger_details, true );
				if ( is_array( $decoded ) && count( $decoded ) > 0 ) {
					$details['blacklist_details'] = $decoded;
				}
			}

			if ( self::ACTION_CHALLENGE === $action ) {
				$system_type = self::CONFIG_COUNTRIES === (string) $rule->config_type
					? RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_COUNTRY
					: RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_IP;
				$this->request->set_verdict( $system_type, $details );
				$this->challenge();
				return;
			}

			if ( self::ACTION_BLOCK === $action ) {
				if ( 'auto' === (string) $rule->source ) {
					$this->request->set_verdict( RequestLogType::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT, $details );
					$this->rate_limit_block();
				} else {
					$system_type = self::CONFIG_COUNTRIES === (string) $rule->config_type
						? RequestLogType::SYSTEM_TYPE_BLOCK_BY_COUNTRY
						: RequestLogType::SYSTEM_TYPE_BLOCK_BY_IP;
					$this->request->set_verdict( $system_type, $details );
					$this->block();
				}
			}
		}
	}

	/**
	 * The rule fields a log row records for a decision this rule made.
	 *
	 * @param \stdClass $rule The stored rule row.
	 * @return array{rule_id: string|null, config_type: string, value: string, source: string}
	 */
	private static function rule_details( $rule ): array {
		return array(
			'rule_id'     => isset( $rule->id ) ? (string) $rule->id : null,
			'config_type' => (string) $rule->config_type,
			'value'       => (string) $rule->value,
			'source'      => (string) $rule->source,
		);
	}

	/**
	 * Whether the stored rule `$rule` covers the request described by `$context`.
	 *
	 * @param \stdClass                                          $rule
	 * @param array{ip: string, country: string, user_agent: string} $context
	 */
	private function matches( $rule, array $context ): bool {
		$type  = (string) $rule->config_type;
		$value = (string) $rule->value;

		if ( '' === $value ) {
			return false;
		}

		if ( self::CONFIG_IPS === $type || self::CONFIG_SUBNETS === $type ) {
			return $this->match_ip( $value, (string) $context['ip'] );
		}

		if ( self::CONFIG_COUNTRIES === $type ) {
			return '' !== $context['country']
				&& 0 === strcasecmp( $value, (string) $context['country'] );
		}

		return false;
	}

	/**
	 * `$client_ip` is canonical ({@see self::build_context()}). A stored row may predate
	 * canonical storage, or arrive from the panel, in another spelling of the same address
	 * (`2001:DB8::1`, `2001:db8:0:0::1`, `::ffff:192.0.2.1`), so the rule side is normalised
	 * too — but only once the cheap comparison has missed: a string equal to a canonical
	 * address, ignoring case, is that address.
	 */
	private function match_ip( string $rule_value, string $client_ip ): bool {
		if ( '' === $client_ip ) {
			return false;
		}

		if ( Str::contains( $rule_value, '/' ) ) {
			return IpUtil::cidr_contains( $rule_value, $client_ip );
		}

		if ( 0 === strcasecmp( $rule_value, $client_ip ) ) {
			return true;
		}

		return IpUtil::normalize( $rule_value ) === $client_ip;
	}

	/**
	 * The client address is normalised here, once per evaluation, not once per rule.
	 *
	 * @return array{ip: string, country: string, user_agent: string}
	 */
	private function build_context(): array {
		return array(
			'ip'         => IpUtil::normalize( $this->request->get_ip() ),
			'country'    => $this->request->get_country(),
			'user_agent' => $this->request->get_user_agent(),
		);
	}

	/**
	 * The stored rows, from the object cache when it holds them.
	 *
	 * @return array<int, \stdClass>
	 */
	private function get_active_rules(): array {
		global $wpdb;

		$cache_key = 'access_rules';
		$cached    = wp_cache_get( $cache_key, DURABL_PREFIX . 'waf' );

		if ( false !== $cached ) {
			return self::enforceable( is_array( $cached ) ? $cached : array() );
		}

		$table = AccessRule::table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $table is a hardcoded constant; no request data is interpolated.
		$sql = "SELECT LOWER(HEX(`id`)) AS id, `action`, `config_type`, `value`, `source`, `trigger_details` FROM `{$table}`
			 WHERE `deleted_at` IS NULL
			   AND (`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP())";

		$suppress = $wpdb->suppress_errors();
		$rules    = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->suppress_errors( $suppress );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		$rules = is_array( $rules ) ? $rules : array();

		wp_cache_set( $cache_key, $rules, DURABL_PREFIX . 'waf', 300 );

		return self::enforceable( $rules );
	}

	/**
	 * The rules this layer may act on. The `ip_blacklist` rows
	 * {@see IpBlacklistFirewall} wrote are dropped while its consent is withdrawn
	 * ({@see IpBlacklistFirewall::enforces_generated_rules()}): revoking the consent
	 * also deletes them, but that delete is best-effort, and the switch must take
	 * effect even when it failed. Filtered on read rather than in the cached set, so
	 * a grant or a revocation applies on the next request without a cache flush.
	 *
	 * @param array<int, \stdClass> $rules
	 * @return array<int, \stdClass>
	 */
	private static function enforceable( array $rules ): array {
		if ( empty( $rules ) || IpBlacklistFirewall::enforces_generated_rules() ) {
			return $rules;
		}

		return array_values(
			array_filter(
				$rules,
				static function ( $rule ): bool {
					return AccessRule::ACCESS_RULE_SOURCE_IP_BLACKLIST !== (string) $rule->source;
				}
			)
		);
	}

	private function challenge(): void {
		if ( ChallengeService::has_valid_cookie( $this->request ) ) {
			return;
		}
		WafErrorPage::challenge( $this->request->get_uri() );
	}

	private function block(): void {
		WafErrorPage::forbidden();
	}

	private function rate_limit_block(): void {
		WafErrorPage::too_many_requests();
	}
}
