<?php

namespace Durabl\Plugin\Waf;

use Durabl\Plugin\Access\WebhookSecretState;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Hardening\CspLearning;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Service\DetectProxyService;
use Durabl\Plugin\Service\PerformanceHostVerification;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Waf\AccessRules\AccessRulesFirewall;

defined( 'ABSPATH' ) || exit;

/**
 * Request-level exemptions shared across WAF layers.
 *
 * The Altcha challenge round-trip (GET /altcha/v1/challenge → POST
 * /altcha/v1/verify) must never be re-challenged: the visitor has no valid `__tm_at`
 * cookie yet, so a layer that issues a challenge for these endpoints re-serves the
 * challenge page, making the challenge impossible to solve. Only the layers that can
 * challenge, or whose verdict would strand the visitor, call this; the OWASP engine and
 * the AI crawler block do not, so the request's headers, cookies and body are inspected.
 */
class WafExemptions {

	/**
	 * The two Altcha routes, each with the methods the challenge page's requests
	 * arrive with: the widget GETs the challenge, `assets/js/challenge.js` POSTs JSON to
	 * verify — preceded by a CORS preflight `OPTIONS` whenever the page's origin is
	 * not `home_url()`'s (an `http://` visit to an `https://` home, which no core
	 * redirect fixes), so refusing it leaves the challenge unsolvable. A preflight
	 * carries no form input and WordPress answers it from the route registration
	 * without running the callback. The sets are disjoint, so the method alone
	 * names the route a request may claim.
	 */
	private const ALTCHA_ROUTES = array(
		'/altcha/v1/challenge' => array( 'GET' ),
		'/altcha/v1/verify'    => array( 'POST', 'OPTIONS' ),
	);

	/**
	 * The inbound panel→plugin webhook route. Literal so Waf/ doesn't reach up
	 * into Api/ (same convention as `InstallationMetadataService`); pinned to
	 * `WebhookController::WEBHOOK_ROUTE_PATH` by `WafExemptionsTest`.
	 */
	private const WEBHOOK_ROUTE = '/durabl-webhook/v1/events';

	/** The panel's proxy-detection callback route, literal for the same reason. */
	private const PROXY_DETECTION_ROUTE = '/detect-proxy/v1/callback';

	/** The fields of the JSON object the panel sends to {@see self::PROXY_DETECTION_ROUTE}, both always present. */
	private const PROXY_DETECTION_FIELDS = array( 'nonce', 'ips' );

	/** Most source addresses a proxy-detection callback may list. */
	private const PROXY_DETECTION_MAX_IPS = 32;

	/** The panel's performance host proof callback route, taken from the service that hands the panel its URL. */
	private const PERFORMANCE_PROOF_ROUTE = '/' . PerformanceHostVerification::PROOF_NAMESPACE . PerformanceHostVerification::PROOF_ROUTE;

	/** Memoized admin-bypass verdict for the current request (null until first computed).
	 *
	 * @var bool|null */
	private static $is_admin;

	/** Memoized first-party admin verdict for the current request (null until first computed).
	 *
	 * @var bool|null */
	private static $is_first_party_admin;

	/** Memoized signed-in user id (0 for none; null until first computed).
	 *
	 * @var int|null */
	private static $signed_in_user;

	/** Memoized authenticated-webhook verdict for the current request.
	 *
	 * @var bool|null */
	private static $is_webhook;

	/** Memoized proxy-detection callback verdict for the current request.
	 *
	 * @var bool|null */
	private static $is_proxy_detection;

	/** Memoized performance host proof callback verdict for the current request.
	 *
	 * @var bool|null */
	private static $is_performance_host_proof;

	/** Memoized access-rules allowlist verdict for the current request.
	 *
	 * @var bool|null */
	private static $is_allowlisted;

	/** The allow rule behind {@see self::$is_allowlisted}, memoized with it.
	 *
	 * @var \stdClass|null */
	private static $allowlist_rule;

	/**
	 * Whether this is one of this server's own self-requests — a scan step, a
	 * check's HTTP probe, or WordPress spawning wp-cron.php.
	 *
	 * They are unauthenticated and cookie-less, so they get no admin bypass and
	 * would flow through the whole pipeline as an anonymous client on the server's
	 * own IP. Left unexempt, their volume trips RateLimit, which auto-blocks that
	 * IP and then AccessRules blocks every later one — the scan self-DoSes, and the
	 * same failure leaves cron dead. Every block/challenge layer calls this.
	 *
	 * Trust comes from the two `LoopbackDetector` predicates and nothing else —
	 * shared verbatim with {@see \Durabl\Plugin\RequestLog\RequestRecorder},
	 * so the two can never disagree on what is ours. This short-circuits every
	 * layer, so a forgeable signal here is a full WAF bypass.
	 *
	 * **WAF exemptions only.** An endpoint authorizing a *scanner* self-request
	 * gates on the narrow {@see LoopbackDetector::is_loopback_request()}, not on
	 * "ours by either signal" — see {@see \Durabl\Plugin\Plugin::handle_ajax_cdn_scan_step}.
	 */
	public static function is_self_request(): bool {
		return LoopbackDetector::is_loopback_request() || LoopbackDetector::is_cron_self_request();
	}

	/**
	 * Whether the request carries a logged-in administrator's session (manage_options).
	 *
	 * The layers that judge who sends a request — Under Attack Mode, the missing-header
	 * check, the IP blacklist, access rules, rate limits, custom rules and the AI
	 * crawler block — skip such a request so the WAF never locks out a site owner. They
	 * need nothing more: a request a third-party page makes the administrator's browser
	 * send still carries the administrator's address, user agent and headers, so
	 * exempting it gives the third party nothing those layers would have taken away.
	 * Content inspection is different, see {@see self::is_first_party_admin_request()}.
	 *
	 * Checked via wp_validate_auth_cookie() + user_can(), not current_user_can():
	 * the WP user/roles API is not loaded yet at the plugins_loaded priority the
	 * firewalls hook. The verdict cannot change within a request, so it is computed
	 * once and memoized — a single wp_validate_auth_cookie() call serves all layers.
	 */
	public static function is_admin_request(): bool {
		if ( null === self::$is_admin ) {
			$user_id        = self::signed_in_user();
			self::$is_admin = 0 !== $user_id && user_can( $user_id, 'manage_options' );
		}

		return self::$is_admin;
	}

	/**
	 * Whether the request is an administrator's own: an administrator's session
	 * ({@see self::is_admin_request()}) **and** browser evidence that a page of this
	 * site built the request. Only this lifts the OWASP inspection.
	 *
	 * A session alone is not enough there. The browser attaches the `logged_in` cookie
	 * (SameSite=Lax) to a link followed from another site and to a GET a third-party page
	 * embeds, so a reflected XSS or SQL injection placed in such a link reached WordPress
	 * uninspected as soon as an administrator opened it — CRS has no such exemption, and
	 * the edge inspects administrators like everyone else. What the administrator's own
	 * work sends — a form posted from wp-admin, the block editor's REST calls, admin-ajax
	 * — keeps the exemption, so rich content never meets the rules; every other request is
	 * scored as an anonymous one would be, with the WordPress rule exclusions.
	 *
	 * The request is the administrator's own when all of these hold:
	 *
	 * - **This site's page sent it** ({@see self::sent_by_own_page()}): `Sec-Fetch-Site`
	 *   says `same-origin` (or `none`, which only the browser itself produces), or — where
	 *   that header is absent or `same-site` — the `Origin` header, else the `Referer`, names
	 *   one of the site's own hosts. No page can forge any of them; a request carrying none
	 *   is not exempt.
	 * - **A script or a form built it** ({@see self::built_by_script_or_form()}): any method
	 *   but GET/HEAD, or a GET/HEAD that `Sec-Fetch-Mode` reports as `cors`/`same-origin`
	 *   (fetch, XHR) or that carries `X-Requested-With`/`X-WP-Nonce`, which only a script
	 *   can set. A navigation or an embedded GET (an image, a script tag) is not exempt:
	 *   its URL can come from any link on the site, a comment or a contributor's post
	 *   included, and it carries nothing an administrator alone sends.
	 * - **A REST request carries its nonce** (`X-WP-Nonce` or `_wpnonce`): without one,
	 *   WordPress runs a cookie-authenticated REST request as an anonymous visitor
	 *   (`rest_cookie_check_errors()`), so it is not the administrator's; a nonce present
	 *   but invalid is refused by WordPress with a 403 before any route runs.
	 *
	 * A client other than a browser can send all of this, but such a client already
	 * holds the administrator's cookie. Memoized like the session verdict.
	 */
	public static function is_first_party_admin_request( Request $request ): bool {
		if ( null === self::$is_first_party_admin ) {
			self::$is_first_party_admin = self::is_admin_request() && self::is_first_party_request( $request );
		}

		return self::$is_first_party_admin;
	}

	/**
	 * The request half of {@see self::is_first_party_admin_request()}, whoever is signed in:
	 * a page of this site sent it, a script or a form built it, and a REST request carries its
	 * nonce. The WordPress rule exclusions ask it too, so a link followed from another site
	 * does not switch rules off for the signed-in editor who follows it.
	 */
	public static function is_first_party_request( Request $request ): bool {
		return self::sent_by_own_page( $request )
			&& self::built_by_script_or_form( $request )
			&& ( ! self::is_rest_request( $request ) || self::carries_rest_nonce( $request ) );
	}

	/**
	 * Whether the browser reports that a page of this site initiated the request.
	 *
	 * `Sec-Fetch-Site` is the browser's own verdict over the whole redirect chain, so it
	 * decides wherever it is sent: `same-origin` and `none` (typed, bookmarked) pass,
	 * `cross-site` does not. `same-site` passes only when the initiator is one of the
	 * site's own hosts — a site whose `home` and `siteurl` differ by a subdomain sends
	 * that between the two, and so does a sibling subsite of a subdomain network, which
	 * is not this site. Browsers send the header only to secure origins, so on plain
	 * HTTP the initiator alone decides.
	 */
	private static function sent_by_own_page( Request $request ): bool {
		$site = strtolower( trim( $request->get_header( 'Sec-Fetch-Site' ) ) );

		if ( 'same-origin' === $site || 'none' === $site ) {
			return true;
		}

		if ( '' !== $site && 'same-site' !== $site ) {
			return false;
		}

		return self::initiator_is_own_host( $request );
	}

	/**
	 * Whether the request's initiator is one of the site's own hosts: the `Origin`
	 * header when present (`null`, an opaque origin, is no host), otherwise the
	 * `Referer`. Neither is consulted past the other: an `Origin` naming another site
	 * is not overruled by a `Referer`.
	 */
	private static function initiator_is_own_host( Request $request ): bool {
		$origin    = trim( $request->get_header( 'Origin' ) );
		$initiator = '' !== $origin ? $origin : trim( $request->get_referer() );

		if ( '' === $initiator ) {
			return false;
		}

		return self::names_own_host( $request, $initiator );
	}

	/**
	 * Whether `$url` names one of the hosts this site's own pages are served from
	 * ({@see self::own_hosts()}). Shared with the OWASP rule exclusions, which hold a
	 * referer field to the same hosts.
	 */
	public static function names_own_host( Request $request, string $url ): bool {
		$host = self::url_host( $url );

		return '' !== $host && in_array( $host, self::own_hosts( $request ), true );
	}

	/**
	 * The hosts this site's own pages are served from: `home`, `siteurl` and the host
	 * the request was sent to. The last is the browser's own target, so an initiator on
	 * it is the same origin by definition, which covers a domain alias or a mapped
	 * subsite domain the options do not name. Ports and schemes are not compared.
	 *
	 * @return string[]
	 */
	private static function own_hosts( Request $request ): array {
		$hosts = array(
			self::url_host( home_url() ),
			self::url_host( site_url() ),
			self::url_host( 'http://' . $request->get_host() ),
		);

		return array_values(
			array_filter(
				array_unique( $hosts ),
				static function ( string $host ): bool {
					return '' !== $host;
				}
			)
		);
	}

	/** Lower-cased host of `$url` without a trailing dot, or '' when it has none. */
	private static function url_host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? rtrim( strtolower( $host ), '.' ) : '';
	}

	/**
	 * Whether a script or a form built the request, rather than a navigation or an
	 * embedded resource whose URL any link on the site may have supplied.
	 */
	private static function built_by_script_or_form( Request $request ): bool {
		if ( ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return true;
		}

		$mode = strtolower( trim( $request->get_header( 'Sec-Fetch-Mode' ) ) );
		if ( '' !== $mode ) {
			return 'cors' === $mode || 'same-origin' === $mode;
		}

		return '' !== $request->get_x_requested_with() || '' !== trim( $request->get_header( 'X-WP-Nonce' ) );
	}

	/**
	 * Whether WordPress serves the request through the REST API ({@see self::rest_route()}),
	 * a sent `rest_route` it refuses included.
	 */
	private static function is_rest_request( Request $request ): bool {
		return null !== self::rest_route( $request );
	}

	/**
	 * Whether the request carries a REST nonce where `rest_cookie_check_errors()` reads
	 * one: the `X-WP-Nonce` header or `_wpnonce` in the query or the form body.
	 */
	private static function carries_rest_nonce( Request $request ): bool {
		if ( '' !== trim( $request->get_header( 'X-WP-Nonce' ) ) ) {
			return true;
		}

		foreach ( array( $request->get_body_arg( '_wpnonce' ), $request->get_query_arg( '_wpnonce' ) ) as $nonce ) {
			if ( is_string( $nonce ) && '' !== $nonce ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The user a valid `logged_in` auth cookie identifies, or 0.
	 *
	 * `wp_validate_auth_cookie()` checks the cookie's HMAC, its expiry and its session
	 * token, so a forged, expired or revoked cookie — or a cookie name with no valid value
	 * behind it — is 0. Memoized: one validation serves every layer and every rule
	 * exclusion of the request.
	 */
	public static function signed_in_user(): int {
		if ( null === self::$signed_in_user ) {
			$user_id              = wp_validate_auth_cookie( '', 'logged_in' );
			self::$signed_in_user = false === $user_id ? 0 : (int) $user_id;
		}

		return self::$signed_in_user;
	}

	/**
	 * Whether an `allow` access rule covers this request — the operator's own
	 * allowlist (an IP, a CIDR or a country on Access Rules).
	 *
	 * An allowlist entry means "this client is trusted", so it must bypass
	 * **every** block/challenge layer, not just the two that happened to read it.
	 * Historically only `RateLimitFirewall` called
	 * {@see AccessRulesFirewall::is_allowed()} and `AccessRulesFirewall` applied
	 * its own allow rules to its own block/challenge rows — so a whitelisted IP
	 * was still challenged by Under Attack Mode, scored by OWASP, promoted to a
	 * block row by the IP blacklist, blocked by a custom rule and refused as an
	 * AI crawler. That is the bug this predicate closes: it is the single source
	 * of truth, and every layer early-returns on it.
	 *
	 * Only relevant when the pipeline runs locally — a proxied domain registers
	 * no firewalls at all and the edge applies the same rules upstream.
	 *
	 * Costs one object-cached rule read (300s TTL, shared with
	 * `AccessRulesFirewall`), and the verdict is memoized so the eight layers
	 * evaluate the rule set once per request.
	 */
	public static function is_allowlisted( Request $request ): bool {
		if ( null === self::$is_allowlisted ) {
			self::$allowlist_rule = AccessRulesFirewall::allow_rule( $request );
			self::$is_allowlisted = null !== self::$allowlist_rule;
		}

		return self::$is_allowlisted;
	}

	/**
	 * The `allow` access rule that exempts this request, or `null` — the rule
	 * {@see self::is_allowlisted()} answered from, out of the same evaluation.
	 *
	 * @return \stdClass|null The stored rule row.
	 */
	public static function allowlist_rule( Request $request ) {
		return self::is_allowlisted( $request ) ? self::$allowlist_rule : null;
	}

	/**
	 * Whether this is the challenge page's own Altcha request: the route WordPress
	 * will dispatch ({@see self::targets_rest_route()}), the method that route is
	 * called with, the URL the page requests it at ({@see self::addresses_rest_url()})
	 * and no form input.
	 *
	 * The route alone is not enough. The exemption lifts AccessRules, OWASP and the
	 * challenge for the whole request, while `rest_api_loaded()` dispatches only
	 * from `wp()` — after `init` and `wp_loaded`, where every plugin's handlers have
	 * already read `$_GET`/`$_POST` and routed on the request path. So a login form
	 * posted from a blocked IP to `/?rest_route=/altcha/v1/verify`, an injection in
	 * any query argument beside an Altcha route, or a body sent to another handler's
	 * path with `?rest_route=/altcha/v1/verify` appended would reach those handlers
	 * unpoliced. The widget sends none of that: no form or multipart body, no query
	 * argument but `rest_route`, and only the path its URL was built with —
	 * `<home path>/index.php` under plain permalinks, `/wp-json/…` otherwise.
	 */
	public static function is_challenge_endpoint( Request $request ): bool {
		if ( $request->has_form_input() ) {
			return false;
		}

		foreach ( self::ALTCHA_ROUTES as $route => $methods ) {
			if ( in_array( $request->get_method(), $methods, true ) ) {
				return self::addresses_rest_url( $request, $route )
					&& self::targets_rest_route( $request, array( $route ) );
			}
		}

		return false;
	}

	/**
	 * Whether this is a CSP learning collector's report as `assets/js/csp-learning.js`
	 * sends it: a `POST` of an `application/json` body with no form input, for the route
	 * WordPress will dispatch ({@see self::targets_rest_route()}), at the query-form URL
	 * ({@see self::rest_query_url()}) or at the route's REST URL ({@see self::rest_url()},
	 * the collector's address), with no query argument but `rest_route`. The query form
	 * matches under every permalink structure: a page cached before a switch to pretty
	 * permalinks still posts to it. Not an exemption: it only scopes the OWASP
	 * rule exclusion for the report's `rest_route`
	 * (`OWASP\Exclusions\CspLearningReportExclusion`); every layer still runs.
	 */
	public static function is_csp_learning_report( Request $request ): bool {
		return 'POST' === $request->get_method()
			&& ! $request->has_form_input()
			&& 'application/json' === strtolower( $request->get_mime_type() )
			&& self::targets_rest_route( $request, array( CspLearning::REPORT_PATH ) )
			&& ( self::addresses_url( $request, self::rest_query_url( CspLearning::REPORT_PATH ) )
				|| self::addresses_rest_url( $request, CspLearning::REPORT_PATH ) );
	}

	/**
	 * Whether the request is addressed at exactly {@see self::rest_url()} for
	 * `$route`: the same path after `untrailingslashit()`, and no query argument
	 * but `rest_route`.
	 *
	 * The request-shape half shared by both route-scoped exemptions. Neither
	 * credential covers the URL — an Altcha request carries none, the webhook HMAC
	 * signs the timestamp and body — and both exemptions lift the layers for the
	 * whole request, while `init`/`wp_loaded` handlers read `$_GET` and route on the
	 * path before REST dispatches. So a foreign path, or any query argument beside
	 * the route, would carry the exemption to code that is not the endpoint.
	 *
	 * The argument names are the client's, read from the request line
	 * ({@see Request::get_uri_query_arg_names()}), not from `$_GET`, which also holds
	 * what a server rewrite adds: nginx's legacy `/index.php?q=$uri&$args` sets `q`
	 * on every pretty-permalink request, and reading it made no Altcha request and
	 * no webhook delivery exempt on such hosts. What a rewrite adds is derived from
	 * the path, which is pinned here. A name passes only when it is literally
	 * `rest_route`: every other spelling PHP files under that key (`rest.route`,
	 * `rest%5Froute`, ` rest_route`, `rest_route[]`) and every name PHP would file
	 * elsewhere counts as a foreign argument, so a mismatch between this parse and
	 * PHP's can only refuse the exemption, never extend it.
	 */
	private static function addresses_rest_url( Request $request, string $route ): bool {
		return array() === array_diff( $request->get_uri_query_arg_names(), array( 'rest_route' ) )
			&& self::rest_path( $route ) === untrailingslashit( $request->get_uri_path() );
	}

	/**
	 * The REST URL WordPress serves `$route` at for the current blog — the one
	 * place both the challenge page (the URLs the Altcha widget requests) and this
	 * class (the paths it exempts) take it from, so the two cannot drift. It is
	 * also the shape of the webhook URL the panel is given (`get_rest_url()` in
	 * `InstallationMetadataService::webhook_url()`), which the webhook exemption
	 * compares against.
	 *
	 * Not `get_rest_url()`: the firewalls run on `plugins_loaded`, before WordPress
	 * instantiates `$wp_rewrite`, which that function dereferences — a fatal on any
	 * site with permalinks. The shape is derived from the same inputs instead:
	 * `home_url()` (subdirectory installs, subfolder subsites) and the permalink
	 * structure, with the index-permalink test of `WP_Rewrite::using_index_permalinks()`.
	 * Plain permalinks mirror core's branch byte for byte: `index.php` appended to
	 * the home URL (core's workaround for nginx refusing non-HTTP/1.0 methods on the
	 * `/` → `/index.php` redirect) and the route added as `rest_route`.
	 *
	 * @param string $route REST route with leading slash, e.g. '/altcha/v1/verify'.
	 */
	public static function rest_url( string $route ): string {
		$structure = (string) get_option( 'permalink_structure' );

		if ( '' === $structure ) {
			return self::rest_query_url( $route );
		}

		$index = 1 === preg_match( '#^/*index\.php#', $structure ) ? 'index.php/' : '';

		return home_url( '/' . $index . rest_get_url_prefix() . $route );
	}

	/**
	 * The query form of the REST URL of `$route` for the current blog:
	 * `<home>/index.php?rest_route=<route>`, the URL core's `get_rest_url()` builds under
	 * plain permalinks. WordPress dispatches it under every permalink structure and REST
	 * prefix (`rest_route` is a public query variable), so it is also the form of the
	 * performance host proof callback wherever the path form would not be accepted
	 * ({@see PerformanceHostVerification::callback_url()}).
	 *
	 * @param string $route REST route with leading slash, e.g. '/altcha/v1/verify'.
	 */
	public static function rest_query_url( string $route ): string {
		$url = trailingslashit( home_url() );
		if ( ! Str::ends_with( $url, 'index.php' ) ) {
			$url .= 'index.php';
		}

		return add_query_arg( 'rest_route', $route, $url );
	}

	/** Path of {@see self::rest_url()} for `$route`, normalised by `untrailingslashit()`. */
	private static function rest_path( string $route ): string {
		return untrailingslashit( (string) wp_parse_url( self::rest_url( $route ), PHP_URL_PATH ) );
	}

	/**
	 * Whether this is an authenticated panel→plugin webhook delivery
	 * ({@see \Durabl\Plugin\Service\WebhookService}) — the panel pushing a
	 * state change, not visitor traffic. Exempt from every layer: unexempt, Under
	 * Attack Mode's 403 (or a bot-UA rule, or RateLimit's persistent auto-block on
	 * the panel's IP) makes the panel **discard** the event permanently.
	 *
	 * **Trust signal is the HMAC signature, never the path.** A path-only
	 * exemption — all the Altcha routes above can have, since an unsolved
	 * challenge carries no credential — would hand an eight-layer bypass to anyone
	 * who knows the URL. {@see WebhookSecretState::verify()} is the same
	 * implementation the receiver uses, so the two can't drift; an unsigned or
	 * wrongly-signed request to this path stays fully policed.
	 *
	 * The signature covers the timestamp and body, not the URL, so the URL is held
	 * to the delivery's own shape: the route is the one WordPress will actually
	 * dispatch ({@see self::targets_rest_route()}), and the request is addressed at
	 * exactly the URL the panel was given ({@see self::addresses_rest_url()}). A
	 * captured delivery replayed inside the replay window with a foreign
	 * `rest_route`, on a foreign path with `?rest_route=…` appended, or with extra
	 * query arguments for another plugin's `init` handler to read is not exempt.
	 *
	 * Free on normal traffic: method, URL and route tests first, verdict memoized so
	 * the eight layers share one option read and one HMAC.
	 */
	public static function is_webhook_request( Request $request ): bool {
		if ( null === self::$is_webhook ) {
			self::$is_webhook = 'POST' === $request->get_method()
				&& self::addresses_rest_url( $request, self::WEBHOOK_ROUTE )
				&& self::targets_rest_route( $request, array( self::WEBHOOK_ROUTE ) )
				&& WebhookSecretState::verify(
					$request->get_raw_body(),
					$request->get_header( WebhookSecretState::HEADER_TIMESTAMP ),
					$request->get_header( WebhookSecretState::HEADER_SIGNATURE )
				);
		}

		return self::$is_webhook;
	}

	/**
	 * Whether this is the panel's answer to a proxy detection this site started
	 * (`POST detect-proxy/v1/callback`), exempt from every layer like the webhook. The
	 * panel calls back while the request that started the round-trip waits for it, so a
	 * layer refusing it — OWASP in Block mode scoring its body, a rate limit, a rule
	 * covering the panel's address — fails the detection that tells the WAF which
	 * address is the visitor's.
	 *
	 * **Trust signal is the round-trip's one-time nonce, never the path**: the body must
	 * carry the nonce stored for the detection in flight, checked by the callback's own
	 * {@see DetectProxyService::callback_nonce_valid()}. Outside a detection nothing is
	 * stored, an expired nonce is refused, and nothing is exempt. The nonce covers neither
	 * the URL nor the rest of the request, so both are held to the callback's own shape: the
	 * URL as the webhook's is, and the body to the panel's JSON object
	 * ({@see self::callback_nonce()}) with no form input or upload beside it — `init` and
	 * `wp_loaded` handlers read `$_POST` and `$_FILES` before REST dispatches.
	 */
	public static function is_proxy_detection_callback( Request $request ): bool {
		if ( null === self::$is_proxy_detection ) {
			self::$is_proxy_detection = 'POST' === $request->get_method()
				&& ! $request->has_form_input()
				&& self::names_route( $request, self::PROXY_DETECTION_ROUTE )
				&& self::addresses_rest_url( $request, self::PROXY_DETECTION_ROUTE )
				&& self::targets_rest_route( $request, array( self::PROXY_DETECTION_ROUTE ) )
				&& DetectProxyService::callback_nonce_valid( self::callback_nonce( $request ) );
		}

		return self::$is_proxy_detection;
	}

	/**
	 * Whether this is the panel's callback for a performance host verification this
	 * blog has in flight (`POST performance-verify/v1/proof`). Exempt from the layers
	 * that judge the client — Under Attack Mode, the missing-header check, the IP
	 * blacklist, access rules, rate limits, custom rules and the AI crawler block — as
	 * the proxy-detection callback is: the panel calls back while this blog's request
	 * to `POST /performance-scan/hosts` waits, from the panel's own address and with a
	 * generic HTTP agent, so a layer refusing it fails the verification, and with it
	 * every benchmark run, tracked URL add and background renewal. The OWASP content
	 * inspection is not lifted: it judges the request, and the panel's body (a nonce of
	 * hex digits) gives it nothing to match.
	 *
	 * **Trust signal is the verification in flight, never the path**: the per-blog marker
	 * {@see PerformanceHostVerification::verification_in_flight()} reads, which only this
	 * blog's own verification writes, immediately before it calls the panel, and clears
	 * when that call ends. The proof route answers 404 without it. The panel's nonce is
	 * its own and unknown here, so the marker does not cover the request at all, and
	 * the request is held to the callback's exact shape: a POST with no form input and
	 * no files; the route WordPress will dispatch ({@see self::targets_rest_route()}); a
	 * Content-Type of `application/json`; a body read whole that is a JSON object with
	 * exactly the key `nonce`, a string of 64 lower-case hex characters
	 * ({@see PerformanceHostVerification::NONCE_PATTERN}); and the URL the verification in
	 * flight sent the panel, which its marker records
	 * ({@see PerformanceHostVerification::callback_in_flight()}, compared by
	 * {@see self::addresses_url()}).
	 *
	 * The supported URLs are the forms {@see PerformanceHostVerification::callback_url()}
	 * sends, and only the one it sent for the verification in flight:
	 *
	 * - path form `<home>/wp-json/<route>` (pretty permalinks) or
	 *   `<home>/index.php/wp-json/<route>` (index permalinks): exempt at that path with
	 *   no query argument;
	 * - query form `<home>/index.php?rest_route=<route>` (plain permalinks, another REST
	 *   prefix, a `rest_url` filter): exempt at `<home>/index.php` with `rest_route` as
	 *   its only query argument.
	 *
	 * `<home>` is the path of this blog's `home_url()`; a trailing slash is ignored. So
	 * the query form at another path, the path form while the query form was sent and
	 * the reverse, and any other query argument are not exempt. The URL is not decided
	 * here because `rest_url()` and its filters cannot run at `plugins_loaded`. The
	 * marker is read last, so ordinary traffic reads no option for this exemption.
	 */
	public static function is_performance_host_proof( Request $request ): bool {
		if ( null === self::$is_performance_host_proof ) {
			self::$is_performance_host_proof = 'POST' === $request->get_method()
				&& ! $request->has_form_input()
				&& self::names_route( $request, self::PERFORMANCE_PROOF_ROUTE )
				&& self::targets_rest_route( $request, array( self::PERFORMANCE_PROOF_ROUTE ) )
				&& self::is_proof_body( $request )
				&& self::addresses_url( $request, PerformanceHostVerification::callback_in_flight() );
		}

		return self::$is_performance_host_proof;
	}

	/**
	 * Whether the request is addressed at exactly `$url`: the same path after
	 * `untrailingslashit()`, and the same query argument names in the same order, read
	 * from the request line as {@see self::addresses_rest_url()} reads them. False for a
	 * null `$url`. The values are not compared; the caller pins the route
	 * ({@see self::targets_rest_route()}).
	 */
	private static function addresses_url( Request $request, ?string $url ): bool {
		if ( null === $url ) {
			return false;
		}

		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$names = array();
		foreach ( explode( '&', $query ) as $segment ) {
			if ( '' !== $segment ) {
				$names[] = explode( '=', $segment, 2 )[0];
			}
		}

		return $names === $request->get_uri_query_arg_names()
			&& untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) ) === untrailingslashit( $request->get_uri_path() );
	}

	/**
	 * Whether the body is the one the panel sends to the proof route: the
	 * `application/json` media type, a body read whole ({@see Request::has_whole_body()})
	 * and a JSON object holding exactly `nonce`, a string matching
	 * {@see PerformanceHostVerification::NONCE_PATTERN}.
	 */
	private static function is_proof_body( Request $request ): bool {
		if ( 'application/json' !== strtolower( $request->get_mime_type() ) || ! $request->has_whole_body() ) {
			return false;
		}

		$decoded = json_decode( $request->get_raw_body() );
		if ( ! $decoded instanceof \stdClass ) {
			return false;
		}

		$fields = get_object_vars( $decoded );

		return array( 'nonce' ) === array_map( 'strval', array_keys( $fields ) )
			&& is_string( $fields['nonce'] )
			&& 1 === preg_match( PerformanceHostVerification::NONCE_PATTERN, $fields['nonce'] );
	}

	/**
	 * Whether `$route` appears in the path or the `rest_route` query argument at all — a
	 * test on the request alone, so ordinary traffic never builds a REST URL or reads an
	 * option for this exemption.
	 */
	private static function names_route( Request $request, string $route ): bool {
		foreach ( array( $request->get_uri_path(), $request->get_query_arg( 'rest_route' ) ) as $value ) {
			if ( is_string( $value ) && false !== strpos( $value, $route ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The `nonce` of a body shaped as the panel sends it, `''` for any other body: the
	 * `application/json` media type the panel sends, a body read whole
	 * ({@see Request::has_whole_body()}), and a JSON object holding exactly
	 * {@see self::PROXY_DETECTION_FIELDS}, `nonce` a string and `ips` null (the panel has
	 * no source address configured) or a list of at most
	 * {@see self::PROXY_DETECTION_MAX_IPS} IP addresses.
	 */
	private static function callback_nonce( Request $request ): string {
		if ( 'application/json' !== strtolower( $request->get_mime_type() ) || ! $request->has_whole_body() ) {
			return '';
		}

		$decoded = json_decode( $request->get_raw_body() );
		if ( ! $decoded instanceof \stdClass ) {
			return '';
		}

		$fields = get_object_vars( $decoded );
		$names  = array_map( 'strval', array_keys( $fields ) );
		sort( $names );
		$expected = self::PROXY_DETECTION_FIELDS;
		sort( $expected );
		if ( $names !== $expected || ! is_string( $fields['nonce'] ) || ! self::is_ip_list( $fields['ips'] ) ) {
			return '';
		}

		return $fields['nonce'];
	}

	/**
	 * Whether `$ips` is the callback's `ips`: null, or a list of at most
	 * {@see self::PROXY_DETECTION_MAX_IPS} IP addresses as strings. The body is decoded
	 * with objects kept as objects, so an array here is a JSON list.
	 *
	 * @param mixed $ips
	 */
	private static function is_ip_list( $ips ): bool {
		if ( null === $ips ) {
			return true;
		}
		if ( ! is_array( $ips ) || count( $ips ) > self::PROXY_DETECTION_MAX_IPS ) {
			return false;
		}

		foreach ( $ips as $ip ) {
			if ( ! is_string( $ip ) || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether WordPress will dispatch this request to one of `$routes` — decided the
	 * way WordPress decides it, never by trusting whichever representation of a
	 * route happens to look right. Path, query and body are all attacker-controlled,
	 * so every case this cannot settle answers false and the request stays policed.
	 *
	 * - REST is served only by the front controller ({@see self::is_front_controller()});
	 *   `rest_route` on `wp-login.php`, `xmlrpc.php`, `admin-ajax.php` or any other
	 *   script never reaches `rest_api_loaded()`.
	 * - The route comes from the form body, else the query, else the rewritten path
	 *   (`WP::parse_request()`). Presence decides, not the value: an empty
	 *   `rest_route` shadows the path and turns REST off; a body and query that
	 *   disagree are a 400; a non-string is a 400.
	 * - The path form exists only under pretty permalinks, and is compared with the
	 *   path of {@see self::rest_url()} — the URL the challenge page itself requests.
	 *
	 * Exact match after `untrailingslashit()`, as `rest_api_loaded()` normalises it —
	 * a trailing segment must not slip past a firewall.
	 *
	 * @param string[] $routes Routes without the REST prefix, e.g. `/altcha/v1/verify`.
	 */
	private static function targets_rest_route( Request $request, array $routes ): bool {
		$route = self::rest_route( $request );

		return null !== $route && '' !== $route && in_array( $route, $routes, true );
	}

	/**
	 * The REST route WordPress dispatches for this request, decided by the rules of
	 * {@see self::targets_rest_route()}: the front controller only; the form body's
	 * `rest_route`, else the query's, else the path under this site's REST prefix while
	 * pretty permalinks are on ({@see self::rest_path()}, so a subdirectory home and index
	 * permalinks count); normalised as `rest_api_loaded()` normalises it (no trailing
	 * slash, `/` for the index). The one place the WAF reads the REST route, so the
	 * exemptions, the REST nonce gate and the OWASP rule exclusions cannot disagree on it.
	 *
	 * Null when the request reaches no REST route. `''` when it sends a `rest_route`
	 * WordPress does not dispatch — empty, not a string, or a body and query that disagree
	 * (WordPress answers 400) — so no route matches it, while it still counts as a REST
	 * request for the nonce gate.
	 */
	public static function rest_route( Request $request ): ?string {
		if ( ! self::is_front_controller() ) {
			return null;
		}

		$body  = $request->get_body_arg( 'rest_route' );
		$query = $request->get_query_arg( 'rest_route' );

		if ( null !== $body || null !== $query ) {
			if ( null !== $body && null !== $query && $body !== $query ) {
				return '';
			}

			$route = $body ?? $query;

			return is_string( $route ) && '' !== $route ? self::normalise_rest_route( $route ) : '';
		}

		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return null;
		}

		$prefix = self::rest_path( '' );
		$path   = untrailingslashit( $request->get_uri_path() );

		if ( $prefix !== $path && 0 !== strpos( $path, $prefix . '/' ) ) {
			return null;
		}

		return self::normalise_rest_route( (string) substr( $path, strlen( $prefix ) ) );
	}

	/** A route as `rest_api_loaded()` dispatches it: no trailing slash, `/` for the index. */
	private static function normalise_rest_route( string $route ): string {
		$route = untrailingslashit( $route );

		return '' === $route ? '/' : $route;
	}

	/**
	 * Whether this request runs through the public front controller — the request
	 * `wp()` serves, and so the only one in which `rest_api_loaded()` dispatches.
	 *
	 * Identified by `$wp_did_header`, which `wp-blog-header.php` sets before it loads
	 * WordPress and then calls `wp()`. `wp-login.php`, `xmlrpc.php`, `admin-ajax.php`,
	 * `admin-post.php`, `wp-comments-post.php` and any plugin script bootstrapping
	 * `wp-load.php` never set it, and a client cannot: it is a PHP global, not
	 * request input. Not `SCRIPT_NAME`, which differs from the home path on real
	 * topologies where `wp()` does dispatch REST — WordPress in `/wp/` with the home
	 * at the root via the documented root `.htaccess` rewrite (`/wp/index.php`), or
	 * PHP run as CGI (the interpreter's path). The admin guard stays as a backstop
	 * for a header-loading script inside `wp-admin/`.
	 */
	public static function is_front_controller(): bool {
		return ! is_admin() && ! empty( $GLOBALS['wp_did_header'] );
	}
}
