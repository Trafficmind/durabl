import { useQuery } from '@tanstack/react-query';
import { getAddons } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { addonFor } from 'lib/addons';
import { canManageNetwork } from 'lib/networkScope';

// The backend caches the catalog for hours; an admin session does not need it
// fresher than this.
const STALE_MS = 60 * 60 * 1000;

/**
 * The panel's add-on catalog (`lib/addons`). Only fetched for an administrator
 * who manages the network: upgrade offers are shown to nobody else, since the
 * subscription is bought once for every site.
 *
 * @return {Array<Object>} The catalog entries, empty until loaded.
 */
export const useAddonCatalog = () => {
	const enabled = canManageNetwork();
	const query = useQuery( {
		queryKey: queryKeys.addonCatalog(),
		queryFn: getAddons,
		enabled,
		staleTime: STALE_MS,
		select: ( data ) =>
			Array.isArray( data?.addons ) ? data.addons : [],
	} );
	return query.data ?? [];
};

/**
 * The add-on that grants `capability`, or null.
 *
 * @param {string|null} capability A `FeatureKeys` value.
 * @return {Object|null} The catalog entry.
 */
export const useAddonFor = ( capability ) =>
	addonFor( useAddonCatalog(), capability );
