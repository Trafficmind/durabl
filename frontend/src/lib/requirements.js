/**
 * Access requirements — the frontend mirror of the backend's `RestController`
 * conditions (`require_all()` + `feature()`). A *requirement* is a factory
 * returning a predicate `(ctx) => null | { reason }`: `null` means satisfied,
 * otherwise a denial `reason` the `UpgradePremiumButton` maps to a CTA. `ctx`
 * exposes the resolved license (`hasFeature( key )`).
 *
 * A page declares an ordered list of these (see `lib/pageGates`) and
 * `useGate()` evaluates them. Adding a new kind of check is one more factory
 * here — `useGate`, `UpgradePremiumButton`, and `DisabledFieldset` never change.
 */

/**
 * Require the account's capability set to include `key`. Denial reason mirrors
 * the backend's two states: `needsFeature` (a paid add-on is held, but not one
 * granting this capability) vs `needsSubscription` (no paid add-on at all). The
 * denial also names the `capability`, so the upgrade offer can name the add-on
 * that grants it (`hooks/useAddonCatalog`).
 *
 * @param key One of `FeatureKeys` (`lib/featureKeys`).
 */
export const feature = ( key ) => ( ctx ) =>
	ctx.hasFeature( key )
		? null
		: {
				reason: ctx.isPaid() ? 'needsFeature' : 'needsSubscription',
				capability: key,
		  };

/**
 * Future seam (not built — no consumer yet): require the site's domain to be
 * connected. Mirrors the planned backend `zone_connected()` condition. When a
 * page needs it, implement it here returning `{ reason: 'needsConnection' }`
 * and add that reason's copy to the relevant `PAGE_GATES` entries — nothing
 * else changes.
 *
 * export const zoneConnected = () => ( ctx ) =>
 *     ctx.zoneConnected ? null : { reason: 'needsConnection' };
 */
