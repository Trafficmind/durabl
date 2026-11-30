<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Which admin a panel call is being made *for*, and which site of the network it is
 * about — the two headers `X-TM-Scope` / `X-TM-Site-URL` plus the `host` and `path`
 * query params.
 *
 * **Only on a per-site request, and only on a network.** The zone is the one resource the
 * panel holds per *site* rather than per installation, so `/zones/{id}/…` is the main
 * family of calls where "which site is this about" is a question at all. The performance
 * benchmark (`/performance-scan…`) is the other: its routes are installation-level, but
 * the panel answers its history, its quota guard and its enqueue boundary per blog, by
 * the same pair. Everything else (identity, license, the heartbeat, scanner uploads) is
 * installation-wide and goes out unchanged. Single-site adds nothing either: one admin,
 * one site, one zone — the values would restate what the token already says.
 *
 * **Both halves ride on the same calls, and the label alone decides.** The header pair
 * labels *every* per-zone call ({@see self::headers()}): the panel demands it at the door
 * of `/zones/{id}/…` (`RequireWPCallerScope`) and refuses a call that states nothing. The
 * `host`/`path` pair goes out on every per-zone call made under the `site` label
 * ({@see self::query()}), because the panel does not treat it as optional there:
 * `authorizeWPCallerQuery` resolves a `site` caller *by* its `host`, and answers a
 * site-labelled call that names none with a **403** ("The requested scope does not match
 * the caller site"). So there is no per-route opt-in to keep — a registry of routes allowed to
 * carry the pair is a registry of routes that 403 without it, which is exactly how
 * `CacheInvalidationService::purge()` (a blog-wide flush, labelled `site`, on
 * `cache/purge`) stopped working when this layer held such a list. A `network` call names
 * nothing, which is right: it asks about the bound zone, every host of it at once.
 *
 * **Why the browser has to say which admin it is.** The React app does not call the
 * panel — it calls this plugin, over `admin-ajax.php`
 * ({@see \Durabl\Plugin\Ajax\AjaxDispatcher}), and only then does a service reach
 * the panel. `is_network_admin()` is false in that request whatever screen opened it:
 * the constant it reads (`WP_NETWORK_ADMIN`) is defined by `wp-admin/network/*.php`
 * alone, and `admin-ajax.php` is not one of those. So the answer is taken at the one
 * moment it is knowable — page render, where {@see \Durabl\Plugin\Admin\Admin}
 * puts it in the bootstrap — and travels back on {@see self::HEADER_SCOPE}.
 *
 * **It labels a call; it never grants one.** What a caller may *do* is decided by
 * {@see Scope::requires()} on the route, which no header can influence. The label is
 * nonetheless checked at the door ({@see self::denied()}, reached from every
 * `permission_callback` through {@see \Durabl\Plugin\Api\RestController::require_all()}):
 * on a network the header is required, a claimed `network` is refused unless the user may
 * really act at network scope, and anything else — missing included — is a bad request.
 * The point is not access, which the route already settles; it is that a figure the panel
 * files under the network was produced by someone who administers the network, and that no
 * request gets that label by omission.
 *
 * **The URL is never taken from the client.** `site` resolves to the `wp_blogs` row of the
 * blog the request is being served for, which for an admin-ajax call *is* the blog
 * whose admin issued it — its own `admin-ajax.php` was the endpoint. The row, not
 * `site_url()`: with WordPress in its own directory `site_url()` carries that directory
 * (`/wp`), the panel compares the path it derives from the header with the `path` query
 * ({@see self::query()}, the same row), and refused every such call.
 */
final class PanelScope {

	/** `network` (the installation) or `site` (one blog of it). */
	public const HEADER_SCOPE = 'X-TM-Scope';

	/** The blog's address as `wp_blogs` records it, sent only alongside a `site` scope. */
	public const HEADER_SITE_URL = 'X-TM-Site-URL';

	/**
	 * Labels claimed by {@see self::acting_as()}, innermost last.
	 *
	 * A stack rather than one value: a nested claim has to restore the outer label, not
	 * clear it.
	 *
	 * @var string[]
	 */
	private static $claimed = array();

	/**
	 * Run `$work` under the label the caller states for itself, restoring the previous
	 * one however `$work` returns.
	 *
	 * The seam exists because the label is otherwise read off the incoming request, and
	 * some callers have none at all: a cron tick, WP-CLI, the deferred cache flush that
	 * has to name the one blog it flushes so the panel does not widen it to the zone.
	 *
	 * **Only a narrowing to {@see Scope::SITE} may be claimed.** Widening is already what
	 * {@see self::current()} answers where nothing is stated, so there is nothing to
	 * claim — and it keeps the seam unable to widen anything: neither the outgoing label
	 * nor {@see self::reads_network()} can be talked upwards by an internal call, and
	 * {@see self::denied()} does not read it at all.
	 *
	 * @template T
	 * @param  string        $scope {@see Scope::SITE}; anything else is a caller bug and is ignored.
	 * @param  callable(): T $work  The call being labelled.
	 * @return T                    Whatever `$work` returns.
	 */
	public static function acting_as( string $scope, callable $work ) {
		if ( Scope::SITE !== $scope ) {
			_doing_it_wrong( __METHOD__, 'Only the site scope may be claimed: acting for the network is the default where no label is stated.', '1.0.0' );

			return $work();
		}

		self::$claimed[] = $scope;

		try {
			return $work();
		} finally {
			array_pop( self::$claimed );
		}
	}

	/**
	 * The header pair for a per-site request ({@see self::applies()}), empty for anything else.
	 *
	 * **Every** per-zone route: the panel requires the label at the door of `/zones/{id}/…`
	 * (`RequireWPCallerScope`) and refuses a call that states nothing — a network-only screen
	 * still says it is the network's. {@see self::query()} rides on the same calls and adds
	 * the `host`/`path` pair to whichever of them carry the `site` label.
	 *
	 * @param  string $path Panel path the request is about to take.
	 * @return array<string, string>
	 */
	public static function headers( string $path ): array {
		if ( ! self::applies( $path ) ) {
			return array();
		}

		if ( Scope::SITE !== self::current() ) {
			return array( self::HEADER_SCOPE => Scope::NETWORK );
		}

		return array(
			self::HEADER_SCOPE    => Scope::SITE,
			self::HEADER_SITE_URL => self::site_address(),
		);
	}

	/**
	 * The blog's own record as a URL: `wp_blogs` host and path, with the scheme of the
	 * blog's address. Falls back to `site_url()` when the row cannot be read.
	 */
	private static function site_address(): string {
		$origin  = get_site();
		$host    = null !== $origin ? (string) $origin->domain : '';
		$address = (string) site_url();

		if ( '' === $host ) {
			return $address;
		}

		$scheme = wp_parse_url( $address, PHP_URL_SCHEME );
		$scheme = is_string( $scheme ) && '' !== $scheme ? $scheme : 'http';

		return rtrim( $scheme . '://' . $host . (string) $origin->path, '/' );
	}

	/**
	 * The `host` / `path` pair for a call made under the `site` label, empty for anything
	 * else — every per-zone route it is sent on, with no route list in between.
	 *
	 * Both come from the row WordPress addresses the caller by (`wp_blogs`), so `host`
	 * carries the port when the install runs on one (`localhost:8080`) and `path` is the
	 * stored `/` or `/s1/`, slashes included. Derived values would have to guess at both.
	 *
	 * **The only condition is whose call it is** ({@see self::HEADER_SCOPE} `site`), because
	 * the panel makes the pair part of that label rather than a per-route option: a `site`
	 * caller is resolved *by* its host (`authorizeWPCallerQuery`), and a site-labelled call
	 * naming none is a **403** — "The requested scope does not match the caller site" — whatever the
	 * route. So there is nothing to narrow by here, and a list of routes permitted to carry
	 * the pair would be a list of routes refused without it. That is not hypothetical: this
	 * layer held such a list, `cache/purge` was not on it, and
	 * {@see \Durabl\Plugin\Service\CacheInvalidationService::purge()} — which labels a
	 * blog-wide flush `site` precisely so the panel narrows it — was refused outright, with
	 * both repos' test suites green because neither half sees the other's rule.
	 *
	 * A **network** call names nothing, and that half of the split is load-bearing: the pair
	 * *is* the name of one site, while a Network Admin screen is asking about the bound zone —
	 * every host of it at once, which is the only place zone-wide figures are shown (see
	 * `Tools/Analytics/CLAUDE.md`, "Analytics remote/local"). Naming the network's own row there narrowed
	 * those reads to the main site's host and dropped every subsite out of the network
	 * administrator's own reports. The callers with no admin behind them — the heartbeat tick,
	 * the CDN push, an applied webhook, WP-CLI — reach the `network` default and so name
	 * nothing either, which is right: each acts for the installation.
	 *
	 * **Both params or neither.** A root site stores `/`, so there is always something true
	 * to send, and the panel compares `path` with the prefix it derived from
	 * {@see self::HEADER_SITE_URL} — a subdirectory blog that sent only `host` would be
	 * refused rather than widened. So the pair goes out together, or, if the blog's own row
	 * cannot be read, not at all (which the panel then refuses, correctly: a blog it cannot
	 * name is one it cannot answer for).
	 *
	 * **Sending the pair is necessary but not sufficient**, and the rest is not ours to fix:
	 * the panel narrows to one site only once this installation's blog registry has been
	 * synced (`NetworkSitesEnumerated`), and answers a `site` caller it cannot place with
	 * "The caller scope cannot be limited to one site". A network whose registry has never
	 * completed a walk is refused on every site-labelled route until
	 * {@see \Durabl\Plugin\Service\NetworkSitesSyncService} finishes one.
	 *
	 * Ours win over a caller's own `host`/`path` — no route sends either today, and if one
	 * ever needs its own the collision should be a deliberate change here, not a silent
	 * overwrite of the caller's identity.
	 *
	 * @param  string $path Panel path the request is about to take.
	 * @return array<string, string>
	 */
	public static function query( string $path ): array {
		if ( ! self::applies( $path ) || ! self::acts_for_site() ) {
			return array();
		}

		$origin    = get_site();
		$host      = null !== $origin ? (string) $origin->domain : '';
		$blog_path = null !== $origin ? (string) $origin->path : '';

		if ( '' === $host || '' === $blog_path ) {
			return array();
		}

		return array(
			'host' => $host,
			'path' => $blog_path,
		);
	}

	/**
	 * Whether this request is one either half belongs on: a per-zone path or a
	 * performance benchmark path, on a network.
	 *
	 * The route *inside* the zone is deliberately not parsed out. It was, while
	 * {@see self::query()} matched it against a table of routes allowed to carry
	 * `host`/`path`; the panel makes the pair part of the `site` label instead, so the only
	 * question left is whether the call addresses a zone at all.
	 *
	 * Read off the request path rather than from the helper that built it: most callers go
	 * through `AbstractConnection::zone_path()`, but `CacheConnection` concatenates its own,
	 * and both have to be recognised. The trailing `[^/]` is what keeps the zone *collection*
	 * out (`/zones`, and a `POST` creating one): there is no site to name yet.
	 */
	private static function applies( string $path ): bool {
		return is_multisite() && 1 === preg_match( '#^/(zones/[^/]|performance-scan(/|$))#', '/' . ltrim( $path, '/' ) );
	}

	/**
	 * The refusal for a request whose `X-TM-Scope` cannot be honoured, `null` when there
	 * is nothing to refuse — the shape {@see Scope::denied()} uses, and read the same way
	 * by {@see \Durabl\Plugin\Api\RestController::require_all()}.
	 *
	 * On a network the header is **required**, and there are three refusals:
	 *
	 *  - **`network` from someone who may not act at network scope → 403.** The claim is
	 *    what is refused, not the request's own reach: the route may well be site-scoped
	 *    and perfectly permitted, but letting a subsite administrator label their write
	 *    as the network's would put it on the panel under an authority they do not have.
	 *  - **Missing → 400.** Every request that reaches a route of ours on a network comes
	 *    from one of the two admins, and the app says which ({@see \Durabl\Plugin\Admin\Admin}
	 *    puts it in the bootstrap, `api/http.js` sends it on every call). Reading a silent
	 *    absence as `network` would hand the widest label to exactly the requests that
	 *    forgot to state one.
	 *  - **Anything else → 400.** A value we do not recognise is a caller bug, or a proxy
	 *    rewriting headers — the same guess, refused for the same reason.
	 *
	 * **Single-site validates nothing**, because there the header is inert: `is_multisite()`
	 * is what makes {@see self::headers()} send anything at all, so whatever a caller puts
	 * in `X-TM-Scope` reaches no outgoing request and there is nothing to keep honest.
	 *
	 * This is the **REST door only** — the calls with no admin behind them never pass
	 * through it: the heartbeat tick, the CDN push, an applied webhook and WP-CLI reach the
	 * panel from a cron/CLI context, not from a route, so the `network` default in
	 * {@see self::current()} is theirs alone. Public `__return_true` routes are outside it
	 * too, as they are outside every other check ({@see \Durabl\Plugin\Api\RestController::require_all()}).
	 *
	 * **The one reading that stays on the request alone.** A label claimed by
	 * {@see self::acting_as()} is deliberately not read here: it says whose call is going
	 * *out*, and letting it answer the door would let an internal call carry a request past
	 * a check the request itself has to pass.
	 */
	public static function denied(): ?\WP_Error {
		if ( ! is_multisite() ) {
			return null;
		}

		$requested = self::header_scope();

		if ( Scope::SITE === $requested ) {
			return null;
		}

		if ( Scope::NETWORK === $requested ) {
			return Scope::denied( Scope::NETWORK );
		}

		return ApiError::validation(
			'' === $requested ? 'rest_missing_scope' : 'rest_invalid_scope',
			'' === $requested
				? __( 'This request did not state which admin it was made from', 'durabl' )
				: __( 'The specified multisite request scope is not recognized', 'durabl' )
		);
	}

	/**
	 * Whether this request is about the whole installation rather than one blog of it —
	 * the same label {@see self::headers()} sends, read as a *view* instead of an
	 * attribution.
	 *
	 * The panel files a figure under the network or under one host, so the label also
	 * answers which figures a caller is asking for: a Network Admin screen asks about the
	 * bound zone, every host of it together, while a blog's own screen asks about that
	 * blog's host alone. {@see \Durabl\Plugin\Service\RemoteZoneService::analytics_zone_id()}
	 * is the consumer — it needs the distinction because the two views have different
	 * sources of record once a host is not served by the edge. Its local twin is
	 * {@see self::reads_network()}, which asks the same view of the plugin's own tables and
	 * states the two ways it has to be stricter.
	 *
	 * **False on single-site**, and not because the answer is `site`: there is no
	 * zone-wide view distinct from the one site's, so the question this exists to settle
	 * does not arise. Same reason {@see self::headers()} sends nothing there — one admin,
	 * one site, one zone.
	 */
	public static function acts_for_network(): bool {
		return is_multisite() && Scope::NETWORK === self::current();
	}

	/**
	 * Whether this request is **one blog's own**, the mirror of {@see self::acts_for_network()}
	 * and the same label read the same way — a *view*, never a permission.
	 *
	 * **Both are false on single-site**, and that is the useful part rather than an
	 * inconsistency: there is one site, one admin and one zone there, so neither view exists
	 * to be distinguished and a consumer keeps whatever it did before either existed. A
	 * consumer that narrowed on `! acts_for_network()` would quietly narrow single-site too.
	 *
	 * Read by {@see self::query()} — a blog is the only caller with a host to name — and by
	 * {@see \Durabl\Plugin\Service\AICrawlersService::crawl_domain()}, which answers a
	 * blog its own host instead of reading the zone every blog shares.
	 */
	public static function acts_for_site(): bool {
		return is_multisite() && Scope::SITE === self::current();
	}

	/**
	 * Whether a **local report** may read every blog of the network instead of the one
	 * serving the request — the same view as {@see self::acts_for_network()}, asked of our
	 * own tables and therefore asked more strictly.
	 *
	 * A Network Admin screen asks about the whole installation. Upstream that is answered
	 * by the zone ({@see \Durabl\Plugin\Service\RemoteZoneService::analytics_zone_id()}),
	 * which is why that resolver keeps reading it whatever one host's DNS is doing. Where
	 * the edge serves nothing the local tables are the source of record for exactly the same
	 * question, and one shared schema per network is what lets them answer it: the predicate
	 * is {@see \Durabl\Plugin\Repository\Query\BlogScope::report_where()}. The two
	 * resolvers are a pair — a network screen that read the zone remotely and the main site
	 * locally would report a different installation depending on where the traffic went.
	 *
	 * Two differences from {@see self::acts_for_network()}, both because this decides which
	 * **rows** a caller is handed rather than how a figure is filed upstream:
	 *
	 *  - **A missing label is never `network` here.** {@see self::current()}'s default is for
	 *    the callers with no admin behind them — the heartbeat, the CDN push, an applied
	 *    webhook, WP-CLI — and each of those genuinely acts for the installation. None of
	 *    them reads a report; if one ever does, it gets the blog it is running in, which is
	 *    the answer a fold or a trim would give in the same context.
	 *  - **The capability is re-checked.** {@see self::denied()} already refuses a `network`
	 *    label from a caller who may not act at that scope, so for anything arriving through
	 *    a route this changes nothing. It is what keeps the widening self-contained: a header
	 *    cannot be the only thing standing between a blog administrator and the network's
	 *    traffic.
	 *
	 * `is_multisite()` is asked first, and not only because single-site has nothing to widen:
	 * past it neither the header nor the capability is consulted, so a single-site read is
	 * byte-for-byte the one it was before.
	 */
	public static function reads_network(): bool {
		return is_multisite()
			&& Scope::NETWORK === self::requested_scope()
			&& Scope::permitted( Scope::NETWORK );
	}

	/**
	 * The scope this request acts at: `site` only when the admin that opened the screen
	 * said so, `network` otherwise.
	 *
	 * `network` is the default rather than a guess, and past {@see self::denied()} it is
	 * reachable by exactly one kind of caller: the ones with no admin behind them at all —
	 * the heartbeat tick, the CDN push, a webhook being applied, the license refresh after
	 * a checkout. Each acts for the whole installation, which is what the default claims.
	 * A request that came through a route and said nothing was already refused at the
	 * door, so it never gets this far.
	 */
	private static function current(): string {
		return Scope::SITE === self::requested_scope() ? Scope::SITE : Scope::NETWORK;
	}

	/**
	 * The label this call acts under: what {@see self::acting_as()} claimed, else the
	 * incoming request's own header; '' when neither says anything.
	 *
	 * A claim wins because code that states who it is acting for knows better than a
	 * header — which the callers that claim (a cron tick, WP-CLI) do not have in the
	 * first place. It can only ever narrow, so nothing here widens by claim.
	 */
	private static function requested_scope(): string {
		$claimed = end( self::$claimed );

		return false !== $claimed ? $claimed : self::header_scope();
	}

	/**
	 * The raw `X-TM-Scope` of the incoming request, lower-cased; '' when absent — the
	 * plugin's one read of that header.
	 *
	 * Sanitised where it is read; the result is then compared against two literals and
	 * is never stored, echoed or queried.
	 */
	private static function header_scope(): string {
		if ( ! isset( $_SERVER['HTTP_X_TM_SCOPE'] ) || ! is_string( $_SERVER['HTTP_X_TM_SCOPE'] ) ) {
			return '';
		}

		return strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_TM_SCOPE'] ) ) );
	}
}
