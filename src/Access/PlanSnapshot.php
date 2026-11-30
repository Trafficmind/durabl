<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Presentation-only cache of the current binding's entitlement feature display
 * names (e.g. `["Core", "Crawl Control"]`), populated by the heartbeat alongside
 * {@see FeaturesState}. It exists so the General tab's subscription card can show
 * a real plan label even when the account API is unreachable: `is_premium`
 * survives an outage (bootstrap-seeded, heartbeat-refreshed), and this lets the
 * degraded fallback card name the plan instead of collapsing to a generic label.
 *
 * Deliberately separate from {@see FeaturesState}: that store holds the stable
 * feature *keys* and is the fail-closed source of truth for gating. Names are
 * free-form, panel-owned display strings that must never gate anything — mixing
 * them into the gating store would blur that boundary. Nothing reads this for
 * access decisions.
 *
 * Cleared on seat release and disconnect through {@see LicenseSnapshot::purge()}, and on
 * a panel-reported revoke through {@see LicenseSnapshot::clear()}.
 */
class PlanSnapshot {

	/**
	 * **Network-scoped** ({@see NetworkOptions}): written from the heartbeat
	 * response alongside {@see FeaturesState}, so it follows the same scope.
	 */
	public const OPTION_PLAN_FEATURES = DURABL_PREFIX . 'plan_features';

	/** Defensive bounds on the panel-supplied list so the option can't balloon. */
	private const MAX_NAMES       = 20;
	private const MAX_NAME_LENGTH = 100;

	/**
	 * Process-wide cache for the resolved display names.
	 *
	 * @var string[]|null
	 */
	private static $cached_names;

	/**
	 * The current binding's entitlement feature display names, or an empty array
	 * when unknown (never synced, no bound seat, or a non-live subscription).
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return self::read_names();
	}

	/**
	 * Reached only through {@see LicenseSnapshot} — from `ingest()`, which runs on
	 * the heartbeat ({@see \Durabl\Plugin\Plugin::handle_heartbeat()}) and the
	 * live pull after a lifecycle mutation
	 * ({@see \Durabl\Plugin\Service\LicenseService::refresh_license_snapshot()}),
	 * or from `ingest_account_view()` on every account-screen load.
	 * `null` means the panel omitted the field because it could not resolve the
	 * snapshot — the stored set is left untouched. An explicit array (including `[]`,
	 * which the panel emits for a lapsed or unbound seat) is written as-is after
	 * sanitising to bounded, non-empty strings.
	 *
	 * @param mixed $names
	 */
	public static function ingest( $names ): void {
		if ( null === $names ) {
			return;
		}

		$clean = array();
		if ( is_array( $names ) ) {
			foreach ( $names as $name ) {
				if ( ! is_scalar( $name ) ) {
					continue;
				}
				$trimmed = trim( (string) $name );
				if ( '' === $trimmed ) {
					continue;
				}
				$clean[] = mb_substr( $trimmed, 0, self::MAX_NAME_LENGTH );
				if ( count( $clean ) >= self::MAX_NAMES ) {
					break;
				}
			}
		}

		if ( self::read_names() === $clean ) {
			return;
		}

		NetworkOptions::update( self::OPTION_PLAN_FEATURES, $clean, true );
		self::$cached_names = $clean;
	}

	/**
	 * Drop the cached names because the panel says there is no live binding — the ingest
	 * path ({@see LicenseSnapshot::ingest()} on an `activated:false` snapshot), which runs
	 * on every hourly heartbeat, so a plain {@see NetworkOptions::delete()}: next hour's
	 * tick clears it again if it is somehow back.
	 */
	public static function clear(): void {
		NetworkOptions::delete( self::OPTION_PLAN_FEATURES );
		self::$cached_names = null;
	}

	/**
	 * Drop them because the *user* did — seat release
	 * ({@see \Durabl\Plugin\Service\LicenseService::deactivate_license()}) or
	 * disconnect ({@see \Durabl\Plugin\Service\TrafficmindService}) through
	 * {@see LicenseSnapshot::purge()}, so a demoted/disconnected site drops its stale plan
	 * label for good rather than having it copied back up by the next version bump
	 * ({@see NetworkOptions::purge()}).
	 */
	public static function purge(): void {
		NetworkOptions::purge( self::OPTION_PLAN_FEATURES );
		self::$cached_names = null;
	}

	/**
	 * Resolved display names, memoised per-request.
	 *
	 * @return string[]
	 */
	private static function read_names(): array {
		if ( null === self::$cached_names ) {
			$stored = NetworkOptions::get( self::OPTION_PLAN_FEATURES, array() );

			self::$cached_names = is_array( $stored )
				? array_values( array_map( 'strval', $stored ) )
				: array();
		}

		return self::$cached_names;
	}

	/**
	 * Test seam: clears the per-request memo so a unit test that flips the option
	 * can re-read it without restarting the process.
	 */
	public static function reset_cache(): void {
		self::$cached_names = null;
	}
}
