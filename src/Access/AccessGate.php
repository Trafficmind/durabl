<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * The single, transparent map of the plugin's access tiers — one predicate per
 * tier. Every gate check across the plugin funnels through here so the tier a
 * call site needs is named, not re-derived from raw options.
 *
 * The ladder is strictly nested — each tier implies every tier above it, so
 * pick the NARROWEST one a call site actually needs:
 *
 *   | Tier             | Method           |
 *   |------------------|------------------|
 *   | 1 connected      | connected()      |
 *   | 2 subscribed     | subscribed()     |
 *   | 3 domain linked  | domain_linked()  |
 *   | 4 domain proxied | domain_proxied() |
 *   | + feature        | feature($key)    |
 *
 * The installation token is tier 1, the base: it links the install to an
 * account as the FREE tier and exists WITHOUT any subscription — account-scoped
 * remote features (notifications, remote scanner checks) gate on connected(),
 * never on a higher tier. `feature($key)` is an add-on modifier on top of the
 * ladder, not a rung of its own.
 *
 * Each method DELEGATES to the pre-existing single-source helper — this class
 * adds the tier map, not new check logic. Static + container-less (every
 * delegate is static or dependency-free) so it works from bootstrap contexts
 * too (WafKernel, Admin localization, firewalls).
 *
 * Two return shapes live here, split by call context, not by class:
 *   - Boolean predicates (above) — read from handler/service bodies to ask
 *     "is the site connected / subscribed / domain-linked / proxied / does it
 *     have feature X" as a plain fact.
 *   - Condition factories (`require_*`, e.g. {@see self::require_feature()})
 *     — built for {@see \Durabl\Plugin\Api\RestController::require_all()}:
 *     each returns a 0-arg callable yielding `true` (pass) or a `WP_Error`
 *     (fail — the framework surfaces it as that status). This is the only
 *     place in this otherwise-boolean, bootstrap-safe class that returns a
 *     WP/HTTP-shaped value instead of a bool — deliberate: every bootstrap
 *     caller (WafKernel, firewalls, Admin localization) only ever calls the
 *     boolean methods above, never a `require_*` factory, so the cost of that
 *     one asymmetry is contained to REST route registration.
 *
 * The `require_*` factories live here, not on `RestController` itself: each is
 * a pure function of one domain fact (e.g. the account's resolved feature
 * set), not controller behavior, and only some of the 33 controllers need any
 * given one — keeping them off the shared base class stops it from
 * accumulating domain vocabulary most controllers never touch. Adding a new
 * *kind* of check (e.g. a future `require_zone_connected()`) is one more
 * static method here; {@see \Durabl\Plugin\Api\RestController::require_all()}
 * and every existing route stay untouched.
 *
 * This class owns exactly one axis — what the account is entitled to. Reach
 * (may this user act beyond their own blog?) is a separate axis owned by
 * {@see Scope}, which projects itself into the same condition contract. A route
 * commonly carries one factory from each, composed in one list. Keep them
 * apart: merged, "this plan does not include it" and "you may not do this"
 * would become one indistinguishable answer — which is also why they answer with
 * different statuses, 402 and 403 ({@see \Durabl\Plugin\Api\ApiError}).
 */
final class AccessGate {

	/**
	 * Tier 1 — the install is connected to an account (installation token
	 * stored). The free tier: true with no subscription and no bound domain.
	 * Delegates to {@see InstallationTokenState::has_token()}.
	 */
	public static function connected(): bool {
		return InstallationTokenState::has_token();
	}

	/**
	 * Tier 2 — connected AND a live subscription grants at least one capability.
	 * Delegates to {@see FeaturesState::is_premium_current()}; the token
	 * precondition is spelled out so the ladder stays nested even though
	 * capabilities are only ever resolved while connected.
	 *
	 * "Has any paid add-on" says nothing about *which* one, so it is a display
	 * fact, not a gate: a paid feature asks {@see self::feature()} for the
	 * capability that sells it, which is what lets the panel move a feature
	 * between add-ons without a plugin release.
	 */
	public static function subscribed(): bool {
		return self::connected() && FeaturesState::is_premium_current();
	}

	/**
	 * Tier 3 — connected, entitled to the edge ({@see FeaturesState::EDGE}) AND a
	 * zone is bound (a domain id is stored): the plugin may talk to the platform
	 * per zone, and every domain-tied feature is live.
	 *
	 * The single definition of the domain gate — `token + edge + zone id`,
	 * composed here once from {@see self::connected()}, the edge capability and a
	 * stored zone id ({@see DomainState::zone_id()}, its single option owner).
	 * Still nested under {@see self::subscribed()}: holding a capability is having
	 * a paid add-on.
	 * `RemoteZoneService::zone_id()` delegates its gate back up to this method
	 * rather than re-listing the conditions, and every "is the domain usable"
	 * call site across services/controllers calls this method directly — there
	 * are no per-service `is_registered()` wrappers.
	 *
	 * The stored domain id is deliberately NOT cleared when a subscription lapses
	 * (so renewing just resumes), but this gate reads false meanwhile: losing the
	 * edge capability disables everything tied to the domain until it returns —
	 * and with it the local request path stands back up
	 * ({@see self::domain_proxied()}).
	 */
	public static function domain_linked(): bool {
		return self::connected() && self::feature( FeaturesState::EDGE ) && '' !== DomainState::zone_id();
	}

	/**
	 * Tier 4 — domain-linked AND traffic is actually flowing through the edge
	 * ({@see DomainState::STATUS_ASSIGNED}). Plugin-local: it gates the local
	 * request path (WAF pipeline, RUM beacon) whose work becomes redundant once
	 * the edge serves the site. The leading {@see self::domain_linked()} makes
	 * the "same as domain_linked, but the edge is now live" relationship explicit
	 * — {@see DomainState::is_proxied()} already re-gates on it, so the check is
	 * transparency, not new logic.
	 */
	public static function domain_proxied(): bool {
		return self::domain_linked() && DomainState::is_proxied();
	}

	/**
	 * Capability gate — the resolved set includes `$key` (a
	 * {@see FeaturesState} constant). A modifier, not a standalone tier: a zone
	 * feature (caching, ssl_tls, ai_bot_detection) also needs the zone, so its
	 * callers pair this with {@see self::domain_linked()}; a zone-less one (cdn,
	 * file_inspection) stands alone. Delegates to
	 * {@see FeaturesState::has_feature_current()}.
	 */
	public static function feature( string $key ): bool {
		return FeaturesState::has_feature_current( $key );
	}

	/**
	 * Condition factory for {@see \Durabl\Plugin\Api\RestController::require_all()}:
	 * the resolved feature set includes `$key`. Returns a 0-arg callable → `true`
	 * (pass) | `WP_Error` (402 `feature_required`). The boolean counterpart is
	 * {@see self::feature()}; this is its REST-permission projection, delegating
	 * the error itself to {@see FeaturesState::require_feature_current()}.
	 *
	 * @return callable(): (true|\WP_Error)
	 */
	public static function require_feature( string $key ): callable {
		return static function () use ( $key ) {
			return FeaturesState::require_feature_current( $key ) ?? true;
		};
	}

	/**
	 * {@see self::require_feature()} relaxed for a **read of the bound zone's own
	 * data**: passes whatever the plan while a zone id is stored
	 * ({@see DomainState::zone_bound()}), and otherwise answers exactly as
	 * `require_feature( $key )` does — so a never-bound, unsubscribed install still
	 * gets the 402 upsell rather than a 409.
	 *
	 * It exists for one situation: a lapsed subscription leaves the zone — and the
	 * nameservers delegated to it — answering for the operator's domain, and the
	 * records that resolve the site are what the operator needs before moving away. Only
	 * `GET /dns/records` carries it; every write, the import and the analytics stay on
	 * `require_feature()`. The panel serves that read to a lapsed installation too; should
	 * it refuse, the refusal reaches the client through `ApiError::from_upstream()` as
	 * kind `rejected` with the panel's own status — a zone-access refusal, never an
	 * entitlement upsell — and an outage keeps its 502
	 * ({@see \Durabl\Plugin\Service\DnsService::list_records()}).
	 *
	 * @return callable(): (true|\WP_Error)
	 */
	public static function require_feature_or_bound_zone( string $key ): callable {
		return static function () use ( $key ) {
			return DomainState::zone_bound() ? true : ( FeaturesState::require_feature_current( $key ) ?? true );
		};
	}

	/**
	 * `$key` is unlocked, or no domain is linked — a read with a local fallback
	 * answers from this site's own tables until the domain is linked, and those
	 * are free whatever the plan. Only the edge's answer is sold: once the domain
	 * is linked, `$key` is required. Keyed on the domain rather than on "has any
	 * subscription", so buying an unrelated add-on never takes the local read away.
	 */
	public static function feature_or_local( string $key ): bool {
		return ! self::domain_linked() || self::feature( $key );
	}

	/**
	 * Condition factory: the REST-permission projection of
	 * {@see self::feature_or_local()}, answering the same 402
	 * `feature_required` as {@see self::require_feature()} when it refuses.
	 *
	 * @return callable(): (true|\WP_Error)
	 */
	public static function require_feature_or_local( string $key ): callable {
		return static function () use ( $key ) {
			return self::domain_linked()
				? ( FeaturesState::require_feature_current( $key ) ?? true )
				: true;
		};
	}
}
