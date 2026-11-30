import { getCacheRulesList } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { useGatedQuery } from 'hooks/useGatedQuery';
import { buildPreviewCacheRules } from './previewCacheRules';

/**
 * The zone's whole rule list: the Rules tab's unfiltered read, which the Cache
 * headers tab's edge notices share rather than fetching again.
 */
export const ALL_CACHE_RULES = { filters: { search: '' } };

/**
 * `GET /caching/rules`. Shared by the Rules tab and the Page caching card's edge
 * notices. Locked: the query is disabled, so it serves sample rules through
 * `placeholderData` rather than an empty list (see `lib/premiumPreview`).
 *
 * @param {Object} params         `{ filters: { search } }`
 * @param {Object} [options]
 * @param {Object} [options.meta] query meta, e.g. `skipErrorBanner` for a reader
 *                                whose failure has its own surface
 */
export const useCacheRulesListQuery = ( params, { meta } = {} ) =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.cacheRulesList( params ),
		queryFn: () => getCacheRulesList( params ),
		preview: buildPreviewCacheRules,
		meta,
	} );
