<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's single ingestion boundary for the panel's per-installation
 * license object.
 *
 * The panel resolves that object once, and the three local stores it feeds —
 * {@see FeaturesState} (gating keys), {@see PlanSnapshot} (display names) and
 * {@see SubscriptionState} (lifecycle) — are always reconciled together from one
 * response, so they can never drift apart. A fourth, {@see SubscriptionStanding}
 * (a scheduled end, another account's key), only the account view writes; the
 * licence object drops it when it names another subscription. Owns no option itself.
 *
 * **Two routes, one producer.** The panel resolves this object with the same call
 * for `POST /plugin/v1/heartbeat`, where it arrives nested under `license`, and for
 * `GET /plugin/v1/license`. So the hourly tick already carries the authoritative
 * snapshot, and the dedicated route is only the fallback that contract asks for —
 * taken when the object is absent, which covers both a panel that could not
 * resolve one and a panel build predating the field. {@see self::ingest()}'s
 * return value is what decides between the two, so the rules for a usable
 * snapshot stay in the module that owns them.
 *
 * Whichever route it came from, the license object is the only trusted source of
 * the entitlement set — the entry point below documents why a features list from
 * anywhere else can name a plan the site no longer has.
 *
 * {@see self::ingest_account_view()} is the one other entry point, for the live
 * account payload, and it writes only the stores that payload can be trusted on
 * (subscription lifecycle, plan label, standing). Both live here so all four
 * options keep a single writing module.
 *
 * Because the lifecycle arrives with the entitlements, global admin UI reads the
 * current subscription status from local options instead of calling the
 * account-wide subscriptions route on every page load.
 *
 * Two levels of "nothing here", deliberately distinct:
 * - an omitted object (`null`) means the panel could not resolve it, so every
 *   store keeps its last known value;
 * - an explicit `activated:false` is authoritative and clears all four.
 */
class LicenseSnapshot {

	/**
	 * Reconcile one complete per-installation license snapshot.
	 *
	 * Every list in the payload is emitted by the panel even when empty (see the
	 * `WPLicenseResponse` contract), so an explicit `[]` legitimately revokes and
	 * only a genuinely absent field preserves — which is why an unresolvable
	 * snapshot is omitted as a whole rather than field by field.
	 *
	 * The return value is a control signal, not a courtesy: an early return added
	 * here has to keep reporting whether a snapshot was applied, or the heartbeat
	 * tick will silently either skip its fallback or pay for the same snapshot twice.
	 *
	 * @param mixed $snapshot Unwrapped `license` object, from GET /license or from the
	 *                        heartbeat response — same producer, same shape.
	 * @return bool True when an authoritative snapshot was applied, `activated:false`
	 *              included: clearing the four stores is applying one. False when the
	 *              payload says nothing about this installation and nothing was written.
	 */
	public static function ingest( $snapshot ): bool {
		if ( ! is_array( $snapshot ) || ! is_bool( $snapshot['activated'] ?? null ) ) {
			return false;
		}

		if ( false === $snapshot['activated'] ) {
			self::clear();
			return true;
		}

		// Each store validates its own slice, so a malformed lifecycle block
		// can't hold back a legitimate entitlement refresh (or vice versa). The
		// whole object is handed to SubscriptionState rather than a picked-out
		// pair, so a lifecycle field the panel adds (`trial_ends_at` was the last)
		// needs no second edit here — that store decides what it trusts.
		FeaturesState::ingest_features( $snapshot['features'] ?? null );
		PlanSnapshot::ingest( $snapshot['feature_names'] ?? null );
		SubscriptionState::ingest( $snapshot );
		// The account view's standing describes one subscription; a licence
		// naming another one retires it ({@see SubscriptionStanding}).
		SubscriptionStanding::forget_unless( $snapshot['subscription_uuid'] ?? null );

		return true;
	}

	/**
	 * Reconcile the stores the **account view** can legitimately speak for.
	 *
	 * `GET /license/subscriptions` is a live panel call, so it holds the freshest
	 * statement about this site's binding — the heartbeat snapshot the global
	 * notices read can be up to an hour older.
	 *
	 * Deliberately not routed through {@see self::ingest()}: an activation's
	 * `addons` list is the *pool's* inventory, which the panel keeps populated
	 * on a dead subscription (the license object correctly reports none there),
	 * so handing it to {@see FeaturesState} would unlock a canceled plan.
	 * Entitlements keep exactly one source — the license object.
	 *
	 * That same mismatch is why the plan label is taken only from a **live**
	 * activation: `PlanSnapshot` holds the display names of what is unlocked here,
	 * and nothing is unlocked when the binding is not live, so a lapsed one has to
	 * write the empty set the license object would. Otherwise the two writers of
	 * that option disagree on a canceled binding — the heartbeat clearing it, this
	 * path putting the pool's names back — and the plan label the offline card
	 * shows would be one the site no longer has. Gated on `is_live` rather than on
	 * a status list for the usual reason: it is the panel's one lever, so a status
	 * leaving the live set there takes the label with it, with no second edit here.
	 * A malformed or absent `is_live` therefore clears the label, matching how
	 * {@see SubscriptionState::ingest()} treats the very same payload.
	 *
	 * @param array<string, mixed>|null $activation The `is_current_site` entry of
	 *                                              `active_licenses`, or null when
	 *                                              this site holds no seat.
	 */
	public static function ingest_account_view( ?array $activation ): void {
		if ( null === $activation ) {
			// No binding for this site — an expiry notice must not outlive it.
			PlanSnapshot::ingest( array() );
			SubscriptionState::clear();
			SubscriptionStanding::clear();
			return;
		}

		$names = true === ( $activation['is_live'] ?? null )
			? self::feature_names( $activation['addons'] ?? null )
			: array();

		PlanSnapshot::ingest( $names );
		SubscriptionState::ingest( $activation );
		// What only the account view knows: a scheduled end, and whose
		// subscription it is (the account's own or another account's key).
		SubscriptionStanding::ingest( $activation );
	}

	/**
	 * Display names out of the account view's `{key, name}` add-on list — the
	 * flat shape {@see PlanSnapshot} takes.
	 *
	 * @param mixed $features Raw `addons` off an activation entry.
	 * @return string[]
	 */
	private static function feature_names( $features ): array {
		$names = array();

		foreach ( is_array( $features ) ? $features : array() as $feature ) {
			if ( is_array( $feature ) && isset( $feature['name'] ) ) {
				$names[] = $feature['name'];
			}
		}

		return $names;
	}

	/**
	 * Clear every value derived from the remote license because the panel said the
	 * license is gone — {@see self::ingest()}'s `activated:false` branch, which runs on
	 * every hourly heartbeat ({@see \Durabl\Plugin\Plugin::handle_heartbeat()} →
	 * `refresh_license_snapshot()`) and on the `subscription.features_changed` webhook.
	 *
	 * Plain deletes throughout, which is the whole reason this is a separate method from
	 * {@see self::purge()}: this is one step of an ongoing sync, so the writer that
	 * cleared the four keys runs again next hour and a resurrected row corrects itself —
	 * paying `NetworkOptions::purge()`'s extra main-site `switch_to_blog()` + DELETE per
	 * tick would buy nothing.
	 */
	public static function clear(): void {
		FeaturesState::clear_features();
		PlanSnapshot::clear();
		SubscriptionState::clear();
		SubscriptionStanding::clear();
	}

	/**
	 * Clear the same four values because the *user* did — seat release
	 * ({@see \Durabl\Plugin\Service\LicenseService::deactivate_license()})
	 * or disconnect
	 * ({@see \Durabl\Plugin\Service\TrafficmindService::revoke()}), so a
	 * demoted or disconnected site fails closed immediately instead of waiting
	 * for the next heartbeat.
	 *
	 * {@see NetworkOptions::purge()} throughout: nothing rewrites these while the site
	 * stays disconnected, so the main site's pre-conversion rows have to go with the
	 * network values or the next version bump's copy-up restores the entitlements the
	 * user just gave up.
	 */
	public static function purge(): void {
		FeaturesState::purge_features();
		PlanSnapshot::purge();
		SubscriptionState::purge();
		SubscriptionStanding::purge();
	}
}
