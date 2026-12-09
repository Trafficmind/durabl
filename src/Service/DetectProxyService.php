<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\TrafficmindProbe;

defined( 'ABSPATH' ) || exit;

/**
 * Drives the proxy-detection round-trip.
 *
 * The plugin asks the platform to call back into this site; the panel echoes
 * a one-time nonce and the source IP(s) it connected from. We then look across
 * the IP-bearing request headers to find which one carried the panel's IP — that
 * header is the one that reliably carries the real client IP behind a proxy.
 *
 * This stores a recommendation only; the actual IP resolution and its
 * configuration vocabulary live in {@see IpResolver} (Tools/), which this
 * service reads from and populates.
 */
class DetectProxyService {

	/**
	 * All three are **network-scoped** ({@see NetworkOptions}), like the
	 * {@see IpResolver} options this round-trip populates: the detection describes
	 * the one webserver the network runs on, and the two throttles must not let N
	 * blogs each run their own round-trip against it.
	 */
	const OPTION_NONCE               = DURABL_PREFIX . 'detect_proxy_nonce';
	const OPTION_NEXT_CHECK          = DURABL_PREFIX . 'detect_proxy_next_check';
	const OPTION_PRESET_RANGES_CHECK = DURABL_PREFIX . 'trusted_proxy_preset_ranges_next_check';

	/**
	 * The nonce's expiry bounds a nonce left behind by a request that died before its
	 * `finally`; on the normal path `finally` deletes it. It outlasts the longest
	 * legitimate wait: this site's panel call, or the panel's own wait for the callback
	 * plus an allowance for connecting to this site, whichever is longer, plus a margin.
	 */
	const PANEL_CALLBACK_WAIT_SECONDS = 10;
	const CONNECT_ALLOWANCE_SECONDS   = 10;
	const NONCE_MARGIN_SECONDS        = 5;

	/**
	 * When the last detection round-trip finished and how it ended: `{at: int, result: string}`.
	 * Network-scoped like the rest, born that way (outside `keys()` and the prime), not autoloaded.
	 */
	public const OPTION_LAST_CHECK = DURABL_PREFIX . 'detect_proxy_last_check';

	/** A round-trip found the header that carries the client IP. */
	public const CHECK_FOUND = 'found';

	/** A round-trip was delivered, but no header carried the panel's address. */
	public const CHECK_NOT_FOUND = 'not_found';

	/** The panel could not be reached, or never delivered its callback. */
	public const CHECK_UNAVAILABLE = 'unavailable';

	/**
	 * Daily refresh of the panel-delivered trusted-proxy presets and platform
	 * user agents. Booked/cleared through {@see \Durabl\Plugin\Cron\CronRegistry};
	 * the handler lives in {@see \Durabl\Plugin\Plugin} so the service graph is
	 * only built when the tick actually fires.
	 */
	public const PRESETS_REFRESH_HOOK = DURABL_PREFIX . 'refresh_trusted_proxy_presets';

	/**
	 * How long one network-wide preset refresh suppresses the next
	 * ({@see \Durabl\Plugin\Cron\NetworkJobGuard::JOB_PRESETS_REFRESH}).
	 *
	 * Half the daily interval, like the other guarded jobs: the event is booked in
	 * every blog's own `cron` option from that blog's own activation, so two blogs'
	 * ticks can be hours apart — wide enough to collapse them into one upstream fetch,
	 * short enough that tomorrow's refresh is never the one suppressed.
	 */
	public const PRESETS_REFRESH_WINDOW = 12 * HOUR_IN_SECONDS;

	/**
	 * Cooldown between detection round-trips. Within this window the scanner
	 * reuses the stored recommendation instead of probing again.
	 */
	const DETECT_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Cooldown between trusted-proxy preset range refreshes.
	 */
	const PRESET_RANGES_TTL = DAY_IN_SECONDS;

	/**
	 * Arguments of the out-of-band preset refresh: the update-time fetch, the retry
	 * after a failed fetch and the admin catch-up. Distinct from the daily event's
	 * (none), so {@see schedule_presets_refresh()} never mistakes a pending one-shot
	 * for the recurring booking, and at most one out-of-band refresh is pending per blog.
	 *
	 * @var string[]
	 */
	public const PRESETS_ONE_SHOT_ARGS = array( 'one_shot' );

	/**
	 * Delays of the retries after a failed preset refresh, in order. Without them a
	 * failed first fetch leaves the caches empty until the next daily tick — no
	 * trusted `durabl` ranges, so every request reads as having bypassed the edge.
	 * Once the ladder is exhausted only the daily tick and the admin catch-up remain;
	 * a successful refresh resets it.
	 *
	 * @var int[]
	 */
	public const PRESETS_RETRY_DELAYS = array(
		5 * MINUTE_IN_SECONDS,
		30 * MINUTE_IN_SECONDS,
		2 * HOUR_IN_SECONDS,
		6 * HOUR_IN_SECONDS,
	);

	/**
	 * Index into {@see PRESETS_RETRY_DELAYS} of the next retry. Network-scoped like
	 * the caches it fills, so the ladder is bounded per network rather than per blog.
	 */
	const OPTION_PRESETS_RETRY_ATTEMPT = DURABL_PREFIX . 'trusted_proxy_presets_retry_attempt';

	/**
	 * Earliest time the admin catch-up ({@see schedule_presets_catch_up()}) may book
	 * another refresh. Network-scoped: one throttle for every admin of the network.
	 */
	const OPTION_PRESETS_CATCH_UP_NEXT = DURABL_PREFIX . 'trusted_proxy_presets_catch_up_next';

	/** Minimum interval between two admin catch-up refreshes. */
	public const PRESETS_CATCH_UP_INTERVAL = HOUR_IN_SECONDS;

	/**
	 * Request headers that may carry the real client IP, highest priority first.
	 * The key is the canonical header label; the value is its $_SERVER key.
	 *
	 * @var array<string, string>
	 */
	private const IP_HEADERS = array(
		'TM-Client-IP'     => 'HTTP_TM_CLIENT_IP',
		'CF-Connecting-IP' => 'HTTP_CF_CONNECTING_IP',
		'X-Real-IP'        => 'HTTP_X_REAL_IP',
		'X-Forwarded-For'  => 'HTTP_X_FORWARDED_FOR',
		'REMOTE_ADDR'      => 'REMOTE_ADDR',
	);

	/** @var PlatformConnection */
	private $connection;

	public function __construct( PlatformConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Book the daily preset refresh. Idempotent. Activation additionally books a
	 * due-now one-shot ({@see \Durabl\Plugin\Lifecycle\Activator}), so the
	 * caches fill on the next cron spawn instead of a day later.
	 *
	 * Must be called before {@see schedule_presets_refresh_now()}: the guard below
	 * only checks whether *some* event exists on the hook, so a pending one-shot
	 * would suppress the recurring booking.
	 */
	public static function schedule_presets_refresh(): void {
		if ( false === wp_next_scheduled( self::PRESETS_REFRESH_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::PRESETS_REFRESH_HOOK );
		}
	}

	/**
	 * Book a due-now one-shot refresh on the same hook. Deliberately does not clear
	 * the hook first (unlike the file installers, which own a dedicated install
	 * hook): that would drop the recurring event this shares the hook with.
	 */
	public static function schedule_presets_refresh_now(): void {
		wp_schedule_single_event( time(), self::PRESETS_REFRESH_HOOK );
	}

	/**
	 * Book an out-of-band refresh `$delay` seconds from now, unless one is already
	 * pending on this blog. It runs the same handler as the daily tick, so on a
	 * network it is still deduplicated by
	 * {@see \Durabl\Plugin\Cron\NetworkJobGuard::JOB_PRESETS_REFRESH}.
	 *
	 * Called by the update-time catch-up ({@see \Durabl\Plugin\Lifecycle\Upgrader}),
	 * which an update needs because WordPress never runs the activation hook — and
	 * with it the activation's own due-now fetch — on a plugin update.
	 *
	 * @return bool True when a refresh was booked by this call.
	 */
	public static function schedule_presets_refresh_soon( int $delay = 0 ): bool {
		if ( false !== wp_next_scheduled( self::PRESETS_REFRESH_HOOK, self::PRESETS_ONE_SHOT_ARGS ) ) {
			return false;
		}

		// Without `$wp_error` a booked event answers `true` and a refusal `false`.
		return false !== wp_schedule_single_event( time() + max( 0, $delay ), self::PRESETS_REFRESH_HOOK, self::PRESETS_ONE_SHOT_ARGS );
	}

	/**
	 * Admin-request catch-up for a network whose caches have never been filled —
	 * WP-Cron could not reach the panel yet, or no visitor has fired the cron since
	 * activation. Books a due-now refresh and nudges the cron runner, so an admin
	 * opening wp-admin starts the fetch without relying on visitor traffic.
	 *
	 * Throttled to one booking per {@see PRESETS_CATCH_UP_INTERVAL} per network, so a
	 * panel that stays unreachable costs one background fetch an hour, not one per
	 * admin page view. Cheap on the steady state: the first check reads an autoloaded
	 * option, and a refresh that succeeded once never books again.
	 */
	public static function schedule_presets_catch_up(): void {
		if ( self::has_any_range( NetworkOptions::get( IpResolver::OPTION_PRESET_RANGES, array() ) ) ) {
			return;
		}

		// A refresh that succeeded once arms the throttle, even with a panel that
		// legitimately serves no ranges; only a never-filled cache needs catching up.
		if ( 0 !== (int) NetworkOptions::get( self::OPTION_PRESET_RANGES_CHECK, 0 ) ) {
			return;
		}

		if ( time() < (int) NetworkOptions::get( self::OPTION_PRESETS_CATCH_UP_NEXT, 0 ) ) {
			return;
		}

		if ( ! self::schedule_presets_refresh_soon() ) {
			return;
		}

		NetworkOptions::update( self::OPTION_PRESETS_CATCH_UP_NEXT, time() + self::PRESETS_CATCH_UP_INTERVAL, false );

		// `admin_init` runs after `wp_loaded`, where WordPress spawns the cron runner
		// for the request, so the due event needs a nudge of its own.
		spawn_cron();
	}

	/**
	 * Book the next retry after a failed refresh, following
	 * {@see PRESETS_RETRY_DELAYS}. A no-op once the ladder is exhausted, and while an
	 * out-of-band refresh is already pending: that refresh retries anyway, and a
	 * failure on its own run books the next step. WP-Cron unschedules a single event
	 * before running it, so a failing retry is not mistaken for a pending one.
	 */
	private static function schedule_presets_retry(): void {
		$attempt = (int) NetworkOptions::get( self::OPTION_PRESETS_RETRY_ATTEMPT, 0 );
		if ( $attempt < 0 || $attempt >= count( self::PRESETS_RETRY_DELAYS ) ) {
			return;
		}

		if ( self::schedule_presets_refresh_soon( self::PRESETS_RETRY_DELAYS[ $attempt ] ) ) {
			NetworkOptions::update( self::OPTION_PRESETS_RETRY_ATTEMPT, $attempt + 1, false );
		}
	}

	/** Clear both the daily and any pending one-shot preset refresh. */
	public static function unschedule_presets_refresh(): void {
		Cron::unschedule_hook( self::PRESETS_REFRESH_HOOK );
	}

	/**
	 * Start the round-trip: mint and store a one-time nonce, then ask the panel
	 * to call back into our public receiver.
	 *
	 * Leaves the stored recommendation alone: only a validated callback
	 * ({@see self::process_callback()}) replaces it. Clearing it here meant any
	 * probe that failed — panel unreachable, site not reachable from outside, a
	 * non-2xx callback — wiped the header a previous probe had verified, and
	 * {@see IpResolver::build_auto_candidates()} then put the connection IP first:
	 * behind a proxy every visitor collapses onto one address, which rate-limit
	 * auto-blocks and access rules then act on. Nothing stale can be reported as
	 * fresh either: the panel answers `delivered` only for a 2xx callback, and the
	 * callback answers 2xx only after it has written the new value.
	 *
	 * Not consent-gated: it serves an administrator's explicit request (the IP
	 * Detection button, Getting started). Automatic callers go through
	 * {@see self::run_detection()} or check the consent themselves.
	 *
	 * @return array<string, mixed> The panel's response (delivered flag + IPs).
	 */
	public function initiate(): array {
		$nonce = wp_generate_password( 32, false );
		NetworkOptions::update(
			self::OPTION_NONCE,
			array(
				'nonce'      => $nonce,
				'expires_at' => time() + self::nonce_lifetime(),
			),
			false
		);

		$callback_url = rest_url( 'detect-proxy/v1/callback' );

		try {
			$result = $this->connection->detect_proxy( $callback_url, $nonce );
		} catch ( ApiException $e ) {
			$this->record_check( self::CHECK_UNAVAILABLE );
			throw $e;
		} finally {
			self::forget_nonce( $nonce );
		}

		if ( empty( $result['delivered'] ) ) {
			$this->record_check( self::CHECK_UNAVAILABLE );
		} else {
			// The callback wrote the recommendation in another request: read it fresh.
			$found = $this->get_recommendation( true );
			$this->record_check( '' !== $found && 'UNKNOWN' !== $found ? self::CHECK_FOUND : self::CHECK_NOT_FOUND );
		}

		return $result;
	}

	/**
	 * Drop the round-trip's nonce unless a detection started meanwhile has replaced it,
	 * so ending one round-trip never voids the callback another one waits for. Read past
	 * this request's cache: the other detection wrote in its own request.
	 *
	 * Read, compare and delete are not atomic: a detection storing its nonce in between
	 * loses it and ends `unavailable`. That costs one detection; the next one succeeds.
	 */
	private static function forget_nonce( string $nonce ): void {
		NetworkOptions::flush_cache( self::OPTION_NONCE );
		$stored = self::stored_nonce( NetworkOptions::get( self::OPTION_NONCE, null ) );
		if ( null !== $stored && $stored['nonce'] === $nonce ) {
			NetworkOptions::delete( self::OPTION_NONCE );
		}
	}

	/** Seconds a round-trip's nonce stays valid; see {@see self::PANEL_CALLBACK_WAIT_SECONDS}. */
	private static function nonce_lifetime(): int {
		return max( ApiClient::timeout_ceiling(), self::PANEL_CALLBACK_WAIT_SECONDS + self::CONNECT_ALLOWANCE_SECONDS ) + self::NONCE_MARGIN_SECONDS;
	}

	/**
	 * The stored round-trip as `{nonce, expires_at}`, or null for anything else — nothing
	 * stored, or a value of another shape, such as a plain string with no expiry.
	 *
	 * @param mixed $stored
	 * @return array{nonce: string, expires_at: int}|null
	 */
	private static function stored_nonce( $stored ): ?array {
		if ( ! is_array( $stored ) || ! isset( $stored['nonce'], $stored['expires_at'] ) || ! is_string( $stored['nonce'] ) || '' === $stored['nonce'] || ! is_int( $stored['expires_at'] ) ) {
			return null;
		}

		return array(
			'nonce'      => $stored['nonce'],
			'expires_at' => $stored['expires_at'],
		);
	}

	/**
	 * Remember when a round-trip ended and how. Not autoloaded: only the Tools card reads it.
	 */
	private function record_check( string $result ): void {
		NetworkOptions::update(
			self::OPTION_LAST_CHECK,
			array(
				'at'     => time(),
				'result' => $result,
			),
			false
		);
	}

	/**
	 * The last round-trip as the settings read reports it.
	 *
	 * @return array{at: ?string, result: ?string} `at` is UTC ISO 8601; both null before the first check.
	 */
	private function last_check(): array {
		$stored = NetworkOptions::get( self::OPTION_LAST_CHECK, array() );
		$known  = array( self::CHECK_FOUND, self::CHECK_NOT_FOUND, self::CHECK_UNAVAILABLE );
		if ( ! is_array( $stored ) || empty( $stored['at'] ) || ! in_array( $stored['result'] ?? null, $known, true ) ) {
			return array(
				'at'     => null,
				'result' => null,
			);
		}

		return array(
			'at'     => gmdate( 'c', (int) $stored['at'] ),
			'result' => $stored['result'],
		);
	}

	/**
	 * Throttled detection for the automatic callers (the scanner and the
	 * resolver's booking). Within the cooldown window it skips the round-trip
	 * and reuses the stored recommendation; otherwise it runs a fresh round-trip
	 * and, on success, opens a new cooldown window.
	 *
	 * Without the "Automatic proxy detection" consent
	 * ({@see ConsentService::AGREEMENT_PROXY_DETECTION}) no round-trip is made
	 * and the result says `skipped`. The preset refresh carries no site data and
	 * runs either way.
	 *
	 * Propagates ApiException from the underlying call so the caller can report
	 * "could not verify".
	 *
	 * @return array{delivered: bool, recommendation: string, cached: bool, skipped: bool}
	 */
	public function run_detection(): array {
		$this->refresh_trusted_proxy_ranges();

		if ( ! ConsentService::granted( ConsentService::AGREEMENT_PROXY_DETECTION ) ) {
			return array(
				'delivered'      => false,
				'recommendation' => '',
				'cached'         => false,
				'skipped'        => true,
			);
		}

		$next_check = (int) NetworkOptions::get( self::OPTION_NEXT_CHECK, 0 );
		if ( time() < $next_check ) {
			return array(
				'delivered'      => true,
				'recommendation' => $this->get_recommendation(),
				'cached'         => true,
				'skipped'        => false,
			);
		}

		$result    = $this->initiate();
		$delivered = ! empty( $result['delivered'] );

		if ( ! $delivered ) {
			return array(
				'delivered'      => false,
				'recommendation' => '',
				'cached'         => false,
				'skipped'        => false,
			);
		}

		NetworkOptions::update( self::OPTION_NEXT_CHECK, time() + self::DETECT_TTL, false );

		return array(
			'delivered'      => true,
			'recommendation' => $this->get_recommendation( true ),
			'cached'         => false,
			'skipped'        => false,
		);
	}

	/**
	 * Whether `$nonce` is the one the round-trip in flight is waiting for, and not expired.
	 * Shared by the callback and its WAF exemption
	 * ({@see \Durabl\Plugin\Waf\WafExemptions::is_proxy_detection_callback()}), so the
	 * two cannot disagree. An expired or malformed stored value is deleted: no callback
	 * can match it any more.
	 */
	public static function callback_nonce_valid( string $nonce ): bool {
		$raw = NetworkOptions::get( self::OPTION_NONCE, null );
		if ( null === $raw || false === $raw ) {
			return false;
		}

		$stored = self::stored_nonce( $raw );
		if ( null === $stored || $stored['expires_at'] <= time() ) {
			NetworkOptions::delete( self::OPTION_NONCE );
			return false;
		}

		return '' !== $nonce && hash_equals( $stored['nonce'], $nonce );
	}

	/**
	 * Handle the panel's callback: validate the nonce, then find which request
	 * header carried one of the panel's source IPs and store it as the
	 * recommended IP source. The nonce is single-use.
	 *
	 * @param string[] $panel_ips IPs the panel reported connecting from.
	 * @param string   $nonce     Nonce echoed back by the panel.
	 * @return array<string, mixed>
	 */
	public function process_callback( array $panel_ips, string $nonce ): array {
		if ( ! self::callback_nonce_valid( $nonce ) ) {
			return array( 'ok' => false );
		}

		// One-shot: consume the nonce regardless of the matching outcome.
		NetworkOptions::delete( self::OPTION_NONCE );

		$panel_ips = array_values(
			array_filter(
				array_map( 'trim', $panel_ips ),
				static function ( string $value ): bool {
					return '' !== $value && '0' !== $value;
				}
			)
		);
		$trusted   = IpResolver::unified_trusted_proxies();

		$recommendation = 'UNKNOWN';
		foreach ( self::IP_HEADERS as $server_key ) {
			if ( ! isset( $_SERVER[ $server_key ] ) ) {
				continue;
			}

			$raw = sanitize_text_field( wp_unslash( $_SERVER[ $server_key ] ) );
			if ( '' === $raw ) {
				continue;
			}

			// Resolve the header to a client IP using the same chain/trusted-proxy
			// rules as the live resolver, then compare against the panel's IPs.
			$candidate = IpUtil::resolve( array( $raw ), $trusted );
			if ( '' !== $candidate && in_array( $candidate, $panel_ips, true ) ) {
				$recommendation = $server_key;
				break;
			}
		}

		// Autoloaded: the recommendation is read on every front-end request by the IP
		// resolver, so it must not cost an extra query.
		NetworkOptions::update( IpResolver::OPTION_RECOMMENDATION, $recommendation, true );

		return array(
			'ok'             => true,
			'recommendation' => $recommendation,
		);
	}

	/**
	 * The header recommended by the most recent successful detection, or '' if
	 * detection has not produced a result yet.
	 *
	 * The callback that writes this option runs in a separate request, so a
	 * caller that triggered detection in the current request (e.g. the scanner)
	 * holds a stale option cache — pass $fresh to bypass it.
	 */
	public function get_recommendation( bool $fresh = false ): string {
		if ( $fresh ) {
			NetworkOptions::flush_cache( IpResolver::OPTION_RECOMMENDATION );
		}

		return (string) NetworkOptions::get( IpResolver::OPTION_RECOMMENDATION, '' );
	}

	/**
	 * The configured IP source: '' (automatic) or a specific $_SERVER key.
	 */
	public function get_how_get_ips(): string {
		return (string) NetworkOptions::get( IpResolver::OPTION_HOW_GET_IPS, IpResolver::METHOD_AUTO );
	}

	/**
	 * Persist the IP source. Rejects values that are neither "automatic" nor a
	 * known header key.
	 */
	public function set_how_get_ips( string $value ): bool {
		if ( IpResolver::METHOD_AUTO !== $value && ! array_key_exists( $value, IpResolver::METHODS ) ) {
			return false;
		}

		NetworkOptions::update( IpResolver::OPTION_HOW_GET_IPS, $value, true );

		return true;
	}

	/**
	 * Persist the manual trusted-proxy list, one valid IP or CIDR range per line.
	 *
	 * The whole list is refused, and the stored one kept, when any entry is not a valid
	 * IP or CIDR range ({@see IpUtil::invalid_proxy_entries()}). Dropping such entries
	 * instead would store a list of only invalid entries as an empty one, and an empty
	 * list means "no trusted proxy entered", which trusts every private peer
	 * ({@see IpResolver::peer_is_declared()}): the widest trust there is. An empty value
	 * is a valid list and clears it.
	 *
	 * @return bool False when the list was refused and nothing was stored.
	 */
	public function set_trusted_proxies( string $value ): bool {
		if ( array() !== IpUtil::invalid_proxy_entries( $value ) ) {
			return false;
		}

		NetworkOptions::update( IpResolver::OPTION_TRUSTED, implode( "\n", IpUtil::parse_proxy_list( $value ) ), true );

		return true;
	}

	/**
	 * Persist the trusted-proxy preset. Accepts '' (none) or a known preset key.
	 */
	public function set_trusted_proxy_preset( string $value ): bool {
		if ( '' !== $value && ! array_key_exists( $value, IpResolver::PRESETS ) ) {
			return false;
		}

		NetworkOptions::update( IpResolver::OPTION_TRUSTED_PRESET, $value, true );

		return true;
	}

	/**
	 * Refresh the caches fed by the public GET /plugin/v1/trusted-proxy-presets route:
	 * the per-preset trusted-proxy ranges and the platform's own user agents
	 * ({@see TrafficmindProbe}). Self-throttled via {@see PRESET_RANGES_TTL} unless
	 * $force. On failure both last-known maps are kept and a retry is booked
	 * ({@see schedule_presets_retry()}); a success resets the retry ladder. Only
	 * well-formed entries are stored, so a malformed response can
	 * never widen trust or silence request logging — and a response that yields no
	 * ranges at all counts as a failure rather than as "clear the cache".
	 */
	public function refresh_trusted_proxy_ranges( bool $force = false ): bool {
		if ( ! $force && time() < (int) NetworkOptions::get( self::OPTION_PRESET_RANGES_CHECK, 0 ) ) {
			return true;
		}

		try {
			$response = $this->connection->get_trusted_proxy_presets();
		} catch ( \Throwable $e ) {
			self::schedule_presets_retry();

			return false;
		}

		$presets     = is_array( $response['presets'] ?? null ) ? $response['presets'] : array();
		$user_agents = is_array( $response['user_agents'] ?? null ) ? $response['user_agents'] : array();

		$clean = array();
		foreach ( $presets as $key => $ranges ) {
			if ( ! is_array( $ranges ) ) {
				continue;
			}
			$clean[ (string) $key ] = IpUtil::parse_proxy_list( implode( "\n", $ranges ) );
		}

		// A 200 that yields no usable range — empty payload, unexpected shape, an
		// edge/CDN response that never reached the panel — is a failure, whatever
		// the cache holds. Over a live cache, dropping the selected preset's ranges
		// makes IpResolver stop trusting the proxy, so every visitor behind it
		// resolves to that proxy's single IP (the "everyone looks like one
		// attacker" failure documented on IpResolver::build_auto_candidates()) and
		// blocklists, access rules and rate limits misfire site-wide. Over an empty
		// one, accepting it would arm the daily throttle and silence the admin
		// catch-up, leaving a fresh install without the platform's ranges for a
		// day. Keep both last-known maps, leave the throttle un-armed and report
		// failure so a retry is booked.
		if ( ! self::has_any_range( $clean ) ) {
			self::schedule_presets_retry();

			return false;
		}

		// Both autoloaded: read on every inspected front-end request (IP
		// resolution and the request-log probe exclusion).
		NetworkOptions::update( IpResolver::OPTION_PRESET_RANGES, $clean, true );
		NetworkOptions::update( TrafficmindProbe::OPTION_USER_AGENTS, TrafficmindProbe::sanitize_map( $user_agents ), true );
		NetworkOptions::update( self::OPTION_PRESET_RANGES_CHECK, time() + self::PRESET_RANGES_TTL, false );
		NetworkOptions::delete( self::OPTION_PRESETS_RETRY_ATTEMPT );

		return true;
	}

	/**
	 * True when a preset map carries at least one range for at least one preset.
	 * Takes mixed so a garbage cached value (hand-edited option, older format)
	 * reads as "no ranges" instead of blocking a legitimate refresh.
	 *
	 * @param mixed $map
	 */
	private static function has_any_range( $map ): bool {
		if ( ! is_array( $map ) ) {
			return false;
		}

		foreach ( $map as $ranges ) {
			if ( is_array( $ranges ) && ! empty( $ranges ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Settings payload for the admin UI: the current source, the detected
	 * recommendation, and the selectable options.
	 *
	 * @param bool $after_write The settings were just written in this request.
	 * @return array<string, mixed>
	 */
	public function get_settings( bool $after_write = false ): array {
		$options = array(
			array(
				'value' => IpResolver::METHOD_AUTO,
				'label' => 'Automatic (recommended)',
			),
		);
		foreach ( IpResolver::METHODS as $value => $label ) {
			$options[] = array(
				'value' => $value,
				'label' => $label,
			);
		}

		$presets = array(
			array(
				'value' => '',
				'label' => 'None',
			),
		);
		foreach ( IpResolver::PRESETS as $value => $preset ) {
			$presets[] = array(
				'value' => $value,
				'label' => $preset['label'],
			);
		}

		$last    = $this->last_check();
		$request = Request::instance();

		// What the plugin resolves for this very request: the administrator's own address, and
		// the `$_SERVER` key it was read from ('' when no single key carries it). After a write
		// it is resolved again under the settings just stored — the request's own was resolved
		// before them, and would show the old settings' answer as the new ones'.
		$detected = $after_write
			? $request->resolve_ip_now()
			: array(
				'ip'     => $request->get_ip(),
				'source' => $request->get_ip_source(),
			);

		return array(
			'how_get_ips'          => $this->get_how_get_ips(),
			'recommendation'       => $this->get_recommendation(),
			'detected_ip'          => $detected['ip'],
			'detected_source'      => $detected['source'],
			'last_check_at'        => $last['at'],
			'last_check_result'    => $last['result'],
			'options'              => $options,
			'trusted_proxies'      => (string) NetworkOptions::get( IpResolver::OPTION_TRUSTED, '' ),
			'trusted_proxy_preset' => (string) NetworkOptions::get( IpResolver::OPTION_TRUSTED_PRESET, '' ),
			'presets'              => $presets,
		);
	}

	/**
	 * Everything the Origin Protection manual on Settings → Origin protection renders into
	 * its commands: the edge ranges ({@see self::get_edge_ranges()}) and the folder
	 * WordPress's own `.htaccess` lives in, so the Apache steps name the real path
	 * instead of a placeholder. The route is network-scoped, so the path reaches
	 * nobody who could not read it off the server already.
	 *
	 * `get_home_path()` rather than `ABSPATH`: WordPress in a subdirectory keeps
	 * `.htaccess` in the site root, above `ABSPATH`. It is defined wherever the
	 * admin includes are (admin-ajax, which the React admin goes through); the
	 * fallback is the same one {@see \Durabl\Plugin\Admin\ScannerCredentialsHandler} uses.
	 *
	 * @return array{ipv4: string[], ipv6: string[], wordpress_path: string}
	 */
	public function get_origin_protection(): array {
		$home_path = function_exists( 'get_home_path' ) ? get_home_path() : ABSPATH;

		return array_merge(
			$this->get_edge_ranges(),
			array( 'wordpress_path' => untrailingslashit( (string) $home_path ) )
		);
	}

	/**
	 * The Trafficmind edge ranges, split by family, for the Origin Protection
	 * manual on Settings → Domain: the operator pastes them into an nginx/Apache
	 * allowlist that closes the origin to everything but the edge.
	 *
	 * Read from the same daily-synced cache {@see TrafficmindProbe} trusts
	 * ({@see IpResolver::preset_ranges()} re-validates every entry), so a valid
	 * entry is an IP or CIDR and a `:` tells IPv6 from IPv4. Both lists are empty
	 * until the first successful refresh — the UI must then withhold the config,
	 * since an allowlist with no edge entries would close the origin to the edge too.
	 *
	 * @return array{ipv4: string[], ipv6: string[]}
	 */
	public function get_edge_ranges(): array {
		$ipv4 = array();
		$ipv6 = array();
		foreach ( IpResolver::preset_ranges( TrafficmindProbe::KEY ) as $range ) {
			if ( Str::contains( $range, ':' ) ) {
				$ipv6[] = $range;
			} else {
				$ipv4[] = $range;
			}
		}

		return array(
			'ipv4' => $ipv4,
			'ipv6' => $ipv6,
		);
	}
}
