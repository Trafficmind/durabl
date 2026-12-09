<?php

namespace Durabl\Plugin\Access;

use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Local, container-less source of truth for the installation's resolved
 * **capabilities** — both the vocabulary and the option-backed store the panel
 * populates.
 *
 * A capability is what the installation may do (`edge`, `cdn`, ...). It is not
 * what was sold: the panel sells add-ons (Trafficmind CDN, Edge Protection, Deep
 * File Inspection) and expands the bound ones into capabilities before they
 * reach the license, so which add-on grants what can change on the panel
 * without a plugin release. Nothing here may derive a capability from an add-on
 * key. The vocabulary is a wire contract shared with the panel:
 * `contract/plugin-entitlements/entitlements.json`, pinned by
 * `PluginEntitlementsContractTest` — do not rename a key without coordinating
 * both sides.
 *
 * There is no local tier flag — "paid" is simply whether the resolved set is
 * non-empty ({@see self::is_premium_current()}): every capability comes from a
 * live paid add-on. A local mirror of that decision would just be a second
 * source of truth.
 *
 * The set is populated by the license layer, not here: the hourly heartbeat and
 * the post-activation live pull both funnel writes through
 * {@see self::ingest_features()} (see {@see \Durabl\Plugin\Service\LicenseService}).
 * This class only owns the option, its validation, the per-request memo, and the
 * local gate reads the firewalls / scanner checks / REST controllers query.
 *
 * Reads are cached per request via {@see self::read_features()} and fail closed:
 * an empty/unknown set never unlocks anything.
 */
class FeaturesState {

	/** Connect a domain to the edge, and everything on the zone: Edge WAF, DDoS, traffic control, edge analytics, DNS. */
	public const EDGE = 'edge';
	/** Edge page caching (the zone's cache settings, rules and purge). */
	public const CACHING = 'caching';
	/** The zone's TLS settings and custom certificates. */
	public const SSL_TLS = 'ssl_tls';
	/**
	 * Tracked performance URLs: the pages the panel benchmarks once a day. Manual
	 * performance tests are free and need no capability.
	 */
	public const PERFORMANCE = 'performance';
	/** AI Bot Detection. Crawl Control is free. */
	public const AI_BOT_DETECTION = 'ai_bot_detection';
	/** The CDN file storage and asset link replacement. */
	public const CDN = 'cdn';
	/** The per-file detail of the remote (AI-assisted) analysis of files. */
	public const FILE_INSPECTION = 'file_inspection';
	/** The daily IP blacklist update; without it the list follows the free cadence. */
	public const THREAT_INTEL_DAILY = 'threat_intel_daily';
	/** The URL domain blocklist check and its downloadable hash set. */
	public const DOMAIN_BLOCKLIST = 'domain_blocklist';
	/** The site's domain reputation against every provider; without it only the free ones. */
	public const DOMAIN_REPUTATION = 'domain_reputation';
	/**
	 * The copy of the audit log the platform keeps for two years
	 * ({@see \Durabl\Plugin\Service\ActionLogsShipper}); without it the records stay on this site.
	 */
	public const AUDIT_LOG_HISTORY = 'audit_log_history';

	/** The whole vocabulary, sorted as the contract lists it. */
	public const ALL = array(
		self::AI_BOT_DETECTION,
		self::AUDIT_LOG_HISTORY,
		self::CACHING,
		self::CDN,
		self::DOMAIN_BLOCKLIST,
		self::DOMAIN_REPUTATION,
		self::EDGE,
		self::FILE_INSPECTION,
		self::PERFORMANCE,
		self::SSL_TLS,
		self::THREAT_INTEL_DAILY,
	);

	/**
	 * **Network-scoped** ({@see NetworkOptions}): entitlements are fed by the
	 * heartbeat, and a network runs one heartbeat, not one per blog. Kept
	 * per-blog, every subsite would read an empty set, {@see AccessGate} would
	 * report "no subscription" and premium features would silently switch off
	 * everywhere except the main site.
	 */
	public const OPTION_FEATURES = DURABL_PREFIX . 'features';

	/**
	 * Fired when keys that were in the resolved set are no longer in it — the
	 * downgrade signal. Payload: `string[]`, the keys that were lost.
	 *
	 * Gating alone is not enough on a downgrade. A feature that only *reads*
	 * needs nothing beyond the closed gate, but one that left local state
	 * switched on keeps acting on that state (CDN / cache URL rewriting kept
	 * pointing the public site at an edge the account no longer pays for), so
	 * that state has to be switched off and persisted. Handlers do that; see
	 * {@see \Durabl\Plugin\Service\FeatureTransitionService}, wired in
	 * `Plugin::init()`.
	 *
	 * Fired from here rather than from the license layer because this is the only
	 * place that knows both the previous and the new set — the callers upstream
	 * ({@see LicenseSnapshot::ingest()}, the heartbeat, the post-activation live
	 * pull) only hand over the panel's snapshot. So every path that can revoke a
	 * key fires it, and none of them has to remember to.
	 *
	 * Fires *after* the option and the memo are updated, so a handler reading
	 * {@see self::has_feature_current()} sees the post-downgrade truth.
	 */
	public const FEATURES_REVOKED_HOOK = DURABL_PREFIX . 'features_revoked';

	/**
	 * The mirror: keys that were **not** in the resolved set and now are. Payload:
	 * `string[]`, the keys that were gained.
	 *
	 * Needed for the same reason as the revoke signal, one step later. A key can
	 * only be *gained* here if the local set had lost it, which is the state where
	 * a stale "on" flag may still be sitting in the options — either because the
	 * revoke handler never ran (the site was already downgraded when it shipped, so
	 * the set has not changed since and the revoke hook can never fire for it) or
	 * because its write failed. Resuming rewriting against that stale flag is worse
	 * than not resuming: the CDN storage may have been reaped or gone unsynced
	 * through the lapse, so every asset URL would point at a host that no longer
	 * carries the file. The handler therefore switches the same flags off on the
	 * way back in — a no-op whenever the revoke side did its job, which is the
	 * normal case.
	 *
	 * Fires after the write, like its twin. Both can fire for one ingest (a plan
	 * switch that drops one add-on and adds another); a given key is in at most one
	 * of the two payloads.
	 */
	public const FEATURES_GRANTED_HOOK = DURABL_PREFIX . 'features_granted';

	/**
	 * Process-wide cache for the resolved feature key set.
	 *
	 * @var string[]|null
	 */
	private static $cached_features;

	/**
	 * The installation's resolved entitlement feature keys. Empty when not yet
	 * synced — fails closed rather than silently unlocking anything — and while the
	 * panel rejects the token ({@see self::granted_features()}).
	 *
	 * @return string[]
	 */
	public static function features(): array {
		return self::granted_features();
	}

	/**
	 * Single writer for {@see self::OPTION_FEATURES}, reached only through
	 * {@see LicenseSnapshot::ingest()} — which runs from the heartbeat path and
	 * from {@see \Durabl\Plugin\Service\LicenseService::refresh_license_snapshot()}.
	 * Validates on write: drops unknown keys ({@see self::ALL}) and duplicates,
	 * and skips the write when the set is unchanged.
	 *
	 * `null` means the panel omitted the field (transport gap, not "no
	 * entitlements") — stored set is left untouched. An explicit array (including
	 * `[]`) is the panel's authoritative snapshot and is written as-is.
	 *
	 * Announces anything the new set dropped via {@see self::FEATURES_REVOKED_HOOK}
	 * and anything it added via {@see self::FEATURES_GRANTED_HOOK}.
	 *
	 * @param mixed $features
	 */
	public static function ingest_features( $features ): void {
		if ( null === $features ) {
			return;
		}

		$clean = is_array( $features )
			? array_values( array_intersect( array_unique( array_map( 'strval', $features ) ), self::ALL ) )
			: array();

		$previous = self::read_features();
		if ( $previous === $clean ) {
			return;
		}

		// Autoloaded: read by the firewalls and scanner checks on every request.
		NetworkOptions::update( self::OPTION_FEATURES, $clean, true );
		self::$cached_features = $clean;

		self::announce_revoked( array_diff( $previous, $clean ) );
		self::announce_granted( array_diff( $clean, $previous ) );
	}

	/**
	 * Drop the resolved feature set because the panel says there are none — the ingest
	 * path ({@see LicenseSnapshot::ingest()} on an `activated:false` snapshot), which
	 * runs on every hourly heartbeat. A plain {@see NetworkOptions::delete()} for that
	 * reason: the writer that cleared it runs again next hour, so there is nothing for
	 * {@see NetworkOptions::purge()} to protect — see {@see self::purge_features()} for
	 * the case where a user asked for it.
	 *
	 * Clearing revokes everything that was held, so it announces the whole
	 * previous set via {@see self::FEATURES_REVOKED_HOOK} — a disconnect has to
	 * switch the same local state off as a plan downgrade does.
	 */
	public static function clear_features(): void {
		self::drop_features( false );
	}

	/**
	 * Drop it because the *user* did — disconnect
	 * ({@see \Durabl\Plugin\Service\TrafficmindService::revoke()}) or seat release
	 * ({@see \Durabl\Plugin\Service\LicenseService::deactivate_license()}), both
	 * through {@see LicenseSnapshot::purge()}.
	 *
	 * {@see NetworkOptions::purge()} rather than `delete()`: nothing rewrites entitlements
	 * while the site stays disconnected, so the main site's pre-conversion row has to go
	 * with the network value or the next version bump's copy-up unlocks every premium
	 * screen again.
	 */
	public static function purge_features(): void {
		self::drop_features( true );
	}

	/** The shared body of the two drops above — same announcement, different erasure. */
	private static function drop_features( bool $purge ): void {
		$previous = self::read_features();

		if ( $purge ) {
			NetworkOptions::purge( self::OPTION_FEATURES );
		} else {
			NetworkOptions::delete( self::OPTION_FEATURES );
		}
		self::$cached_features = null;

		self::announce_revoked( $previous );
	}

	/**
	 * Fire {@see self::FEATURES_REVOKED_HOOK} for a non-empty set of lost keys.
	 * Re-indexed because `array_diff()` preserves the original keys and the
	 * payload is documented as a plain list.
	 *
	 * @param string[] $lost
	 */
	private static function announce_revoked( array $lost ): void {
		if ( array() === $lost ) {
			return;
		}

		do_action( self::FEATURES_REVOKED_HOOK, array_values( $lost ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * Fire {@see self::FEATURES_GRANTED_HOOK} for a non-empty set of gained keys.
	 * Same re-indexing as its twin. Never fires from {@see self::clear_features()}
	 * — clearing can only take keys away.
	 *
	 * @param string[] $gained
	 */
	private static function announce_granted( array $gained ): void {
		if ( array() === $gained ) {
			return;
		}

		do_action( self::FEATURES_GRANTED_HOOK, array_values( $gained ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * Resolved feature key set, memoised per-request.
	 *
	 * @return string[]
	 */
	private static function read_features(): array {
		if ( null === self::$cached_features ) {
			$stored = NetworkOptions::get( self::OPTION_FEATURES, array() );

			self::$cached_features = is_array( $stored )
				? array_values( array_unique( array_map( 'strval', $stored ) ) )
				: array();
		}

		return self::$cached_features;
	}

	/**
	 * The set the gates read: the stored one, or none while the panel rejects the token
	 * ({@see InstallationTokenState::reconnect_required()}). A rejected token can never
	 * refresh the stored set, so without this it would keep every paid feature unlocked
	 * until a reconnect. Hidden rather than dropped: no hook fires and nothing is
	 * switched off, because a 401 may come from a panel incident, and the first accepted
	 * response clears the flag and restores access. The writers diff against
	 * {@see self::read_features()}, never this, so the announcements stay unchanged.
	 *
	 * @return string[]
	 */
	private static function granted_features(): array {
		return InstallationTokenState::reconnect_required() ? array() : self::read_features();
	}

	/**
	 * Whether the stored set holds any paid capability, even while the panel rejects the
	 * token. Not a gate: it is the "was premium" side of a transition check
	 * ({@see \Durabl\Plugin\Service\LicenseService::sync()}), so a site that only
	 * looked free while its token was rejected is not announced as newly activated.
	 */
	public static function is_premium_stored(): bool {
		return array() !== self::read_features();
	}

	/**
	 * Whether the stored set includes `$key`, even while the panel rejects the token.
	 * Not a gate: only {@see \Durabl\Plugin\Waf\OriginLock} reads it, so a 401 does not
	 * switch the lock off ({@see self::granted_features()}). Everything that unlocks a
	 * feature asks {@see self::has_feature_current()}.
	 */
	public static function has_stored_feature( string $key ): bool {
		return in_array( $key, self::read_features(), true );
	}

	/**
	 * Whether the installation holds any paid capability — a live subscription
	 * with at least one add-on. The single definition of "paid" for display (the
	 * status strip, the plan badge); a gate never asks it, it asks for the
	 * capability it sells ({@see self::has_feature_current()}).
	 */
	public static function is_premium_current(): bool {
		return array() !== self::granted_features();
	}

	/**
	 * Whether the resolved capability set includes `$key`. Same local-only,
	 * container-less read as {@see self::is_premium_current()}, parameterized —
	 * the single source of truth every gate uses.
	 */
	public static function has_feature_current( string $key ): bool {
		return in_array( $key, self::granted_features(), true );
	}

	/**
	 * Controller-facing gate: `null` when `$key` is unlocked, otherwise the
	 * **402** entitlement refusal a route handler (or
	 * {@see \Durabl\Plugin\Api\RestController::permission_callback()}) can
	 * return as-is. Centralizes what used to be per-controller ad hoc checks
	 * into one place — WP core surfaces a `WP_Error` returned from
	 * `permission_callback` verbatim (see `WP_REST_Server::dispatch()`), so this
	 * short-circuits before any remote panel call instead of round-tripping just
	 * to get the refusal back.
	 *
	 * 402, not 403: this is the one refusal nothing about the caller or the
	 * request is wrong for — the plan simply does not include it, and the admin
	 * UI answers it with an upsell rather than an error
	 * ({@see \Durabl\Plugin\Api\ApiError} for the taxonomy, `Api/CLAUDE.md`
	 * for why the two must not share a status).
	 */
	public static function require_feature_current( string $key ): ?\WP_Error {
		if ( self::has_feature_current( $key ) ) {
			return null;
		}

		return ApiError::entitlement(
			'feature_required',
			__( 'This feature is not included in your current subscription', 'durabl' ),
			$key
		);
	}

	/**
	 * Test seam: clears the per-request memo so a unit test that flips the
	 * option can re-read it without restarting the process.
	 */
	public static function reset_cache(): void {
		self::$cached_features = null;
	}
}
