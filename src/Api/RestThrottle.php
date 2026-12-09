<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Hardening\CspLearning;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Tools\FixedWindowCounter;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Per-client throttle for public REST routes via `rest_pre_dispatch` — WordPress's
 * closest equivalent to request middleware: a non-null return short-circuits
 * dispatch before route matching, argument validation, and permission_callback
 * run. Chosen over the later `rest_request_before_callbacks` so a rejected
 * request costs as little as possible. Matches on the raw request path
 * (`WP_REST_Request::get_route()`), exact for today's static routes; a future
 * dynamic route (e.g. `(?P<id>\d+)`) would need the resolved pattern instead.
 *
 * Replaces the `is_rate_limited()` methods previously duplicated in
 * AltchaController/RumBeaconController — a new route just needs a RULES entry.
 * Deliberately separate from the admin-configurable Waf\RateLimits engine:
 * its only actions (site-wide IP ban or an Altcha challenge) are
 * disproportionate for a single noisy public route.
 *
 * **The client is {@see IpUtil::subject()}, not the raw address**: an IPv4 address as
 * itself, an IPv6 address as its /64. One subscriber holds the whole /64, so a bucket
 * per full address handed them a fresh budget per rotated address — the limit never
 * fired, and on the transient fallback every hit left new `wp_options` rows behind.
 *
 * **A shared IP** ({@see Request::is_ip_shared()}: an undeclared CDN edge inside an
 * unselected preset's ranges, every visitor of one node reading as its address — never a
 * private peer) is answered per rule by its `shared`
 * policy — no limit at all, or per slot of the submitted name under an address-wide
 * ceiling, with a finer per-name fallback budget ({@see self::throttle_shared_name()}). A
 * rule that declares none counts the address as usual; the verdict is asked only for
 * rules that declare one, so no hot public route pays for it.
 */
class RestThrottle {

	/**
	 * On a shared IP, the rule is not applied at all: the route carries nothing that
	 * tells one client behind the edge from another, and a bucket per address would let
	 * any one of them exhaust it for every visitor of that edge. Only for a route that
	 * writes no state per request: the passkey ceremony.
	 */
	public const SHARED_SKIP = 'skip';

	/**
	 * On a shared IP, the bucket is the address plus the slot of the submitted `username`
	 * ({@see self::name_key()}, {@see self::SHARED_NAME_SLOTS}) under an address-wide
	 * ceiling of `shared_max`, and a request those refuse falls back to the finer budget of
	 * the name it submits ({@see self::throttle_shared_name()}).
	 */
	public const SHARED_NAME = 'name';

	/**
	 * Slots a {@see self::SHARED_NAME} rule hashes the submitted name into on a shared IP:
	 * the bucket is the address plus `crc32( name ) % SHARED_NAME_SLOTS`, never the name
	 * itself. A bucket per name created one counter entry per distinct name — a
	 * `wp_options` transient row without a persistent object cache — for every name a
	 * client cared to invent; slots bound that to this many plus the ceiling's own entry.
	 * Names that land in one slot share its per-name `max`; what keeps a spent slot from
	 * refusing the other names in it is the fallback in {@see self::throttle_shared_name()}.
	 */
	public const SHARED_NAME_SLOTS = 64;

	/**
	 * Fallback buckets a {@see self::SHARED_NAME} rule hashes the submitted name into once
	 * the slot or the ceiling refused it ({@see self::fallback_slot()}): the address plus
	 * one of these, at the rule's `max`. Finer than {@see self::SHARED_NAME_SLOTS}, so a
	 * name hammered into its slot rarely shares a fallback with the name it was trying to
	 * crowd out; bounded, so a client rotating names creates at most this many counter
	 * entries per address. It also bounds what such a client is admitted per address per
	 * window — this many times `max` — which is the price of never refusing a name for
	 * what another client did.
	 */
	public const SHARED_FALLBACK_SLOTS = 256;

	/**
	 * Route (as returned by WP_REST_Request::get_route(), namespace
	 * included) => throttle policy. Routes sharing a `bucket` share one
	 * counter — Altcha's two endpoints are one combined throttle, matching
	 * the original design (solving the challenge is a single round trip
	 * across both).
	 *
	 * `shared` is optional: {@see self::SHARED_SKIP} or {@see self::SHARED_NAME}; absent
	 * means a shared IP is counted like any other address. `shared_max` is the
	 * address-wide ceiling a {@see self::SHARED_NAME} rule applies beside its per-name
	 * `max`, over the same window; without it the per-name bucket is the only limit.
	 *
	 * `network` is optional: `true` keeps the bucket once for the whole network
	 * ({@see FixedWindowCounter::exceeded()} with `$network`), so a client has the same budget
	 * on whichever blog it calls the route; absent means one bucket per blog. Only for a route
	 * that acts for the whole installation, and never beside `shared`, whose buckets stay per blog.
	 *
	 * @var array<string, array{bucket: string, max: int, window: int, status: int, body: mixed, shared?: string, shared_max?: int, network?: bool}>
	 */
	private const RULES = array(
		'/altcha/v1/challenge'                 => array(
			'bucket' => 'altcha',
			'max'    => 30,
			'window' => 60,
			'status' => 429,
			'body'   => array( 'ok' => false ),
		),
		'/altcha/v1/verify'                    => array(
			'bucket' => 'altcha',
			'max'    => 30,
			'window' => 60,
			'status' => 429,
			'body'   => array( 'ok' => false ),
		),
		// Public ownership-proof endpoints. Both expose a short-lived one-shot
		// token an unauthenticated caller may legitimately fetch exactly once per
		// handshake, so anything above a trickle is sampling for in-flight
		// handshakes rather than a probe resolving one.
		'/connect-verify/v1/token'             => array(
			'bucket' => 'ownership_proof',
			'max'    => 10,
			'window' => 60,
			'status' => 429,
			'body'   => array( 'token' => '' ),
		),
		'/domain-verify/v1/token'              => array(
			'bucket' => 'ownership_proof',
			'max'    => 10,
			'window' => 60,
			'status' => 429,
			'body'   => array( 'token' => '' ),
		),
		// The unauthenticated half of a passkey sign-in. One person signing in is two
		// requests, so this is generous for a browser and narrow for a script — and it is
		// the cheapest place to stop one, since a refusal here costs no token decode and
		// no signature verification. Both routes share a bucket: they are one ceremony.
		// Neither carries a name to tell clients behind a shared IP apart, so a shared IP
		// skips the limit rather than letting one client lock every visitor of that edge
		// out of passkey sign-in. That is affordable only because the ceremony writes no
		// state until it succeeds (`LoginSecurity\PasskeyTokens`) and its refusal log is
		// rate-limited to `PasskeyService::REFUSAL_LOG_MAX` lines per address per minute: an
		// unlimited client costs CPU and at most one log-throttle counter entry per address
		// per window, never rows per request.
		PasskeyLoginController::ROUTE_BEGIN    => array(
			'bucket' => 'passkey_login',
			'max'    => 20,
			'window' => 60,
			'status' => 429,
			'body'   => array( 'ok' => false ),
			'shared' => self::SHARED_SKIP,
		),
		PasskeyLoginController::ROUTE_COMPLETE => array(
			'bucket' => 'passkey_login',
			'max'    => 20,
			'window' => 60,
			'status' => 429,
			'body'   => array( 'ok' => false ),
			'shared' => self::SHARED_SKIP,
		),
		// The shop login form's pre-check. One sign-in is one request, or three or four with
		// a code and a resend, and each also runs the whole `authenticate` chain — so the
		// same floor as the passkey ceremony, in a bucket of its own. On a shared IP see
		// throttle_shared_name(): per name slot, under a ceiling of ten slots' worth for the
		// whole address, with a finer per-name fallback so no client spends another's budget.
		ShopLoginController::ROUTE_PRECHECK    => array(
			'bucket'     => 'shop_precheck',
			'max'        => 20,
			'window'     => 60,
			'status'     => 429,
			'body'       => array( 'ok' => false ),
			'shared'     => self::SHARED_NAME,
			'shared_max' => 200,
		),
		'/durabl/v1/rum-beacon'                => array(
			'bucket' => 'rum_beacon',
			'max'    => 120,
			'window' => 60,
			'status' => 204,
			'body'   => null,
		),
		// CSP learning mode's collector: at most three packets per page view. Refused like
		// it is answered, with a bare 204, so a sender learns nothing.
		CspLearning::REPORT_PATH               => array(
			'bucket' => 'csp_learning_report',
			'max'    => 60,
			'window' => 60,
			'status' => 204,
			'body'   => null,
		),
		// The public unsubscribe form. A listed address reaches the panel, which limits these
		// calls per recipient address (30/min, so a flood on one address refuses no other) and
		// mails a code per call. Both routes share one bucket per client for the whole network:
		// the form acts on the main site's list from every blog, so a bucket per blog would give
		// a client ten calls a minute per blog. One client therefore reaches the panel at most 10
		// times a minute, a third of one address's budget; a recipient needs about seven calls (a
		// request, one resend after the one-minute cooldown, up to five code attempts). No
		// installation-wide budget: any client could spend it and hold the form off for every
		// recipient.
		'/durabl-unsubscribe/v1/request'       => array(
			'bucket'  => 'notification_unsubscribe',
			'max'     => 10,
			'window'  => 60,
			'status'  => 429,
			'body'    => array( 'ok' => false ),
			'network' => true,
		),
		'/durabl-unsubscribe/v1/verify'        => array(
			'bucket'  => 'notification_unsubscribe',
			'max'     => 10,
			'window'  => 60,
			'status'  => 429,
			'body'    => array( 'ok' => false ),
			'network' => true,
		),
		// Panel→plugin webhook. Per-IP: the panel is a small fixed IP set, so this
		// caps an abusive source without ever throttling the panel. Runs before the
		// HMAC is computed, so a flood can't even cost the signature check.
		WebhookController::WEBHOOK_ROUTE_PATH  => array(
			'bucket' => 'webhook',
			'max'    => 120,
			'window' => 60,
			'status' => 429,
			'body'   => array( 'ok' => false ),
		),
	);

	public static function register(): void {
		add_filter( 'rest_pre_dispatch', array( self::class, 'maybe_throttle' ), 10, 3 );
	}

	/**
	 * Applies the throttle for the current request's route, if one is configured.
	 *
	 * @param mixed                 $result  Null unless an earlier rest_pre_dispatch callback already hijacked the request.
	 * @param \WP_REST_Server|null  $server
	 * @param \WP_REST_Request|null $request
	 * @return mixed
	 */
	public static function maybe_throttle( $result, $server = null, $request = null ) {
		if ( null !== $result || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}

		return self::throttle_route( $request->get_route(), $request );
	}

	/**
	 * Apply the existing route policy once, including the shop's public AJAX transport.
	 *
	 * `$request` is what a {@see self::SHARED_NAME} rule reads the submitted `username`
	 * from; it is read only on a shared IP, and a caller without one counts a shared IP
	 * under the empty name.
	 */
	public static function throttle_route( string $route, ?\WP_REST_Request $request = null ): ?\WP_REST_Response {
		// Lower-cased before the lookup: get_route() returns the path as requested
		// (WP_REST_Request is constructed with it and dispatch never replaces it with
		// the registered pattern), while WP matches routes case-insensitively —
		// `preg_match( '@^' . $route . '$@i', ... )` in WP_REST_Server::match_request_to_handler().
		// So `/Altcha/v1/verify` reaches the handler but would miss a case-sensitive
		// RULES lookup, and every limit here would be one capital letter away from
		// being bypassed. RULES keys are lower-case by construction.
		$rule = self::RULES[ strtolower( $route ) ] ?? null;
		if ( null === $rule ) {
			return null;
		}

		$client = Request::instance();
		$ip     = $client->get_ip();
		if ( '' === $ip ) {
			return null;
		}

		$subject = IpUtil::subject( $ip );
		$key     = '' !== $subject ? $subject : $ip;

		// Asked only for a rule that declares a policy, so a route without one (the RUM
		// beacon, the CSP learning reports, the webhook) never computes the shared-IP verdict.
		$shared = $rule['shared'] ?? '';
		if ( '' !== $shared && $client->is_ip_shared() ) {
			if ( self::SHARED_SKIP === $shared ) {
				return null;
			}

			$name    = self::name_key( null !== $request ? $request->get_param( 'username' ) : '' );
			$refused = self::throttle_shared_name( $rule, $key, $name );
		} else {
			$refused = FixedWindowCounter::exceeded( $rule['bucket'], $key, $rule['max'], $rule['window'], ! empty( $rule['network'] ) );
		}

		return $refused ? new \WP_REST_Response( $rule['body'], $rule['status'] ) : null;
	}

	/**
	 * A {@see self::SHARED_NAME} rule on a shared IP: the (address, name slot) bucket at the
	 * rule's `max`, and the address-wide ceiling at `shared_max` — and, when either refuses,
	 * the finer fallback bucket of the submitted name ({@see self::fallback_admits()}).
	 *
	 * The order is what keeps the two budgets fair to each other:
	 *
	 * 1. **The ceiling is read first, not counted** ({@see FixedWindowCounter::hits()}).
	 *    Once it is spent no shared bucket is written, so a client rotating names stops
	 *    counting at the ceiling, not just stops being served.
	 * 2. **The name slot's bucket is counted next**, and a refusal there ends the request
	 *    without touching the ceiling. Hammering one name therefore spends that slot and
	 *    nothing else — it cannot exhaust the ceiling for every other visitor of the edge.
	 * 3. **The ceiling is counted last**, so it counts exactly the requests the per-name
	 *    limit admitted: the pre-checks that would run the `authenticate` chain.
	 *
	 * **No client can spend another's budget.** The ceiling and the slots are shared, so a
	 * client rotating names exhausts the ceiling and one hammering a name exhausts its slot
	 * — and the refusal is a bare 429, on which the shop's script submits the form natively,
	 * where an account holding a second factor is refused without the pre-check's proof
	 * (`TwoFactor\LoginChallenge::shop_form_error()`). So a request the shared budgets
	 * refuse is still admitted while its name's fallback bucket has budget.
	 *
	 * **Whether an account carries the name must not decide the answer.** The fallback was
	 * once the named account's own bucket, with a name no account carries refused outright:
	 * a client that spent one slot — anyone can make itself "shared" by relaying through a
	 * public CDN — then read 429 as "no such account" and the masked 401 as "account
	 * exists", for any number of names at no cost, past `mask_login_errors` and the timing
	 * equaliser. The fallback is therefore keyed by the name as submitted and looks nothing
	 * up: every name is admitted and refused on the same terms. Login and email are two
	 * names here, as they are in the slot; the login limiter behind the pre-check still
	 * bounds the account.
	 *
	 * @param array{bucket: string, max: int, window: int, shared_max?: int} $rule
	 */
	private static function throttle_shared_name( array $rule, string $address, string $name ): bool {
		$ceiling        = isset( $rule['shared_max'] ) ? (int) $rule['shared_max'] : 0;
		$ceiling_bucket = $rule['bucket'] . '_shared';

		if ( $ceiling > 0 && FixedWindowCounter::hits( $ceiling_bucket, $address ) >= $ceiling ) {
			return ! self::fallback_admits( $rule, $address, $name );
		}

		if ( FixedWindowCounter::exceeded( $rule['bucket'], $address . "\n" . self::name_slot( $name ), $rule['max'], $rule['window'] ) ) {
			return ! self::fallback_admits( $rule, $address, $name );
		}

		if ( $ceiling > 0 && FixedWindowCounter::exceeded( $ceiling_bucket, $address, $ceiling, $rule['window'] ) ) {
			return ! self::fallback_admits( $rule, $address, $name );
		}

		return false;
	}

	/**
	 * Whether the fallback bucket `$name` hashes into still has budget on this address —
	 * counted as one hit. Answers from the counter alone, never from an account lookup, so
	 * the answer cannot tell a name some account carries from one none does. False for an
	 * empty name, which writes nothing.
	 *
	 * @param array{bucket: string, max: int, window: int} $rule
	 */
	private static function fallback_admits( array $rule, string $address, string $name ): bool {
		if ( '' === $name ) {
			return false;
		}

		return ! FixedWindowCounter::exceeded( $rule['bucket'] . '_name', $address . "\n" . self::fallback_slot( $name ), $rule['max'], $rule['window'] );
	}

	/**
	 * The fallback bucket `$name` counts in ({@see self::SHARED_FALLBACK_SLOTS}). A hash
	 * independent of {@see self::name_slot()}'s, so two names sharing a slot are no more
	 * likely than any other pair to share a fallback. Not keyed: knowing the mapping buys
	 * a client nothing it does not already have by submitting a victim's name itself.
	 */
	private static function fallback_slot( string $name ): int {
		return (int) hexdec( substr( md5( $name ), 0, 7 ) ) % self::SHARED_FALLBACK_SLOTS;
	}

	/** The slot `$name` counts in on a shared IP ({@see self::SHARED_NAME_SLOTS}). */
	private static function name_slot( string $name ): int {
		return crc32( $name ) % self::SHARED_NAME_SLOTS;
	}

	/**
	 * The submitted name a shared IP's bucket slot is derived from: `sanitize_user()`, trimmed and
	 * folded with `mb_strtolower()`, as the login limiter folds a name — so case variants
	 * share one budget. Deliberately not resolved to the account's login the way
	 * `LoginLimiter::name_key()` does: that costs up to two user queries, and a throttle
	 * exists to refuse before anything costs a query. Login and email therefore count as
	 * two names here; the login limiter behind the pre-check still bounds the account.
	 *
	 * @param mixed $username The submitted name, as untrusted request input.
	 */
	private static function name_key( $username ): string {
		if ( ! is_string( $username ) ) {
			return '';
		}

		return mb_strtolower( trim( sanitize_user( $username ) ), 'UTF-8' );
	}
}
