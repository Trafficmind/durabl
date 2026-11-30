<?php
// phpcs:disable WordPress.Security.NonceVerification -- WAF inspects raw request data, nonce verification is not applicable here.
namespace Durabl\Plugin\Waf\RateLimits;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Model\RateLimit;
use Durabl\Plugin\Repository\AccessRulesRepository;
use Durabl\Plugin\Repository\RateLimitHitsRepository;
use Durabl\Plugin\Repository\RateLimitsRepository;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Expression\ExpressionCompiler;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Waf\AccessRules\AccessRulesFirewall;
use Durabl\Plugin\Waf\Challenge\ChallengeService;
use Durabl\Plugin\Waf\ExpressionVerdict;
use Durabl\Plugin\Waf\WafErrorPage;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

class RateLimitFirewall {

	private const ACTION_CHALLENGE = 'challenge';

	/**
	 * Fired once a rate limit rule bans an address (an `auto` access rule written): the client (an
	 * address, or an IPv6 /64), the rule's name, the ban's length in seconds. The source of the
	 * `firewall.ip_blocked` email; nothing else in the pipeline bans an address on its own.
	 */
	public const AUTO_BLOCK_HOOK = DURABL_PREFIX . 'ip_auto_blocked';

	/** @var Request */
	private $request;
	/** @var RateLimitsRepository */
	private $rules_repo;
	/** @var RateLimitHitsRepository */
	private $hits_repo;
	/** @var AccessRulesRepository */
	private $access_repo;

	public static function inspect(): void {
		( new self(
			Request::instance(),
			new RateLimitsRepository(),
			new RateLimitHitsRepository(),
			new AccessRulesRepository()
		) )->run();
	}

	public function __construct(
		Request $request,
		RateLimitsRepository $rules_repo,
		RateLimitHitsRepository $hits_repo,
		AccessRulesRepository $access_repo
	) {
		$this->request     = $request;
		$this->rules_repo  = $rules_repo;
		$this->hits_repo   = $hits_repo;
		$this->access_repo = $access_repo;
	}

	public function run(): void {
		if ( WafExemptions::is_admin_request() ) {
			return;
		}

		// The scanner's own loopback self-requests must never be counted or
		// auto-blocked — otherwise a run rate-limits its own IP and stalls.
		if ( WafExemptions::is_self_request() ) {
			return;
		}

		// Exempt outright — a full `return`, not the `continue` the Altcha routes
		// get below: the caller proved it is the panel (the install's webhook secret,
		// or the nonce of the proxy detection in flight), or it is a request of the
		// panel's proof-callback shape while this blog's own performance host
		// verification is in flight; `create_auto_block()` on the panel's IP would keep
		// discarding its requests long after the burst. Every other request is limited.
		if ( WafExemptions::is_webhook_request( $this->request ) || WafExemptions::is_proxy_detection_callback( $this->request ) || WafExemptions::is_performance_host_proof( $this->request ) ) {
			return;
		}

		// Shared with the other seven layers so the allowlist is evaluated once per
		// request and every layer honours the same verdict.
		if ( WafExemptions::is_allowlisted( $this->request ) ) {
			return;
		}

		if ( AccessRulesFirewall::is_blocked( $this->request ) ) {
			return;
		}

		$rules = $this->get_active_rules();
		if ( empty( $rules ) ) {
			return;
		}

		$ip           = $this->request->get_ip();
		$subject      = IpUtil::subject( $ip );
		$client       = '' !== $subject ? $subject : $ip;
		$content_type = $this->detect_content_type();
		$uri          = $this->request->get_uri();
		// The compiler and the request context the compiled expressions read, built
		// together on the first expression rule and reused by the rest.
		$evaluation = null;

		if ( 1 === wp_rand( 1, 100 ) ) {
			$this->hits_repo->purge_expired();
		}

		foreach ( $rules as $rule ) {
			$engine_error = array();

			if ( 'expression' === $rule->scope_type ) {
				if ( empty( $rule->expression ) ) {
					continue;
				}
				if ( null === $evaluation ) {
					$evaluation = array( new ExpressionCompiler(), $this->build_context() );
				}
				list( $compiler, $context ) = $evaluation;
				// A rule whose expression no longer compiles stays skipped: that is
				// a stored-configuration fault (already refused at write time),
				// not a runtime failure, and one malformed rule must not start
				// rate-limiting every visitor.
				$matcher = $compiler->compile( $rule->expression );
				if ( null === $matcher ) {
					continue;
				}

				// Not counting the request is the permissive outcome here, so an
				// expression the engine could not evaluate counts it. The hit is
				// keyed by rule + this client + scope, so no other client is affected.
				$verdict = $matcher( $context );
				if ( ! ExpressionVerdict::matched( $verdict, false ) ) {
					continue;
				}

				if ( null === $verdict ) {
					$engine_error = ExpressionVerdict::engine_error_details();
				}
			} elseif ( ! $this->matches_content_type( $rule->content_types, $content_type ) ) {
					continue;
			}

			$scope_key = $this->build_scope_key( $rule->scope_type, $uri );
			$hits      = $this->increment_hit( $rule->id, $client, $scope_key, $rule->threshold_interval );

			if ( $hits > $rule->threshold ) {
				$details = array(
					'rule_id'    => (string) $rule->id,
					'scope_type' => (string) $rule->scope_type,
					'threshold'  => (int) $rule->threshold,
					'interval'   => (string) $rule->threshold_interval,
					'hits'       => $hits,
				) + $engine_error;

				if ( self::ACTION_CHALLENGE === (string) $rule->threshold_action ) {
					// Never challenge the challenge-solving endpoints themselves: the
					// /altcha/v1/verify POST carries no cookie yet, so challenging it
					// would loop forever. Skip this rule only — `continue`, not
					// `return`, so any remaining `block` rule still gets to apply
					// block-mode rate limiting to those endpoints.
					if ( WafExemptions::is_challenge_endpoint( $this->request ) ) {
						continue;
					}
					$this->request->set_verdict( RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_RATE_LIMIT, $details );
					$this->challenge();
					return;
				}

				// Default 'block': persist an auto-block access rule and serve 429.
				$this->persist_auto_block( $client, $rule->action_duration, $rule->id, (string) $rule->name );
				$this->request->set_verdict( RequestLogType::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT, $details );
				$this->block();
				return;
			}
		}
	}

	/**
	 * Build a per-request context map for use by expression matchers.
	 *
	 * Must carry every field `ExpressionCompiler` resolves: the validator accepts
	 * the whole set, and a field missing here reads as empty, so a rule on it saved
	 * cleanly and then never counted a request (or, under `not`, counted every one).
	 * No `body` — no rate-limit field reads it, and it would pull `php://input`.
	 *
	 * @return array<string,mixed>
	 */
	private function build_context(): array {
		return array(
			'ip'               => $this->request->get_ip(),
			'country'          => $this->request->get_country(),
			'uri'              => $this->request->get_uri(),
			'uri_path'         => $this->request->get_uri_path(),
			'uri_query_string' => $this->request->get_uri_query_string(),
			'cookie'           => $this->request->get_cookie(),
			'referer'          => $this->request->get_referer(),
			'method'           => $this->request->get_method(),
			'http_version'     => $this->request->get_http_version(),
			'user_agent'       => $this->request->get_user_agent(),
			'x_forwarded_for'  => $this->request->get_x_forwarded_for(),
			'mime_type'        => $this->request->get_mime_type(),
		);
	}

	/**
	 * Load enabled rate limit rules from cache or DB.
	 *
	 * @return array<int, RateLimit>
	 */
	private function get_active_rules(): array {
		$cached = wp_cache_get( 'active_rate_limit_rules', DURABL_PREFIX . 'waf' );
		if ( false !== $cached ) {
			return $cached;
		}

		$rules = $this->rules_repo->find_enabled();

		wp_cache_set( 'active_rate_limit_rules', $rules, DURABL_PREFIX . 'waf', 300 );

		return $rules;
	}

	private function increment_hit( string $rule_id, string $client, string $scope_key, string $interval ): int {
		$interval_sec = $this->parse_interval( $interval );
		$now          = microtime( true );

		// Divide the Unix timestamp into fixed-size buckets of interval_sec.
		// e.g. interval=10s: window=floor(1778595843/10)=177859584 covers seconds [0..9] of that slot,
		// the next window 177859585 covers the next 10 s, and so on.
		$window      = (int) floor( $now / max( 0.001, $interval_sec ) );
		$prev_window = $window - 1; // the immediately preceding bucket, needed for the sliding estimate.
		$expires_in  = (int) ceil( $interval_sec * 2 ); // keep rows for two full windows so prev_window is always readable.

		$this->hits_repo->record_hit( $rule_id, $client, $scope_key, $window, $expires_in );
		$rows = $this->hits_repo->find_for_windows( $rule_id, $client, $scope_key, $window, $prev_window );

		$current_hits = 0;
		$prev_hits    = 0;
		foreach ( $rows as $row ) {
			if ( $row['window'] === $window ) {
				$current_hits = $row['hits'];
			} else {
				$prev_hits = $row['hits'];
			}
		}

		// Sliding window approximation using two adjacent fixed buckets.
		// $elapsed = seconds into the current window (0 … interval_sec).
		// $weight  = fraction of the previous window that still "overlaps" the lookback period.
		// Example (interval=60s, elapsed=15s): weight=0.75 → count 75% of prev hits + all current hits.
		// This avoids the hard reset at bucket boundaries that a plain fixed-window counter has.
		$elapsed = $now - ( $window * $interval_sec );
		$weight  = max( 0.0, 1.0 - ( $elapsed / max( 0.001, $interval_sec ) ) );

		return (int) ceil( $prev_hits * $weight + $current_hits );
	}

	/**
	 * Whether a rule's content types cover the detected one; none listed covers every type.
	 *
	 * @param string[] $content_types
	 */
	private function matches_content_type( array $content_types, string $detected ): bool {
		if ( empty( $content_types ) ) {
			return true;
		}
		return in_array( $detected, $content_types, true ) || in_array( 'any', $content_types, true );
	}

	private function detect_content_type(): string {
		$uri  = $this->request->get_uri();
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		$ext_map = array(
			'css'   => 'css',
			'js'    => 'js',
			'mjs'   => 'js',
			'png'   => 'img',
			'jpg'   => 'img',
			'jpeg'  => 'img',
			'gif'   => 'img',
			'svg'   => 'img',
			'webp'  => 'img',
			'ico'   => 'img',
			'bmp'   => 'img',
			'woff'  => 'font',
			'woff2' => 'font',
			'ttf'   => 'font',
			'eot'   => 'font',
			'otf'   => 'font',
			'mp4'   => 'media',
			'mp3'   => 'media',
			'webm'  => 'media',
			'ogg'   => 'media',
			'avi'   => 'media',
			'mov'   => 'media',
		);

		if ( isset( $ext_map[ $ext ] ) ) {
			return $ext_map[ $ext ];
		}

		$headers = $this->request->get_headers();

		if ( isset( $headers['X-Requested-With'] ) && 'xmlhttprequest' === strtolower( $headers['X-Requested-With'] ) ) {
			return 'fetch';
		}

		$accept = $headers['Accept'] ?? '';
		if ( Str::contains( $accept, 'application/json' ) ) {
			return 'fetch';
		}

		return 'doc';
	}

	private function build_scope_key( string $scope_type, string $uri ): string {
		if ( 'links' === $scope_type || 'expression' === $scope_type ) {
			$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
			return md5( '' !== $query ? $path . '?' . $query : $path );
		}
		return '';
	}

	private function parse_interval( string $interval ): float {
		if ( 1 === preg_match( '/^(\d+)ms$/', $interval, $m ) ) {
			return (float) $m[1] / 1000.0;
		}
		if ( 1 === preg_match( '/^(\d+)h$/', $interval, $m ) ) {
			return (float) $m[1] * 3600.0;
		}
		if ( 1 === preg_match( '/^(\d+)m$/', $interval, $m ) ) {
			return (float) $m[1] * 60.0;
		}
		if ( 1 === preg_match( '/^(\d+)s$/', $interval, $m ) ) {
			return (float) $m[1];
		}
		return 1.0;
	}

	/**
	 * Persists an auto-block access rule for the client, expiring after `$interval`.
	 *
	 * @param string $client The address, or an IPv6 client's /64 (`IpUtil::subject()`),
	 *                       which is stored as a subnet rule.
	 */
	private function persist_auto_block( string $client, string $interval, string $rule_id, string $rule_name ): void {
		if ( '' === $client ) {
			return;
		}

		$config_type = Str::contains( $client, '/' ) ? 'subnets' : 'ips';

		if ( $this->access_repo->has_active_auto_block( $config_type, $client ) ) {
			return;
		}

		$interval_sec    = (int) ceil( $this->parse_interval( $interval ) );
		$trigger_details = (string) wp_json_encode( array( 'rate_limit_rule_id' => $rule_id ) );

		$this->access_repo->create_auto_block( $config_type, $client, $trigger_details, $interval_sec );

		do_action( self::AUTO_BLOCK_HOOK, $client, $rule_name, $interval_sec ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	private function block(): void {
		WafErrorPage::too_many_requests();
	}

	private function challenge(): void {
		if ( ChallengeService::has_valid_cookie( $this->request ) ) {
			return;
		}
		WafErrorPage::challenge( $this->request->get_uri() );
	}
}
