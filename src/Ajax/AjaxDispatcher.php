<?php

namespace Durabl\Plugin\Ajax;

use Durabl\Plugin\Api\ApiError;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Routes WP admin requests through wp_ajax instead of the REST API.
 *
 * Some security plugins block /wp-json/* but universally whitelist
 * /wp-admin/admin-ajax.php. This dispatcher acts as a thin transport adapter:
 * it receives POST requests from the React frontend, verifies auth, builds an
 * internal WP_REST_Request, and proxies it through rest_do_request() — so every
 * existing REST controller, its validation callbacks, and the service layer run
 * exactly as before without any duplication.
 *
 * rest_do_request() calls WP_REST_Server::dispatch() which runs permission
 * callbacks (current_user_can) but skips the REST cookie/nonce auth layer
 * (that only runs in serve_request()). Our nonce is verified here before
 * dispatch, so there is no auth regression.
 *
 * What dispatch() does *not* narrow is which route it will reach: it matches the
 * path against every route registered on the site, core's and every other
 * plugin's included. That is what {@see self::ALLOWED_NAMESPACES} closes — see
 * the note there for why an open transport is a problem even though permission
 * callbacks still run behind it. The other half of what serve_request() would
 * have done is the site's own REST policy, applied in
 * {@see self::site_policy_error()}.
 *
 * Wire format. Every call is a POST to
 * `admin-ajax.php?action=durabl_api&route=<REST route path>`, for example
 * `route=/durabl/v1/scan/status`. The URL names the route and nothing else; the
 * POST body carries `nonce`, `method`, `query` (the REST query parameters as a
 * URL-encoded string, e.g. `page=2&per_page=10`) and `body` (the JSON payload).
 * The route is in the URL because the edge rate-limits per client IP, host and
 * URL: with the route in the body, every call of a page shared one counter, and
 * a page that loads its data at once was banned for the burst (TM-3376). A URL
 * per route gives each route its own counter. Nothing that varies per request
 * goes into the URL — no query parameter, no nonce, no timestamp — so the URL is
 * unique per route and never per request, and repeated calls to one route are
 * still counted together.
 *
 * Supported route model ({@see self::requested_route()}):
 * - The URL `route` is a path only. One containing `?` or `#` is refused as
 *   `invalid_route` instead of being split into a route and a query. One that is
 *   not a single string is refused the same way.
 * - With a URL `route`, the query parameters come from the body `query` field
 *   alone; a `query` that is not a single string is refused as `invalid_query`.
 * - Legacy, for one release: without a URL `route`, the route and its query come
 *   from the body `path` field (`/durabl/v1/custom-rules?page=2`), which is what
 *   a page opened before the update still sends.
 * - With both, the URL wins: a body `path` naming any other route (one with a
 *   query included) is refused as `invalid_route`, so the route the edge counted
 *   is always the route that runs.
 * - A `body`, `query` or legacy `path` carrying a control character other than a
 *   tab, a line feed or a carriage return is refused (`invalid_body`,
 *   `invalid_query`, `invalid_route`), never stripped: stripping would join the
 *   text around it after the WAF had inspected the bytes as sent.
 * Whichever source names it, the route goes through the same namespace, method
 * and site policy checks.
 */
class AjaxDispatcher {

	public const ACTION = 'durabl_api';
	public const NONCE  = 'durabl-ajax';

	/** Issues a fresh {@see self::NONCE} to a signed-in session, with no nonce of its own. */
	public const REFRESH_ACTION = 'durabl_refresh_nonce';

	/** The key the fresh nonce travels under, in Heartbeat answers and the refresh answer alike. */
	public const NONCE_FIELD = 'durabl_nonce';

	/** The URL query parameter that names the REST route (`frontend/src/lib/ajaxUrl.js`). */
	public const ROUTE_PARAM = 'route';

	/** The body field that carries the REST query parameters as a URL-encoded string. */
	public const QUERY_FIELD = 'query';

	/**
	 * The body field that carried the route and its query before the route moved
	 * into the URL. Legacy: read only when the URL names no route, so a page opened
	 * before the update keeps working. Remove one release after TM-3376.
	 */
	public const LEGACY_PATH_FIELD = 'path';

	/**
	 * `filter_var()` options of the query and legacy path reads: a string with no
	 * control character other than a tab, a line feed or a carriage return passes as
	 * sent; any other, DEL included, fails the read.
	 */
	private const NO_CONTROL_CHARACTERS = array( 'options' => array( 'regexp' => '/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*\z/' ) );

	/**
	 * `filter_var()` options of the body read: a string with none of the characters
	 * JSON does not allow unescaped (RFC 8259, section 7: U+0000 to U+001F) other than
	 * its whitespace (a tab, a line feed or a carriage return) passes as sent; any other
	 * fails the read. DEL (U+007F) passes: JSON allows it unescaped, and
	 * `JSON.stringify()` in the admin transport leaves it raw.
	 */
	private const JSON_TEXT = array( 'options' => array( 'regexp' => '/\A[^\x00-\x08\x0B\x0C\x0E-\x1F]*\z/' ) );

	/** `filter_var()` options of the URL route read: a path with no `?` or `#` passes as sent. */
	private const PATH_ONLY = array( 'options' => array( 'regexp' => '/\A[^?#]*\z/' ) );

	/**
	 * The REST namespaces this transport dispatches into — the plugin's own, and
	 * nothing else.
	 *
	 * `rest_do_request()` reaches every route registered on the site, so without
	 * this list `admin-ajax.php?action=durabl_api` is a second entrance to
	 * core's and every other plugin's REST API. Permission callbacks still run
	 * there, so it is not a privilege escalation — the problem is that it is an
	 * entrance the site's own REST policy does not cover. A site that restricts
	 * the API on `rest_authentication_errors`, or blocks `/wp-json/*` in front of
	 * PHP (the very reason this transport exists), applies that to `/wp/v2/users`
	 * and not to this path; `/wp/v2/users?context=edit` through here would answer
	 * an administrator whom the site had deliberately cut off from it.
	 *
	 * The list is what the admin UI calls, not what the plugin registers:
	 * `frontend/src/api/http.js` builds every path from one `durabl/v1` base,
	 * so that is the whole list. The plugin's eight other namespaces are reached by
	 * someone other than the admin UI and authenticate themselves on arrival, or need
	 * no one — the challenge page (`altcha/v1`), the loopback probe (`detect-proxy/v1`),
	 * the panel's own checks (`domain-verify/v1`, `connect-verify/v1`,
	 * `performance-verify/v1`), its webhooks (`durabl-webhook/v1`), the CSP learning
	 * collector in visitors' browsers (`csp-learning/v1`) and the public unsubscribe
	 * form of additional notification recipients (`durabl-unsubscribe/v1`) — so none of
	 * them needs an entrance here.
	 *
	 * @var string[]
	 */
	private const ALLOWED_NAMESPACES = array(
		'durabl/v1', // Api\RestController — every route the admin UI calls.
	);

	/**
	 * The verbs this transport forwards — exactly the five `frontend/src/api/http.js`
	 * sends. Anything else is refused here rather than handed to `WP_REST_Server`,
	 * which would otherwise be the thing deciding what an unexpected verb means.
	 *
	 * @var string[]
	 */
	private const ALLOWED_METHODS = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' );

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
		// A signed-out caller is answered by the plugin, not by core's bare `0`:
		// a page whose session ended says sign in again instead of failing blind.
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'refuse_guest' ) );
		add_action( 'wp_ajax_' . self::REFRESH_ACTION, array( $this, 'refresh_nonce' ) );
		add_action( 'wp_ajax_nopriv_' . self::REFRESH_ACTION, array( $this, 'refresh_nonce' ) );
		// Both Heartbeat filters: core answers an expired Heartbeat nonce from
		// `wp_refresh_nonces` and returns before `heartbeat_send` ever runs, so the
		// latter alone left exactly the tab that needed a nonce without one.
		add_filter( 'heartbeat_send', array( $this, 'add_nonce' ) );
		add_filter( 'wp_refresh_nonces', array( $this, 'add_nonce' ) );
	}

	/**
	 * Piggyback a fresh {@see self::NONCE} onto a Heartbeat answer, when Heartbeat
	 * runs at all.
	 *
	 * The nonce localized at page render lives ~12–24h, while the admin and the
	 * account sections are long-lived pages. Gated on the same check the
	 * dispatcher makes — a signed-in session, not a capability — so every account
	 * the Login Security page is open to keeps a working token (TM-2889).
	 * Registered here rather than with the admin screens because the front-end
	 * account sections' Heartbeat reaches `admin-ajax.php` too.
	 *
	 * @param mixed $response Heartbeat response payload.
	 * @return mixed The payload, with the nonce added for a signed-in session.
	 */
	public function add_nonce( $response ) {
		if ( is_array( $response ) && is_user_logged_in() ) {
			$response[ self::NONCE_FIELD ] = wp_create_nonce( self::NONCE );
		}
		return $response;
	}

	/**
	 * The nonce refresh that does not depend on Heartbeat: a POST from the
	 * current cookie session answers a fresh {@see self::NONCE}.
	 *
	 * It deliberately asks for no nonce — the one it replaces may have expired,
	 * and the sign-in cookie is the credential — and takes no input at all, so
	 * it can only ever issue the nonce of the user the cookie already names. It
	 * changes nothing and dispatches nothing. A guest (registered on the
	 * `nopriv` hook too) gets the controlled 401 instead of core's bare `0`, and
	 * is never handed a nonce. `admin-ajax.php` itself sends the no-cache
	 * headers. JSON without CORS or JSONP, so a cross-site caller cannot read it.
	 */
	public function refresh_nonce(): void {
		if ( ! is_user_logged_in() ) {
			$this->fail( self::session_expired() );
		}

		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			$this->fail( ApiError::validation( 'invalid_method', __( 'This HTTP request method is not supported by Durabl', 'durabl' ) ) );
		}

		wp_send_json( array( self::NONCE_FIELD => wp_create_nonce( self::NONCE ) ), 200 );
	}

	/**
	 * The signed-out half of {@see self::ACTION}: refused before the nonce, the
	 * input or anything REST is looked at, so nothing past authentication runs
	 * for a guest.
	 */
	public function refuse_guest(): void {
		$this->fail( self::session_expired() );
	}

	/** The answer for a request whose sign-in session is gone: sign in again. */
	private static function session_expired(): WP_Error {
		return ApiError::unauthenticated( 'session_expired', __( 'Your session has expired. Please sign in again.', 'durabl' ) );
	}

	public function handle(): void {
		// Authentication only — authorization is the dispatched route's own
		// permission_callback. The weakest of those is a signed-in session
		// (PasskeysController, TwoFactorController), so a capability asked here
		// would be stricter than the route behind it and refuse what it allows.
		// Asked before the nonce: a lost session also fails the nonce (it is bound
		// to the user), and only this answer tells the page to sign in again.
		if ( ! is_user_logged_in() ) {
			$this->fail( self::session_expired() );
		}

		if ( ! (bool) check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			// 403, not the taxonomy's 401: an expired nonce is what core answers 403
			// for, and `frontend/src/api/http.js` keys its one silent nonce refresh
			// and retry on exactly this status/code pair.
			$this->fail( ApiError::permission( 'invalid_nonce', __( 'The security token has expired. Reload the page and try again', 'durabl' ) ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified via check_ajax_referer() above.
		$method = strtoupper( sanitize_text_field( wp_unslash( $_POST['method'] ?? 'GET' ) ) );
		// The JSON text the route receives, every byte kept as sent, since the route's
		// argument schema validates and sanitizes each decoded value. A body with a character
		// JSON does not allow unescaped (U+0000 to U+001F other than its whitespace: tab,
		// line feed, carriage return) is read as false and refused as invalid JSON, never
		// repaired: valid JSON carries none, and the WAF inspected the bytes as sent. So is
		// a value that is not a string. DEL is valid JSON text and passes.
		$raw_body = isset( $_POST['body'] )
			? ( is_string( $_POST['body'] ) ? filter_var( wp_unslash( $_POST['body'] ), FILTER_VALIDATE_REGEXP, self::JSON_TEXT ) : false )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$target = self::requested_route();

		if ( ! in_array( $method, self::ALLOWED_METHODS, true ) ) {
			$this->fail( ApiError::validation( 'invalid_method', __( 'This HTTP request method is not supported by Durabl', 'durabl' ) ) );
		}

		if ( $target instanceof WP_Error ) {
			$this->fail( $target );
			return;
		}

		list( $route, $query ) = $target;

		if ( ! self::route_allowed( $route ) ) {
			$this->fail( ApiError::validation( 'invalid_route', __( 'The requested route is outside the Durabl API namespace', 'durabl' ) ) );
		}

		// REST routes are registered on `rest_api_init`, which does not fire in the
		// admin-ajax context — trigger it manually. It runs *before* the policy
		// below because that is core's own order (`rest_api_loaded()` fires this
		// action, `serve_request()` asks the filter afterwards): a callback a
		// security plugin registers from inside `rest_api_init` is not on the
		// filter until this has run, and asking first would skip it entirely.
		if ( 0 === did_action( 'rest_api_init' ) ) {
			do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook.
		}

		$policy = $this->site_policy_error( $route );
		if ( $policy instanceof WP_Error ) {
			// A site's own REST policy is someone else's `WP_Error`, so it carries
			// whatever status it chose and no `kind`; 403 is the fallback because
			// refusing the API is what that filter exists for.
			$this->fail( $policy, 403 );
		}

		$body = array();
		if ( '' !== $raw_body ) {
			$decoded = is_string( $raw_body ) ? json_decode( $raw_body, true ) : null;
			if ( ! is_array( $decoded ) ) {
				$this->fail( ApiError::validation( 'invalid_body', __( 'The request body must contain valid JSON data', 'durabl' ) ) );
			}
			$body = $decoded;
		}

		$rest_request = new WP_REST_Request( $method, $route );

		if ( ! empty( $query ) ) {
			$rest_request->set_query_params( $query );
		}

		if ( ! empty( $body ) ) {
			// Set raw JSON body + content-type so both get_json_params() and
			// get_param() work correctly inside controllers.
			$encoded = wp_json_encode( $body );
			$rest_request->set_body( false !== $encoded ? $encoded : '{}' );
			$rest_request->set_header( 'content-type', 'application/json' );
		}

		$response = rest_do_request( $rest_request );

		// Older WordPress releases hand a `rest_pre_dispatch` refusal back as the bare
		// WP_Error; every other refusal is a response built by `error_to_response()`.
		if ( is_wp_error( $response ) ) {
			$this->fail( self::reworded( $response->get_error_code(), $response->get_error_data() ) ?? $response );
			return;
		}

		$data   = rest_get_server()->response_to_data( $response, false );
		$status = $response->get_status();

		// `WP_REST_Response::is_error()`, spelled out.
		if ( $status >= 400 && is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) ) {
			$reworded = self::reworded( $data['code'], $data['data'] ?? null );
			if ( null !== $reworded ) {
				$data['message'] = $reworded->get_error_message();
				$data['data']    = $reworded->get_error_data();
			}
		}

		wp_send_json( $data, $status );
	}

	/**
	 * The plugin's own wording for three refusals WordPress writes around the plugin's
	 * routes, or `null` to send the refusal as it is.
	 *
	 * Only the message changes: the code, the status and the rest of the data stay
	 * as WordPress built them (`frontend/src/lib/apiError.js` reads `code` and
	 * `data.params`), and the factory adds the `kind` that matches the status.
	 * An error that already carries a `kind` was built by the plugin itself (the
	 * subsite policy, for one, answers `rest_forbidden` in its own words), so it is
	 * left alone. Only an unchanged core status is reworded, and only the
	 * refusals of this transport: the REST API on `/wp-json` keeps core's text.
	 *
	 * @param mixed $data The error's data.
	 */
	private static function reworded( string $code, $data ): ?WP_Error {
		if ( ! is_array( $data ) || isset( $data['kind'] ) ) {
			return null;
		}

		$status = isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 'rest_invalid_param' === $code && 400 === $status ) {
			$names = isset( $data['params'] ) && is_array( $data['params'] ) ? array_keys( $data['params'] ) : array();
			// Core keys `params` by parameter name; a list of names says nothing to join.
			if ( array() === $names || count( array_filter( $names, 'is_string' ) ) !== count( $names ) ) {
				return null;
			}

			return ApiError::validation(
				$code,
				/* translators: %s: comma-separated names of the request parameters that are not valid */
				sprintf( __( 'Invalid parameters: %s', 'durabl' ), implode( ', ', $names ) ),
				$data
			);
		}

		if ( 'rest_no_route' === $code && 404 === $status ) {
			return ApiError::not_found( $code, __( 'No route was found matching the URL and request method', 'durabl' ), $data );
		}

		if ( 'rest_forbidden' === $code && 403 === $status ) {
			return ApiError::permission( $code, __( 'You do not have a required permission', 'durabl' ), $data );
		}

		if ( 'rest_forbidden' === $code && 401 === $status ) {
			return ApiError::unauthenticated( $code, __( 'You do not have a required permission', 'durabl' ), $data );
		}

		return null;
	}

	/**
	 * The site's own REST authentication policy as a refusal, or `null` when it
	 * raises none.
	 *
	 * `rest_do_request()` is dispatch alone: `WP_REST_Server::check_authentication()`
	 * — and with it the `rest_authentication_errors` filter — runs only inside
	 * `serve_request()`, which this transport never reaches. That filter is the
	 * standard place a site narrows its REST API (closed to some users, restricted
	 * by IP, application passwords required, another security plugin's rules), so
	 * leaving it unrun is what makes admin-ajax a way around a policy the same site
	 * enforces on `/wp-json`. Only a `WP_Error` blocks, exactly as in
	 * `serve_request()` — a callback answering `false` is not turned into a 401
	 * there and is not turned into one here.
	 *
	 * It is asked after `rest_api_init` has fired and with the dispatched route
	 * lent to `$wp->query_vars`, so a callback registered from that action is on
	 * the filter by then and a route-aware one can see what it is judging.
	 *
	 * Core's own callback is taken off the filter for the duration. It looks for a
	 * `_wpnonce`/`X-WP-Nonce` bound to `wp_rest`, which this transport does not
	 * carry — the `durabl-ajax` nonce checked at the top of `handle()` is what
	 * stands in for it — and on finding none it calls `wp_set_current_user( 0 )`,
	 * logging the caller out for the rest of the request and failing every
	 * permission callback behind it. Everything else on the filter is the site's
	 * policy, which is the whole reason for asking.
	 */
	private function site_policy_error( string $route ): ?WP_Error {
		/**
		 * Whether the site's own REST policy is applied to this transport.
		 *
		 * The policy is asked because leaving it unasked makes admin-ajax a way
		 * around it. The escape hatch is for the opposite case: a site that closes
		 * its REST API to *everyone* rather than to unauthenticated callers alone
		 * closes this transport with it, and the plugin's admin UI is then
		 * unreachable on exactly the install the transport exists for — with no
		 * screen left to turn it back on from. Returning false dispatches without
		 * asking, leaving the nonce and sign-in checks above and each route's own
		 * permission callback as the whole gate.
		 *
		 * @param bool   $apply Whether to run `rest_authentication_errors`.
		 * @param string $route The plugin route about to be dispatched.
		 */
		if ( ! apply_filters( 'durabl_ajax_rest_policy', true, $route ) ) {
			return null;
		}

		$cookie_check = has_filter( 'rest_authentication_errors', 'rest_cookie_check_errors' );
		if ( false !== $cookie_check ) {
			remove_filter( 'rest_authentication_errors', 'rest_cookie_check_errors', (int) $cookie_check );
		}

		// A route-aware policy — the whitelist/blacklist kind that permits one
		// namespace and refuses the rest — reads the route being served from
		// `$wp->query_vars['rest_route']`, which only `rest_api_loaded()` fills: on
		// `admin-ajax.php` it is unset, so such a callback sees no route at all and
		// answers from its default branch instead of its rules. Lent for the one
		// call and taken back after, like the cookie callback above.
		$wp         = $GLOBALS['wp'] ?? null;
		$lend_route = is_object( $wp ) && isset( $wp->query_vars );
		$had_route  = $lend_route && isset( $wp->query_vars['rest_route'] );
		$prev_route = $had_route ? $wp->query_vars['rest_route'] : null;
		if ( $lend_route ) {
			$wp->query_vars['rest_route'] = $route;
		}

		try {
			$result = apply_filters( 'rest_authentication_errors', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
		} finally {
			// In a `finally` so a callback that throws cannot leave the request with
			// core's cookie check lifted or the borrowed route still in place.
			if ( $lend_route ) {
				if ( $had_route ) {
					$wp->query_vars['rest_route'] = $prev_route;
				} else {
					unset( $wp->query_vars['rest_route'] );
				}
			}

			if ( false !== $cookie_check ) {
				add_filter( 'rest_authentication_errors', 'rest_cookie_check_errors', (int) $cookie_check );
			}
		}

		return ( $result instanceof WP_Error ) ? $result : null;
	}

	/**
	 * The route this request names and its REST query parameters, or the refusal
	 * of a route that cannot be read. The model is in the class docblock: the URL
	 * `route` first, the legacy body `path` only without one.
	 *
	 * @return array{0: string, 1: array<mixed>}|WP_Error
	 */
	private static function requested_route() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- nonce verified via check_ajax_referer() in handle() before this runs.
		// The URL route is validated as sent (no `?` or `#`, see below) and sanitized
		// afterwards, in normalize_route(). The legacy path and the query string are parsed
		// below with every byte, percent-encoding included, kept for the route's argument
		// schema; one with a control character other than a tab or a line break is read
		// as false and refused, never repaired, since the WAF inspected the bytes as sent.
		// A value that is not a string is read as false as well.
		$has_url_route = isset( $_GET[ self::ROUTE_PARAM ] );
		$url_route     = $has_url_route && is_string( $_GET[ self::ROUTE_PARAM ] ) ? filter_var( wp_unslash( $_GET[ self::ROUTE_PARAM ] ), FILTER_VALIDATE_REGEXP, self::PATH_ONLY ) : false;
		$legacy_path   = isset( $_POST[ self::LEGACY_PATH_FIELD ] )
			? ( is_string( $_POST[ self::LEGACY_PATH_FIELD ] ) ? filter_var( wp_unslash( $_POST[ self::LEGACY_PATH_FIELD ] ), FILTER_VALIDATE_REGEXP, self::NO_CONTROL_CHARACTERS ) : false )
			: null;
		$raw_query     = isset( $_POST[ self::QUERY_FIELD ] )
			? ( is_string( $_POST[ self::QUERY_FIELD ] ) ? filter_var( wp_unslash( $_POST[ self::QUERY_FIELD ] ), FILTER_VALIDATE_REGEXP, self::NO_CONTROL_CHARACTERS ) : false )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing

		if ( ! $has_url_route ) {
			// Legacy: a page opened before the route moved into the URL. Remove one
			// release after TM-3376, together with LEGACY_PATH_FIELD.
			if ( false === $legacy_path ) {
				return self::invalid_route();
			}

			return self::legacy_route( is_string( $legacy_path ) ? $legacy_path : '/' );
		}

		// A path only: a `?` or `#` here (read as false above) is refused rather than
		// split, so the URL can never carry a per-request query that would give the
		// edge a new counter per call.
		if ( ! is_string( $url_route ) ) {
			return self::invalid_route();
		}

		$route = self::normalize_route( $url_route );

		// The URL wins, and a body naming another route is refused: the route the
		// edge counted must be the route that runs.
		if ( null !== $legacy_path && ( ! is_string( $legacy_path ) || self::normalize_route( $legacy_path ) !== $route ) ) {
			return self::invalid_route();
		}

		if ( ! is_string( $raw_query ) ) {
			return ApiError::validation( 'invalid_query', __( 'The request query is not valid', 'durabl' ) );
		}

		$query = array();
		if ( '' !== $raw_query ) {
			wp_parse_str( $raw_query, $query );
		}

		return array( $route, $query );
	}

	/**
	 * The legacy form: the body `path` holds the route and its query string
	 * (`/durabl/v1/custom-rules?page=1`), split here so each lands in the right
	 * WP_REST_Request bucket.
	 *
	 * @return array{0: string, 1: array<mixed>}
	 */
	private static function legacy_route( string $raw_path ): array {
		$parsed = wp_parse_url( $raw_path );
		$route  = self::normalize_route( is_array( $parsed ) && isset( $parsed['path'] ) ? $parsed['path'] : '/' );
		$query  = array();
		if ( is_array( $parsed ) && ! empty( $parsed['query'] ) ) {
			wp_parse_str( $parsed['query'], $query );
		}

		return array( $route, $query );
	}

	/**
	 * A route with exactly one leading slash. A route only ever matches that way,
	 * so normalising here is what makes the namespace check total rather than a
	 * prefix test a second slash could walk around.
	 */
	private static function normalize_route( string $raw ): string {
		return '/' . ltrim( sanitize_text_field( $raw ), '/' );
	}

	/** The refusal of a route that cannot be read as one path. */
	private static function invalid_route(): WP_Error {
		return ApiError::validation( 'invalid_route', __( 'The request route is not valid', 'durabl' ) );
	}

	/**
	 * The one way this transport writes a failure: `{code, message, data}` with
	 * the error's own `status` as the HTTP status. Routing every refusal through
	 * here is what keeps `data.kind` on the wire for the admin UI
	 * ({@see \Durabl\Plugin\Api\ApiError}, `frontend/src/lib/apiError.js`)
	 * — a hand-built array here would arrive without one and read as an
	 * unvetted error.
	 */
	private function fail( WP_Error $error, int $fallback_status = 500 ): void {
		$data = $error->get_error_data();

		wp_send_json(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $data,
			),
			( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : $fallback_status
		);
	}

	/**
	 * Whether a normalised route lies inside one of the plugin's own namespaces.
	 *
	 * The namespace index itself (`/durabl/v1`) is allowed alongside the
	 * routes under it; a longer name that merely starts with one of ours
	 * (`/durabl/v12/...`) is not, which is what the explicit separator is for.
	 */
	private static function route_allowed( string $route ): bool {
		foreach ( self::ALLOWED_NAMESPACES as $namespace ) {
			$prefix = '/' . $namespace;

			if ( $route === $prefix || 0 === strpos( $route, $prefix . '/' ) ) {
				return true;
			}
		}

		return false;
	}
}
