<?php

namespace Durabl\Plugin\Tools;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Lifecycle\SetupConsent;

defined( 'ABSPATH' ) || exit;

/**
 * Detects a working loopback strategy for self-requests (admin-ajax.php), and
 * owns the two signals that prove a request originated on this server:
 *
 *  - `X-TM-Loopback` — the scanner's self-requests; bound to a ~1-minute window, the
 *    request method and the request path;
 *  - `X-TM-Cron` — WordPress's `spawn_cron()` hit; bound to `wp-cron.php` and to
 *    one cron cycle.
 *
 * Both are HMACs of the per-site secret, **never the secret itself**: both leave
 * through the public domain where an edge/CDN sees the header, and either value
 * short-circuits all eight WAF layers ({@see \Durabl\Plugin\Waf\WafExemptions})
 * plus {@see \Durabl\Plugin\RequestLog\RequestRecorder}'s log exclusion. The
 * bounds are what keep an observed value from becoming a permanent bypass — do not
 * widen them, and do not "simplify" either back to sending the secret.
 *
 * Candidates tested in order on the first scan start — DIRECT-to-webserver first,
 * the public domain last.  For each server-local host (127.0.0.1, ::1, SERVER_ADDR)
 * several scheme+port bases are probed, cheapest/most-likely first:
 *
 *  1. http://{host}:{SERVER_PORT}  — the internal endpoint reconstructed from the LIVE request.
 *                                    SERVER_PORT is the webserver's real listen port (e.g. 80), which
 *                                    differs from the public port when TLS is terminated UPSTREAM: an
 *                                    nginx/php-fpm container answers plain http on :80 while the public
 *                                    URL is https.  This is what makes headless background scanning work
 *                                    behind Really Simple SSL etc. without knowing the container name —
 *                                    `http://{SERVER_ADDR}:80` is the auto-discovered equivalent of the
 *                                    Docker service name (both resolve to the nginx container).
 *  2. http://{host}                — plain http on :80 for webservers that don't expose SERVER_PORT.
 *  3. {public_scheme}://{host}     — the site's own scheme+port, for single-container setups where the
 *                                    webserver itself terminates TLS (no separate internal http port).
 *  4. admin_url()                  — the public domain, via hairpin NAT / external DNS.  Broadly
 *                                    reachable but a full external round-trip, so it is tried LAST.
 *
 * SERVER_ADDR: in multi-container Docker (nginx + php-fpm in separate containers) this is nginx's own IP
 * on the bridge network (set via `fastcgi_param SERVER_ADDR $server_addr`), reachable directly by PHP-FPM
 * because both containers share the network.  (REMOTE_ADDR is the upstream client IP, not the nginx IP.)
 * Equivalent scheme+port bases de-duplicate to a single probe, so a plain-http site adds no extra work.
 *
 * Why direct-first: the public-domain strategy is a real external round-trip — the request leaves
 * the box and comes back through whatever fronts the domain (a CDN edge, Sucuri, Really Simple SSL's
 * auto_prepend firewall, ...), which legitimately blocks it as anonymous inbound traffic.  A direct
 * hit to 127.0.0.1/SERVER_ADDR never leaves the box/network and arrives with a local REMOTE_ADDR that
 * edge firewalls don't filter, so it is preferred whenever reachable.  The public domain stays as a
 * fallback for hosts that can't reach their own webserver directly (and usually have no edge WAF).
 *
 * Each candidate is validated by an actual ping that must return HTTP 200 *and* the `ping:ok` marker
 * (see {@see test()}): a 403 / challenge / redirect from an edge WAF fails the probe, so a fronted
 * domain is rejected at detection time instead of being cached and silently dying mid-scan.
 *
 * The winning base URL (or the sentinel values 'site' / 'none') is cached in wp_options so
 * detection only runs once.  If all candidates fail, fire_step() falls back to WP-Cron.
 */
class LoopbackDetector {

	/**
	 * The detected strategy (one per address family) and, via
	 * `DURABL_LOOPBACK_SECRET_OPTION`, the key material its tokens are signed
	 * with. All **network-scoped** ({@see NetworkOptions}): whether this box can
	 * reach its own webserver, and on which base URL, is a property of the machine —
	 * one network is one webserver. Per-blog copies would re-run the probe sweep for
	 * every blog and let a self-request signed on one blog fail verification on
	 * another.
	 */
	public const OPTION_KEY     = DURABL_PREFIX . 'loopback_strategy';
	public const OPTION_KEY_V4  = DURABL_PREFIX . 'loopback_strategy_ipv4';
	private const STRATEGY_SITE = 'site';
	private const STRATEGY_NONE = 'none';
	private const TEST_TIMEOUT  = 3;
	// Domain prefixes for the two token derivations, so a value minted for one can
	// never be mistaken for — or reused as — the other, despite sharing the key.
	private const CRON_TOKEN_DOMAIN     = 'cron|';
	private const LOOPBACK_TOKEN_DOMAIN = 'lb|';
	// Length of a loopback token's validity window. The verifier also accepts the
	// previous one, so a token is good for 60–120s. Nothing can expire in flight:
	// every self-request is either fire-and-forget (timeout 0.01) or a blocking
	// probe with a 2s budget. Keep it tight — this is what bounds the damage of a
	// value observed at an edge/CDN, and lengthening it buys nothing.
	private const LOOPBACK_TOKEN_WINDOW = 60;
	// Direct/local probes answer in milliseconds or refuse instantly, so they get a
	// tighter budget than the public round-trip — the extra bases don't slow detection.
	private const DIRECT_TEST_TIMEOUT = 2;

	/** Memoized self-request verdicts for the current request (null until first computed).
	 *
	 * @var bool|null */
	private static $is_cron_self_request;
	/** @var bool|null */
	private static $is_loopback_request;

	/**
	 * Returns the loopback config for admin-ajax.php requests, or null when
	 * no loopback works and WP-Cron should be used instead.
	 *
	 * @return array{url:string,headers:array<string,string>}|null
	 */
	public static function get( bool $force_ipv4 = false ): ?array {
		$cached = self::cached_value( $force_ipv4 );
		if ( self::STRATEGY_NONE === $cached ) {
			return null;
		}
		return self::build_admin_ajax( $cached );
	}

	/**
	 * Builds a loopback-aware request URL and headers for an arbitrary URL.
	 * Used by checks that need to make HTTP requests back to the site (e.g. PublicConfigCheck).
	 * Falls back to the URL as-is when the cached strategy is 'site' or 'none'.
	 *
	 * @param  string $url Full URL produced by home_url(), site_url(), etc.
	 * @return array{url:string,headers:array<string,string>}
	 */
	public static function for_url( string $url, bool $force_ipv4 = false ): array {
		$cached = self::cached_value( $force_ipv4 );

		if ( self::STRATEGY_SITE !== $cached && self::STRATEGY_NONE !== $cached ) {
			$parsed = wp_parse_url( $url );
			$host   = ( $parsed['host'] ?? 'localhost' )
				. ( isset( $parsed['port'] ) ? ':' . $parsed['port'] : '' );
			$path   = $parsed['path'] ?? '/';
			$query  = isset( $parsed['query'] ) ? '?' . $parsed['query'] : '';

			return array(
				'url'     => rtrim( $cached, '/' ) . $path . $query,
				'headers' => array( 'Host' => $host ),
			);
		}

		return array(
			'url'     => $url,
			'headers' => array(),
		);
	}

	/**
	 * Fire one step of a background job at `admin-ajax.php?action=$action` and return at
	 * once: non-blocking, cookie-less, signed with {@see self::loopback_header()}, so the
	 * WAF exempts it and the handler accepts it only through
	 * {@see self::is_loopback_request()}.
	 *
	 * The shared transport of the chains that must not depend on WP-Cron reaching the
	 * public domain — the CDN scan ({@see \Durabl\Plugin\Service\CdnBackgroundScanService})
	 * and the two Tools → Database measurements
	 * ({@see \Durabl\Plugin\Service\SteppedStorageJob}). `false` means
	 * no strategy works here: the caller books its WP-Cron fallback. `true` says only
	 * that the request left; whether it landed is what the caller's watchdog checks.
	 *
	 * Before the first-run setup is accepted ({@see SetupConsent}) it sends nothing, not
	 * even the strategy probes, and answers `false`: the steps that run then (the
	 * activation sweep of a large network, the storage measurements) travel as WP-Cron
	 * events instead.
	 */
	public static function dispatch_ajax( string $action ): bool {
		if ( SetupConsent::pending() ) {
			return false;
		}

		$loopback = self::get();
		if ( null === $loopback ) {
			return false;
		}

		$url   = add_query_arg( array( 'action' => $action ), $loopback['url'] );
		$allow = static function () {
			return true;
		};
		add_filter( 'http_request_host_is_external', $allow );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- intentional fire-and-forget
		wp_remote_get(
			$url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => false,
				'cookies'   => array(),
				'headers'   => array_merge(
					$loopback['headers'],
					self::loopback_header( $url )
				),
			)
		);
		remove_filter( 'http_request_host_is_external', $allow );

		return true;
	}

	/**
	 * Clears the cached strategy so the next scan re-runs detection.
	 * Called on plugin activation to handle environment changes.
	 */
	public static function invalidate(): void {
		NetworkOptions::delete( self::OPTION_KEY );
		NetworkOptions::delete( self::OPTION_KEY_V4 );
	}

	/**
	 * Test seam: clears both per-request verdict memos so a unit test that reseeds
	 * the headers can re-verify without restarting the process. Production never
	 * needs it — each request is a fresh process and neither answer can change
	 * mid-request.
	 */
	public static function reset_cache(): void {
		self::$is_cron_self_request = null;
		self::$is_loopback_request  = null;
	}

	/**
	 * Wires the `cron_request` filter that tags `spawn_cron()`'s self-request.
	 * Unconditional — tagging is harmless where nothing reads the header back
	 * (a proxied domain runs no local WAF/log pipeline).
	 */
	public static function register_hooks(): void {
		add_filter( 'cron_request', array( self::class, 'tag_cron_request' ) );
	}

	/**
	 * Tags `spawn_cron()`'s request args with the cron token, merging into whatever
	 * headers are already set. **Never the raw secret**: core builds this URL from
	 * the public `site_url()` and we cannot rewrite it, so an edge/CDN sees the
	 * header — and the secret is a permanent eight-layer WAF bypass.
	 *
	 * **Nothing here may throw.** It runs inside `spawn_cron()`, so an uncaught
	 * TypeError is a fatal on every cron-spawning request — hence the untyped
	 * parameter and the shape checks (a foreign `cron_request` filter can return
	 * anything; the WP HTTP API accepts `headers` as a raw string). Every bail-out
	 * returns the payload untouched, leaving the hit merely logged.
	 *
	 * @param mixed $cron_request Core passes `{url:string,key:string,args:array}`.
	 * @return mixed The payload, tagged when its shape allows it.
	 */
	public static function tag_cron_request( $cron_request ) {
		if ( ! is_array( $cron_request ) || ! is_array( $cron_request['args'] ?? null ) ) {
			return $cron_request;
		}

		$headers = $cron_request['args']['headers'] ?? array();
		if ( ! is_array( $headers ) ) {
			return $cron_request;
		}

		// is_scalar before the cast: an object key would make (string) itself fatal.
		$key = $cron_request['key'] ?? '';
		if ( ! is_scalar( $key ) || '' === (string) $key ) {
			return $cron_request;
		}

		$cron_request['args']['headers'] = array_merge(
			$headers,
			array( DURABL_CRON_HEADER => self::cron_token( (string) $key, self::secret() ) )
		);

		return $cron_request;
	}

	/**
	 * The per-site key material both token derivations sign with. **Never sent on
	 * the wire** — see {@see self::loopback_header()} and {@see self::cron_token()}.
	 *
	 * Get-or-create, autoloaded. Only minting sides call this (the two token
	 * helpers); verifiers only ever read the option.
	 */
	public static function secret(): string {
		$secret = (string) NetworkOptions::get( DURABL_LOOPBACK_SECRET_OPTION, '' );
		if ( '' !== $secret ) {
			return $secret;
		}

		// `claim()`, not `add()`: two concurrent mints on a network would each get their
		// own secret back, leaving the two sides signing and verifying with different
		// keys. Autoloaded so verifiers read it without a query on every request.
		return (string) NetworkOptions::claim(
			DURABL_LOOPBACK_SECRET_OPTION,
			wp_generate_password( 64, false ),
			true
		)['value'];
	}

	/**
	 * The `X-TM-Loopback` value for one scanner self-request: an HMAC of the current
	 * window, the request method and the request path, **not the secret**. Strategy
	 * `site`/`none` sends these through the public domain, so an edge/CDN sees this
	 * header; the token stops working within ~2 minutes and exempts only the one
	 * method and path it was minted for, instead of granting a bypass for any request.
	 *
	 * The path is the only part of the URL that is signed. The query string is left
	 * out on purpose: an intermediary may re-encode or reorder it, and a mismatch would
	 * make the WAF police the scanner's own request and block the scan. See
	 * {@see self::request_path()} for how both sides reduce a URL to the same string.
	 *
	 * Senders go through {@see self::loopback_header()}, never through this directly.
	 *
	 * @param string $method HTTP method of the request the token is sent with.
	 * @param string $path   Path of the URL the request is sent to.
	 */
	public static function loopback_token( string $method, string $path ): string {
		return self::window_token( self::current_window(), $method, $path, self::secret() );
	}

	/**
	 * The one way a sender builds the loopback header: the token for the exact URL and
	 * method it is about to request. `$url` must be the final URL passed to the HTTP
	 * call (the loopback URL, not the public one), and the call must not follow
	 * redirects: a followed redirect changes the path, so the redirected request is
	 * policed like any other, by design.
	 *
	 * @param string $url    Full URL of the request.
	 * @param string $method HTTP method of the request.
	 * @return array<string, string> Header name => token.
	 */
	public static function loopback_header( string $url, string $method = 'GET' ): array {
		return array(
			DURABL_LOOPBACK_HEADER => self::loopback_token( $method, self::request_path( $url ) ),
		);
	}

	/**
	 * Reduces a request target or a full URL to the string both sides sign: the path
	 * only, as sent (no decoding, no query string, no fragment), `/` when empty. The
	 * sender passes the URL it requests, the receiver passes `REQUEST_URI`, which is
	 * the same path under a subfolder install and under `index.php?rest_route=` shapes
	 * alike because the web server does not rewrite it.
	 */
	private static function request_path( string $target ): string {
		// Plain string work, not `wp_parse_url()`: it must give the same answer on every
		// request the verifier sees, with no WordPress function to depend on this early.
		$path = (string) substr( $target, 0, strcspn( $target, '?#' ) );

		// A full URL (the sender's) or an absolute-form request target: drop scheme and authority.
		if ( 1 === preg_match( '#^[A-Za-z][A-Za-z0-9+.-]*://[^/]*#', $path, $origin ) ) {
			$path = (string) substr( $path, strlen( $origin[0] ) );
		}

		return '' !== $path ? $path : '/';
	}

	/**
	 * Whether the current request is one of the scanner's own self-requests (scan
	 * step, CDN-scan step, ping, exposure probe). The cron spawn is the sibling
	 * {@see self::is_cron_self_request()}.
	 *
	 * The HMAC is the sole trust signal — never a guessable constant, a
	 * header-presence check or an IP gate (strategy `site`/Docker doesn't arrive
	 * from 127.0.0.1). It covers the method and path of this very request, so a token
	 * lifted from one request exempts no other. Read-only on the secret, so probing
	 * this header can never write the option. The previous window is accepted too, so a
	 * token minted just before a boundary still lands. Memoized: all eight layers and
	 * the recorder ask.
	 */
	public static function is_loopback_request(): bool {
		if ( null === self::$is_loopback_request ) {
			self::$is_loopback_request = self::verify_loopback_request();
		}

		return self::$is_loopback_request;
	}

	/**
	 * The uncached body of {@see self::is_loopback_request()}.
	 *
	 * Reads the superglobals directly rather than `Http\Request`, for the reason given
	 * at {@see self::verify_cron_self_request()}.
	 */
	private static function verify_loopback_request(): bool {
		$provided = isset( $_SERVER[ DURABL_LOOPBACK_SERVER_KEY ] )
			? sanitize_text_field( wp_unslash( $_SERVER[ DURABL_LOOPBACK_SERVER_KEY ] ) )
			: '';

		if ( '' === $provided ) {
			return false;
		}

		$secret = (string) NetworkOptions::get( DURABL_LOOPBACK_SECRET_OPTION, '' );

		if ( '' === $secret ) {
			return false;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
			: '';
		$target = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? (string) filter_var( wp_unslash( $_SERVER['REQUEST_URI'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW )
			: '';

		if ( '' === $method ) {
			return false;
		}

		$path   = self::request_path( $target );
		$window = self::current_window();

		return hash_equals( self::window_token( $window, $method, $path, $secret ), $provided )
			|| hash_equals( self::window_token( $window - 1, $method, $path, $secret ), $provided );
	}

	/** The window a timestamp falls in. Local clock on both sides, so no skew. */
	private static function current_window(): int {
		return (int) floor( time() / self::LOOPBACK_TOKEN_WINDOW );
	}

	private static function window_token( int $window, string $method, string $path, string $secret ): string {
		return hash_hmac(
			'sha256',
			self::LOOPBACK_TOKEN_DOMAIN . $window . '|' . strtoupper( $method ) . '|' . $path,
			$secret
		);
	}

	/**
	 * Retires the stored secret so the next mint creates a fresh one. Driven once
	 * per install by {@see \Durabl\Plugin\Lifecycle\Upgrader} — deriving tokens
	 * stops future leaks, but an already-leaked secret dies only with the key. Keep
	 * it one-shot: a scan in flight loses the step signed with the old key.
	 */
	public static function rotate_secret(): void {
		NetworkOptions::delete( DURABL_LOOPBACK_SECRET_OPTION );
	}

	/**
	 * Whether the current request is WordPress's own `spawn_cron()` self-request.
	 * A leaked token buys one cron cycle of unlogged, unpoliced access to
	 * wp-cron.php — a file that serves no content — and nothing else.
	 *
	 * All four conditions are load-bearing: the token header (checked first, so
	 * ordinary traffic pays nothing), `DOING_CRON` (scopes the token to
	 * wp-cron.php), the `doing_wp_cron` stamp matching the live `doing_cron`
	 * transient (binds it to the cycle in flight — ours to check, since core
	 * compares them only after wp-load.php), and the HMAC. Drop any one and an
	 * untagged wp-cron.php hit stops being logged and policed, which is exactly
	 * how an external flood of that file must stay visible.
	 *
	 * Read-only on the secret. Memoized — the transient read is not free.
	 */
	public static function is_cron_self_request(): bool {
		if ( null === self::$is_cron_self_request ) {
			self::$is_cron_self_request = self::verify_cron_self_request();
		}

		return self::$is_cron_self_request;
	}

	/**
	 * The uncached body of {@see self::is_cron_self_request()}.
	 *
	 * Reads the superglobals directly rather than `Http\Request`: this runs from
	 * `WafExemptions` at `plugins_loaded` 0/1, where materialising that singleton
	 * would pull the first `php://input` read ahead of every other plugin.
	 */
	private static function verify_cron_self_request(): bool {
		$provided = isset( $_SERVER[ DURABL_CRON_SERVER_KEY ] )
			? sanitize_text_field( wp_unslash( $_SERVER[ DURABL_CRON_SERVER_KEY ] ) )
			: '';

		if ( '' === $provided || ! Cron::doing_cron() ) {
			return false;
		}

		// Core's own cron stamp, read only to identify the cycle — nothing here acts
		// on it, so there is no nonce to verify.
		$stamp = isset( $_GET['doing_wp_cron'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_text_field( wp_unslash( $_GET['doing_wp_cron'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: '';

		if ( '' === $stamp || ! hash_equals( (string) get_transient( 'doing_cron' ), $stamp ) ) {
			return false;
		}

		$secret = (string) NetworkOptions::get( DURABL_LOOPBACK_SECRET_OPTION, '' );

		return '' !== $secret && hash_equals( self::cron_token( $stamp, $secret ), $provided );
	}

	/**
	 * The cron token: an HMAC of core's cron key under the per-site secret, so the
	 * value on the wire proves knowledge of the secret without carrying it.
	 */
	private static function cron_token( string $key, string $secret ): string {
		return hash_hmac( 'sha256', self::CRON_TOKEN_DOMAIN . $key, $secret );
	}

	private static function cached_value( bool $force_ipv4 = false ): string {
		$override = self::filtered_override( $force_ipv4 );
		if ( null !== $override ) {
			return $override;
		}

		$option_key = $force_ipv4 ? self::OPTION_KEY_V4 : self::OPTION_KEY;
		$cached     = NetworkOptions::get( $option_key, null );
		// Re-detect if not set or if format is from an older version of the plugin.
		if ( null !== $cached && self::is_valid_cached( (string) $cached ) ) {
			return (string) $cached;
		}
		return self::detect_and_cache( $option_key, $force_ipv4 );
	}

	/**
	 * Programmatic escape hatch for environments auto-detection can't cover.
	 * Returns a forced strategy — a base URL (e.g. `http://127.0.0.1:8080`), the
	 * `site` sentinel, or `none` (WP-Cron) — or null when no valid override is set.
	 * A valid override short-circuits detection entirely (no ping sweep, no cache).
	 */
	private static function filtered_override( bool $force_ipv4 ): ?string {
		/**
		 * Filters the loopback strategy, overriding auto-detection.
		 *
		 * @param string|null $strategy   Default null (auto-detect). Return a base URL,
		 *                                 'site', or 'none' to force a strategy.
		 * @param bool        $force_ipv4 Whether IPv4-only was requested.
		 */
		$override = apply_filters( 'durabl_loopback_strategy', null, $force_ipv4 );
		return ( is_string( $override ) && self::is_valid_cached( $override ) ) ? $override : null;
	}

	private static function detect_and_cache( string $option_key, bool $force_ipv4 ): string {
		$result = self::STRATEGY_NONE;
		foreach ( self::candidates( $force_ipv4 ) as $candidate ) {
			if ( self::test( $candidate, $force_ipv4 ) ) {
				$result = $candidate['store'];
				break;
			}
		}

		// Create-only: a concurrent probe may already have stored its verdict, and
		// `claim()` hands back whichever one the network keeps, so both converge on the
		// same strategy. Un-autoloaded — only a scan reads it.
		$existing = NetworkOptions::claim( $option_key, $result, false )['value'];

		if ( null !== $existing && self::is_valid_cached( (string) $existing ) ) {
			return (string) $existing;
		}

		return $result;
	}

	/**
	 * Returns an ordered list of candidates to test — direct-to-webserver first,
	 * the public domain last.  See the class docblock for the rationale.
	 *
	 * @return list<array{url:string,headers:array<string,string>,store:string}>
	 */
	private static function candidates( bool $force_ipv4 = false ): array {
		$admin_url = admin_url( 'admin-ajax.php' );
		$parsed    = self::parse_admin_ajax( $admin_url );
		$scheme    = $parsed['scheme'] ?? 'http';
		$path      = $parsed['path'] ?? '';
		// The public host+port for the Host header, so a direct hit lands on the right vhost.
		$host        = ( $parsed['host'] ?? 'localhost' )
			. ( isset( $parsed['port'] ) ? ':' . $parsed['port'] : '' );
		$public_port = isset( $parsed['port'] ) ? (int) $parsed['port'] : null;
		$ping_path   = $path . '?action=' . DURABL_AJAX_PING;

		$list = array();
		$seen = array();

		// Candidates 1..N: direct to the webserver — bypass any external reverse proxy / edge WAF.
		// The connect target is a loopback / server-local IP; the Host header still carries the
		// public domain so the correct vhost is served.  Each host is probed on its internal http
		// port (reconstructed from the live request) before the site's public scheme, so a host that
		// terminates TLS upstream isn't 301-redirected back out through the very proxy we're avoiding.
		// Without a path in admin_url() there is no address to put behind a direct host: the
		// public URL below is the one candidate left.
		foreach ( '' === $path ? array() : self::direct_hosts( $force_ipv4 ) as $connect_host ) {
			foreach ( self::direct_bases( $connect_host, $scheme, $public_port ) as $base ) {
				if ( isset( $seen[ $base ] ) ) {
					continue;
				}
				$seen[ $base ] = true;
				$list[]        = array(
					'url'     => $base . $ping_path,
					'headers' => array( 'Host' => $host ),
					'store'   => $base,
					'timeout' => self::DIRECT_TEST_TIMEOUT,
				);
			}
		}

		// Last candidate: admin_url() — the full public site URL.  Broadly reachable via hairpin
		// NAT / external DNS, but a full external round-trip, so any edge proxy/WAF in front of the
		// domain can block it.  Tried last, and only accepted if the ping survives it (see test()).
		$list[] = array(
			'url'     => $admin_url . '?action=' . DURABL_AJAX_PING,
			'headers' => array(),
			'store'   => self::STRATEGY_SITE,
			'timeout' => self::TEST_TIMEOUT,
		);

		return $list;
	}

	/**
	 * Base URLs to probe for a single direct connect host, in probe order:
	 *   1. internal http on the webserver's real listen port (SERVER_PORT from the live request),
	 *   2. plain http on the default port (80),
	 *   3. the site's own public scheme+port.
	 * TLS is usually terminated upstream, so the webserver answers plain http on its internal port —
	 * that path is tried before the public scheme.  Ports equal to the scheme default are dropped so
	 * equivalent bases collapse to one probe (a plain-http site yields a single candidate per host).
	 *
	 * @return list<string>
	 */
	private static function direct_bases( string $connect_host, string $public_scheme, ?int $public_port ): array {
		$bases = array();

		$server_port = self::server_port();
		if ( null !== $server_port ) {
			$bases[] = self::base_url( 'http', $connect_host, $server_port );
		}
		$bases[] = self::base_url( 'http', $connect_host, 80 );
		$bases[] = self::base_url( $public_scheme, $connect_host, $public_port );

		return array_values( array_unique( $bases ) );
	}

	/**
	 * Assembles a `scheme://host[:port]` base, dropping the port when it is the scheme
	 * default so equivalent candidates de-duplicate to a single probe.
	 */
	private static function base_url( string $scheme, string $host, ?int $port ): string {
		$default = ( 'https' === $scheme ) ? 443 : 80;
		$suffix  = ( null === $port || $default === $port ) ? '' : ':' . $port;
		return $scheme . '://' . $host . $suffix;
	}

	/**
	 * The webserver's real listen port from the live request (SERVER_PORT), or null when
	 * absent/invalid.  This is the internal port the webserver answers on (e.g. 80), which
	 * differs from the public port when TLS is terminated upstream.
	 */
	private static function server_port(): ?int {
		$raw  = isset( $_SERVER['SERVER_PORT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_PORT'] ) ) : '';
		$port = filter_var(
			$raw,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 65535,
				),
			)
		);
		return false === $port ? null : (int) $port;
	}

	/**
	 * Server-local connect targets for the direct-loopback candidates, in probe order.
	 * IPv6 literals are bracket-wrapped for use in a URL authority.
	 *
	 * SERVER_ADDR: in multi-container Docker (nginx + php-fpm in separate containers) this is
	 * nginx's own IP on the bridge network (set via `fastcgi_param SERVER_ADDR $server_addr`),
	 * reachable directly by PHP-FPM because both containers share the network.
	 *
	 * @return list<string>
	 */
	private static function direct_hosts( bool $force_ipv4 ): array {
		$hosts = array( '127.0.0.1' );
		if ( ! $force_ipv4 ) {
			$hosts[] = '[::1]';
		}

		$raw_server  = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
		$server_addr = filter_var( $raw_server, FILTER_VALIDATE_IP );
		if ( false !== $server_addr && ! in_array( $server_addr, array( '127.0.0.1', '::1' ), true ) ) {
			$is_ipv6 = false !== filter_var( $server_addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
			if ( ! ( $is_ipv6 && $force_ipv4 ) ) {
				$hosts[] = $is_ipv6 ? '[' . $server_addr . ']' : $server_addr;
			}
		}

		return $hosts;
	}

	/**
	 * The parts of admin-ajax.php's URL as `admin_url()` gives it, which follows a
	 * relocated wp-admin (the `admin_url` and `site_url` filters). An empty array when
	 * the URL does not parse; a URL without a path has no `path` key.
	 *
	 * @return array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}
	 */
	private static function parse_admin_ajax( string $admin_url ): array {
		$parsed = wp_parse_url( $admin_url );
		if ( ! is_array( $parsed ) ) {
			return array();
		}
		if ( isset( $parsed['path'] ) && '' === $parsed['path'] ) {
			unset( $parsed['path'] );
		}

		return $parsed;
	}

	/**
	 * Builds the admin-ajax.php URL + Host header from a cached base URL or 'site'.
	 *
	 * @return array{url:string,headers:array<string,string>}
	 */
	private static function build_admin_ajax( string $cached ): array {
		$admin_url = admin_url( 'admin-ajax.php' );
		$parsed    = self::parse_admin_ajax( $admin_url );
		$path      = $parsed['path'] ?? '';

		// A cached direct base needs the path admin_url() names; without one the public URL
		// is the only address WordPress gives for admin-ajax.php.
		if ( self::STRATEGY_SITE === $cached || '' === $path ) {
			return array(
				'url'     => $admin_url,
				'headers' => array(),
			);
		}

		$host = ( $parsed['host'] ?? 'localhost' )
			. ( isset( $parsed['port'] ) ? ':' . $parsed['port'] : '' );

		return array(
			'url'     => rtrim( $cached, '/' ) . $path,
			'headers' => array( 'Host' => $host ),
		);
	}

	/**
	 * Tests whether a loopback candidate returns the expected ping response.
	 *
	 * WordPress normally blocks requests to private/loopback IPs (127.x, 10.x, 172.16-31.x).
	 * We bypass that check here via the http_request_host_is_external filter — the ping
	 * endpoint has its own authentication, so there is no security regression.
	 *
	 * A candidate is accepted only if the ping returns HTTP 200 *and* the `ping:ok` marker.
	 * `redirection => 0` means a 301/302 counts as a miss rather than being silently followed
	 * (e.g. an http probe to an https-only host would otherwise redirect out to the public
	 * domain — routing the "direct" probe through the very proxy it exists to avoid). A 403 /
	 * challenge page from an edge WAF fronting the public domain likewise fails the status check,
	 * so a fronted `site` strategy is rejected here instead of cached and dying mid-scan.
	 *
	 * @param array{url:string,headers:array<string,string>,store:string,timeout?:int} $candidate
	 */
	private static function test( array $candidate, bool $force_ipv4 ): bool {
		$allow = static function () {
			return true;
		};
		add_filter( 'http_request_host_is_external', $allow );
		$force = self::add_ipv4_curl_filter( $force_ipv4 );

		$response = wp_remote_get(
			$candidate['url'],
			array(
				'timeout'     => $candidate['timeout'] ?? self::TEST_TIMEOUT,
				'blocking'    => true,
				'sslverify'   => false,
				'redirection' => 0,
				'headers'     => array_merge(
					$candidate['headers'],
					self::loopback_header( $candidate['url'] )
				),
			)
		);

		self::remove_ipv4_curl_filter( $force );
		remove_filter( 'http_request_host_is_external', $allow );

		if ( is_wp_error( $response ) ) {
			return false;
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		return false !== strpos( wp_remote_retrieve_body( $response ), DURABL_AJAX_PING . ':ok' );
	}

	/**
	 * Forces cURL-backed WP HTTP requests to resolve hostnames to IPv4 only.
	 *
	 * @return (callable(mixed): void)|null The `http_api_curl` callback added, for
	 *                                      {@see self::remove_ipv4_curl_filter()}.
	 */
	public static function add_ipv4_curl_filter( bool $force_ipv4 ): ?callable {
		if ( ! $force_ipv4 || ! defined( 'CURLOPT_IPRESOLVE' ) || ! defined( 'CURL_IPRESOLVE_V4' ) ) {
			return null;
		}

		$filter = static function ( $handle ): void {
			// A resource on PHP 7, a CurlHandle from 8.0; the class is checked before use.
			// phpcs:ignore PHPCompatibility.Classes.NewClasses.curlhandleFound
			if ( is_resource( $handle ) || ( class_exists( \CurlHandle::class ) && $handle instanceof \CurlHandle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WP exposes CURLOPT_IPRESOLVE only through the http_api_curl hook.
				curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 ); // @phpstan-ignore argument.type (a resource on PHP 7, a CurlHandle from 8.0; the analysis reads one version's signature.)
			}
		};
		add_action( 'http_api_curl', $filter );
		return $filter;
	}

	/**
	 * Removes the filter {@see self::add_ipv4_curl_filter()} added.
	 *
	 * @param (callable(mixed): void)|null $filter What add_ipv4_curl_filter() returned.
	 */
	public static function remove_ipv4_curl_filter( ?callable $filter ): void {
		if ( null !== $filter ) {
			remove_action( 'http_api_curl', $filter );
		}
	}

	/**
	 * Validates that a cached option value is in the current expected format.
	 * Guards against stale values from older plugin versions being misinterpreted.
	 */
	private static function is_valid_cached( string $value ): bool {
		if ( in_array( $value, array( self::STRATEGY_SITE, self::STRATEGY_NONE ), true ) ) {
			return true;
		}
		return false !== filter_var( $value, FILTER_VALIDATE_URL );
	}
}
