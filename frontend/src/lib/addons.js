/**
 * Upgrade offers, named from the panel's add-on catalog (`GET /license/addons`).
 *
 * The plugin gates on capabilities (`lib/featureKeys`) and never knows which
 * add-on grants one: that is the panel's to decide and may change without a
 * plugin release, so the catalog is the only place an offer takes the add-on's
 * name and key from. Without it (not connected, panel unreachable) an offer
 * stays the generic upgrade.
 */

/**
 * The add-on to offer for `capability`: among the catalog entries granting it,
 * the one that includes no other match (Trafficmind CDN rather than Edge
 * Protection for `cdn`), and the cheapest among those. Null when nothing in the
 * catalog grants it.
 *
 * @param {Array<Object>} catalog    `addons` from `GET /license/addons`.
 * @param {string|null}   capability A `FeatureKeys` value.
 * @return {Object|null} The catalog entry.
 */
export const addonFor = ( catalog, capability ) => {
	if ( ! capability || ! Array.isArray( catalog ) ) {
		return null;
	}
	const granting = catalog.filter( ( addon ) =>
		( addon.capabilities ?? [] ).includes( capability )
	);
	if ( ! granting.length ) {
		return null;
	}
	const keys = granting.map( ( addon ) => addon.key );
	const smallest = granting.filter(
		( addon ) =>
			! ( addon.includes ?? [] ).some( ( key ) => keys.includes( key ) )
	);
	const candidates = smallest.length ? smallest : granting;
	return candidates.reduce( ( best, addon ) =>
		( addon.price ?? 0 ) < ( best.price ?? 0 ) ? addon : best
	);
};
