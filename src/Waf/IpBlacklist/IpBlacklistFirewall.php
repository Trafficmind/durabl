<?php
namespace Durabl\Plugin\Waf\IpBlacklist;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\IpBlacklistKeyRefusal;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Client\BlocklistConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Installer\IpBlacklistInstaller;
use Durabl\Plugin\Model\AccessRule;
use Durabl\Plugin\Model\BlacklistCache;
use Durabl\Plugin\Repository\AccessRulesRepository;
use Durabl\Plugin\Repository\BlacklistCacheRepository;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Tools\Ip\BlacklistChecker;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Waf\WafExemptions;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether the client IP is on the upstream blacklist and, if so,
 * makes that fact actionable for AccessRulesFirewall — but never grants
 * any privilege on a "not blacklisted" verdict.
 *
 * Two-table split:
 *   - `durabl_blacklist_cache` memoises every lookup verdict
 *     ({clean, blacklisted}) with a TTL. Lives only to spare us the local
 *     snapshot probe and the platform round-trip on the next request
 *     for the same IP. Has zero firewall semantics: a `clean` row does
 *     NOT whitelist the IP.
 *   - `durabl_access_rules` continues to receive a `block` row when,
 *     and only when, the verdict is `blacklisted`. That row is what
 *     AccessRulesFirewall (next in the chain) matches against, and what
 *     the Access Rules UI renders with forensic detail.
 *
 * Per-request flow:
 *   -. Consent withdrawn or no connection ({@see self::is_enabled()}) → return.
 *   0. No snapshot pair on disk ({@see IpBlacklistInstaller::is_installed()})
 *      → return: nothing can be a candidate.
 *   1. Cache hit (either verdict) → return. Clean IPs simply fall through
 *      to the rest of the WAF chain; a blacklisted one gets its block row
 *      re-asserted first if none is active any more (see run()).
 *   2. Cache miss → Stage 1: ask the local snapshot binary
 *      (BlacklistChecker). If the IP isn't even a candidate, record a
 *      `clean` cache row.
 *   3. Candidate: hit the platform /check-ip-blacklist endpoint.
 *      Normalised to the shared `{value, blacklisted, details:[{source,
 *      category}]}` shape. A blacklisted verdict writes the block row into
 *      access_rules first (idempotent — see has_rule_for_ip_source) and is
 *      memoised only once that row is in place, so a cache hit at step 1
 *      always stands for a block that exists. A clean verdict first deletes
 *      the IP's own `ip_blacklist` row (a delisted address) and is memoised
 *      only once that delete ran.
 *   4. Panel unavailable: the call is cut off after
 *      {@see BlocklistConnection::CHECK_IP_TIMEOUT_SECONDS}, and any failure
 *      (transport, non-2xx including 429, unreadable answer, the IP missing
 *      from the answer) sets the
 *      network-wide {@see self::PANEL_BACKOFF_TRANSIENT} for
 *      {@see self::PANEL_BACKOFF_SECONDS} ({@see self::PANEL_QUOTA_BACKOFF_SECONDS}
 *      on a 429 whose Retry-After outlasts that). While it is set, candidates are not
 *      sent and nothing is cached for them — they fail open, as a failed call
 *      always has — so an outage costs one call and one warning per window
 *      instead of a held PHP worker per listed visitor.
 *
 * Registration: priority 1, MUST run before AccessRulesFirewall::inspect
 * (same priority, earlier in durabl.php) so the freshly-inserted
 * block row is visible when AccessRulesFirewall queries get_active_rules().
 */
class IpBlacklistFirewall {

	private const CONFIG_TYPE_IPS = 'ips';
	private const ACTION_BLOCK    = 'block';

	/**
	 * How long a cache row stays authoritative. 24h is the sweet spot
	 * between "stop hammering the platform for every fresh visitor"
	 * and "react quickly when a previously-clean IP gets listed".
	 */
	private const CACHE_TTL_SECONDS = DAY_IN_SECONDS;

	/**
	 * Network-wide "panel unavailable" marker. Network-wide because the panel's
	 * rate-limit budget is per installation and both tables of this layer are
	 * network-wide. Public so {@see \Durabl\Plugin\Lifecycle\Uninstaller}
	 * can drop it by key.
	 */
	public const PANEL_BACKOFF_TRANSIENT = DURABL_PREFIX . 'ip_blacklist_panel_backoff';

	/**
	 * How long one failed panel call suppresses the next. Not shorter than the
	 * panel's one-minute rate-limit window, so a 429 is not retried into the same
	 * exhausted budget.
	 */
	private const PANEL_BACKOFF_SECONDS = MINUTE_IN_SECONDS;

	/**
	 * How long a 429 suppresses the next call when the panel asks for longer than
	 * {@see self::PANEL_BACKOFF_SECONDS} — the spent daily check budget of an
	 * installation without `threat_intel_daily`, refused until midnight UTC. A quarter of an hour caps such a day at
	 * ~96 calls and warnings instead of one a minute. The per-minute route limiter
	 * asks for a minute at most and keeps the ordinary window, so a visitor who
	 * trips it by rotating addresses holds the check off for a minute, not this long.
	 */
	private const PANEL_QUOTA_BACKOFF_SECONDS = 15 * MINUTE_IN_SECONDS;

	/** @var Request */
	private $request;
	/** @var AccessRulesRepository */
	private $access_rules;
	/** @var BlacklistCacheRepository */
	private $cache;
	/** @var BlocklistConnection */
	private $platform;

	public static function inspect(): void {
		try {
			( new self(
				Request::instance(),
				new AccessRulesRepository(),
				new BlacklistCacheRepository(),
				new BlocklistConnection( BlocklistConnection::ip_blacklist_client() )
			) )->run();
		} catch ( \Throwable $e ) {
			// Never fatal a request because of the blacklist layer. Log the
			// failure so the issue surfaces in the structured log; downstream
			// firewalls keep handling the request normally.
			Logger::log_warning(
				'IpBlacklistFirewall::inspect failed: ' . $e->getMessage(),
				array( 'exception' => get_class( $e ) )
			);
		}
	}

	public function __construct(
		Request $request,
		AccessRulesRepository $access_rules,
		BlacklistCacheRepository $cache,
		BlocklistConnection $platform
	) {
		$this->request      = $request;
		$this->access_rules = $access_rules;
		$this->cache        = $cache;
		$this->platform     = $platform;
	}

	public function run(): void {
		if ( WafExemptions::is_admin_request() || ! self::is_enabled() ) {
			return;
		}

		// No snapshot pair on disk yet (a connected site before its first download,
		// or one without `threat_intel_daily` whose first download was refused):
		// stage 1 cannot list anything, so the cache probe and the `clean` upsert
		// per new visitor would be spent for nothing. The condition FirewallStatusService::readiness()
		// reports the layer by. Nothing is reported either way — this layer never
		// sets a verdict; AccessRulesFirewall still enforces rows already written.
		if ( ! IpBlacklistInstaller::is_installed() ) {
			return;
		}

		// Never blacklist-probe the scanner's own loopback IP (it would insert a
		// stray block row that stalls the next scan).
		if ( WafExemptions::is_self_request() ) {
			return;
		}

		// Same reason for the panel's IP (its signed push, its proxy-detection callback
		// and its performance host proof callback): a stray block row would outlive the
		// request.
		if ( WafExemptions::is_webhook_request( $this->request ) || WafExemptions::is_proxy_detection_callback( $this->request ) || WafExemptions::is_performance_host_proof( $this->request ) ) {
			return;
		}

		// An allowlisted IP is never probed and never promoted: the block row this
		// layer writes outlives the request, so without this an upstream-listed but
		// operator-trusted address would keep a live `block` rule in access_rules
		// (visible in the UI, and enforced the moment the allow rule is removed).
		if ( WafExemptions::is_allowlisted( $this->request ) ) {
			return;
		}

		$ip = $this->request->get_ip();

		// Cache hit short-circuits the local snapshot probe AND the
		// platform round-trip. The cache itself does not block or
		// allow anything — the block row in access_rules is what
		// AccessRulesFirewall picks up next in the chain.
		$cached = $this->cache->find_active( $ip );
		if ( null !== $cached ) {
			// A hit is not proof the rule survived: purge_cached_decisions()
			// drops verdicts and rules in two best-effort statements, so a
			// verdict outliving its row would pass a listed IP unblocked and
			// unlogged for the rest of the TTL. Re-assert it — one indexed
			// COUNT, blacklisted IPs only.
			if ( BlacklistCache::VERDICT_BLACKLISTED === $cached->verdict
				&& ! $this->access_rules->has_rule_for_ip_source( $ip, AccessRule::ACCESS_RULE_SOURCE_IP_BLACKLIST ) ) {
				$this->persist_block_rule( $ip, $cached->details );
			}

			return;
		}

		// Stage 1: coarse local filter. Not in the snapshot → record a
		// `clean` cache row so we don't re-open the binary on every hit.
		if ( ! BlacklistChecker::is_listed( $ip ) ) {
			$this->cache->upsert( $ip, BlacklistCache::VERDICT_CLEAN, null, self::CACHE_TTL_SECONDS );
			return;
		}

		// A recent panel call failed: fail open without calling it again, so a
		// burst from a listed range cannot pin a PHP worker per request on an
		// outage or keep spending an exhausted rate-limit budget. Checked only
		// here — cache hits must keep re-asserting block rows above.
		if ( false !== get_site_transient( self::PANEL_BACKOFF_TRANSIENT ) ) {
			return;
		}

		// Stage 2: candidate hit — ask the authoritative source for the
		// full verdict (action + details).
		$item = $this->resolve_action_via_platform( $ip );
		if ( null === $item ) {
			// The call failed and opened the back-off window: leave the cache
			// empty so the first candidate after the window asks again instead
			// of pinning a guess.
			return;
		}

		$details = empty( $item['details'] ) ? null : $item['details'];

		if ( ! $item['blacklisted'] ) {
			// A delisted address: drop the block row an earlier verdict wrote, or it
			// stays enforced until the next snapshot publish purges the source — a
			// 30-day quota window away without `threat_intel_daily`. The verdict is
			// memoised only once the row is gone, for the reason the block row goes
			// in before its verdict below: a `clean` hit consults no rule, so it
			// would keep a failed delete in place for CACHE_TTL_SECONDS.
			if ( ! $this->access_rules->delete_by_ip_source( $ip, AccessRule::ACCESS_RULE_SOURCE_IP_BLACKLIST ) ) {
				Logger::log_warning( 'IpBlacklistFirewall: failed to drop the block row of a delisted address' );
				return;
			}
			$this->cache->upsert( $ip, BlacklistCache::VERDICT_CLEAN, $details, self::CACHE_TTL_SECONDS );
			return;
		}

		// Order is load-bearing: the block row is what actually stops the IP,
		// the cache row is what stops us from ever asking again for
		// CACHE_TTL_SECONDS. Memoising first meant a failed INSERT (or any
		// write error, which this layer only logs) left the IP unblocked for
		// a full day — every later request short-circuits on the cache hit
		// above and never reaches the insert. So the rule goes in first and
		// the verdict is memoised only once a rule is actually in place.
		//
		// The has_rule_for_ip_source() call ahead of it is also the guard
		// against duplicate-insert noise when the cache expired while the
		// block row is still there (snapshot rollover hasn't fired yet).
		$blocked = $this->access_rules->has_rule_for_ip_source( $ip, AccessRule::ACCESS_RULE_SOURCE_IP_BLACKLIST )
			|| $this->persist_block_rule( $ip, $details );

		if ( $blocked ) {
			$this->cache->upsert( $ip, BlacklistCache::VERDICT_BLACKLISTED, $details, self::CACHE_TTL_SECONDS );
		}
	}

	/**
	 * Inserts a block row into durabl_access_rules so AccessRulesFirewall
	 * enforces and the Access Rules UI surfaces the IP. `$details` is stored
	 * verbatim in `trigger_details` when non-null so the UI can render *why*
	 * the rule was added (blocklist source, category, …).
	 *
	 * Returns whether the row is in place — the caller memoises the verdict
	 * only then, so a failed write is retried on the next request instead of
	 * being cached away for CACHE_TTL_SECONDS.
	 *
	 * @param array<int,array{source:string,category:string}>|null $details
	 */
	private function persist_block_rule( string $ip, ?array $details ): bool {
		$data = array(
			'action'      => self::ACTION_BLOCK,
			'config_type' => self::CONFIG_TYPE_IPS,
			'value'       => $ip,
			'source'      => AccessRule::ACCESS_RULE_SOURCE_IP_BLACKLIST,
		);
		if ( null !== $details ) {
			$data['trigger_details'] = $details;
		}

		$result = $this->access_rules->create( $data );
		if ( is_wp_error( $result ) ) {
			Logger::log_warning(
				'IpBlacklistFirewall: failed to persist block row',
				array(
					'error_code' => $result->get_error_code(),
					'error_msg'  => $result->get_error_message(),
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Asks the platform for the authoritative verdict on `$ip` and
	 * returns the matching sanitised item, or null when the call failed,
	 * the response shape is unexpected, or the IP isn't represented in
	 * the response. Every null opens the back-off window ({@see self::back_off()})
	 * and is never thrown — the caller skips the cache write on null.
	 *
	 * Mirrors SpamCheck's response handling so the shapes stay in lockstep
	 * if the platform adds shared fields later.
	 *
	 * @return array{value:string,blacklisted:bool,details:array<int,array{source:string,category:string}>}|null
	 */
	private function resolve_action_via_platform( string $ip ): ?array {
		try {
			$resource = $this->platform->check_ip_blacklist( array( $ip ) );
		} catch ( \Throwable $e ) {
			$this->back_off(
				array(
					'exception'   => get_class( $e ),
					'status'      => $e instanceof ApiException ? $e->status : null,
					'retry_after' => $e instanceof ApiException ? $e->retry_after : null,
					'message'     => $e->getMessage(),
				),
				self::back_off_seconds( $e )
			);
			return null;
		}

		if ( ! isset( $resource['data'] ) || ! is_array( $resource['data'] ) ) {
			$this->back_off( array( 'reason' => 'unexpected_response' ) );
			return null;
		}

		// By address, not spelling: the panel echoes the canonical form, and a
		// header-sourced IPv6 keeps whatever spelling it arrived in. A string match
		// would read every such answer as a panel fault and open the network-wide
		// window on a request the client can repeat at will.
		foreach ( $this->sanitize_items( $resource['data'] ) as $item ) {
			if ( IpUtil::same_address( $item['value'], $ip ) ) {
				return $item;
			}
		}

		$this->back_off( array( 'reason' => 'ip_missing_from_response' ) );
		return null;
	}

	/**
	 * The window a failed call opens: the long one only for a 429 whose
	 * `Retry-After` outlasts the ordinary window. A 429 without one is read as
	 * the short refusal — a missed long one costs a call a minute, a misread short
	 * one a quarter of an hour of unchecked candidates.
	 */
	public static function back_off_seconds( \Throwable $e ): int {
		$long = $e instanceof ApiException
			&& 429 === $e->status
			&& null !== $e->retry_after
			&& $e->retry_after > self::PANEL_BACKOFF_SECONDS;

		return $long ? self::PANEL_QUOTA_BACKOFF_SECONDS : self::PANEL_BACKOFF_SECONDS;
	}

	/**
	 * Opens the back-off window and logs the failure that opened it — the one
	 * warning per window, since candidates are not sent while the marker is set.
	 * Requests already in flight when the panel failed each log their own call.
	 * The visitor IP stays out of the line: it is shipped to the panel and
	 * identifies nothing about the outage.
	 *
	 * @param array<string, mixed> $context
	 */
	private function back_off( array $context, int $seconds = self::PANEL_BACKOFF_SECONDS ): void {
		set_site_transient( self::PANEL_BACKOFF_TRANSIENT, time(), $seconds );

		Logger::log_warning(
			'IpBlacklistFirewall: platform check failed; candidates fail open until the back-off expires',
			$context
		);
	}

	/**
	 * Normalises the platform's per-IP entries into the stable
	 * `{value, blacklisted, details:[{source,category}]}` shape used by
	 * both SpamCheck and the access_rules.trigger_details column. Drops
	 * entries that lack a non-empty `value`.
	 *
	 * @param array<int|string, mixed> $raw
	 * @return array<int, array{value:string,blacklisted:bool,details:array<int,array{source:string,category:string}>}>
	 */
	private function sanitize_items( array $raw ): array {
		$out = array();
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$value = isset( $item['value'] ) ? (string) $item['value'] : '';
			if ( '' === $value ) {
				continue;
			}
			$details = array();
			if ( isset( $item['details'] ) && is_array( $item['details'] ) ) {
				foreach ( $item['details'] as $detail ) {
					if ( ! is_array( $detail ) ) {
						continue;
					}
					$details[] = array(
						'source'   => isset( $detail['source'] ) ? (string) $detail['source'] : '',
						'category' => isset( $detail['category'] ) ? (string) $detail['category'] : '',
					);
				}
			}
			$out[] = array(
				'value'       => $value,
				'blacklisted' => ! empty( $item['blacklisted'] ),
				'details'     => $details,
			);
		}
		return $out;
	}

	/**
	 * Whether this layer runs at all — the one definition, read by {@see self::run()}
	 * and by {@see \Durabl\Plugin\Service\FirewallStatusService::readiness()},
	 * so the dashboard score and the scan's posture data cannot credit a layer that
	 * does not run. Static, like {@see \Durabl\Plugin\Waf\Challenge\ChallengeService::is_enabled()}.
	 *
	 * Two conditions. The administrator's explicit consent
	 * ({@see ConsentService::AGREEMENT_IP_BLACKLIST}, default off and never implied
	 * by a connection): the layer downloads a list and sends visitors' addresses to
	 * the service, so nothing runs before that choice. And a credential to ask with:
	 * a connected installation's token (its account's policy), or — with no
	 * account — the installation's restricted key the panel registered
	 * ({@see RestrictedKey::usable()}) and these routes have not refused for good
	 * ({@see IpBlacklistKeyRefusal}). Either way the plan only
	 * decides how fresh the snapshot is — daily with the `threat_intel_daily`
	 * capability, every 30 days without it
	 * ({@see \Durabl\Plugin\Installer\IpBlacklistInstaller}) — with a
	 * daily check budget upstream for an installation without it. A key still being
	 * registered, or one the panel refused, runs nothing.
	 */
	public static function is_enabled(): bool {
		return self::enforces_generated_rules()
			&& ( AccessGate::connected() || ( RestrictedKey::usable() && ! IpBlacklistKeyRefusal::refused() ) );
	}

	/**
	 * Whether the `ip_blacklist` rows this layer wrote into `access_rules` are
	 * enforced — the consent alone. Read by
	 * {@see \Durabl\Plugin\Waf\AccessRules\AccessRulesFirewall} on every
	 * request it evaluates, so a withdrawn consent stops the generated blocks at once
	 * even when the cleanup that deletes them
	 * ({@see \Durabl\Plugin\Installer\IpBlacklistInstaller::on_consent_revoked()})
	 * failed. Not the connection: a disconnect keeps the rows already confirmed, as
	 * it always has, until the next snapshot publish replaces them.
	 */
	public static function enforces_generated_rules(): bool {
		return ConsentService::granted( ConsentService::AGREEMENT_IP_BLACKLIST );
	}
}
