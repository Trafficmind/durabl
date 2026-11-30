import {
	getCachePerformanceStatistics,
	getContentTypeCacheStatistics,
	getDynamicCacheStatistics,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { useGatedQuery } from 'hooks/useGatedQuery';
import {
	buildPreviewCachePerformance,
	buildPreviewCacheContentType,
	buildPreviewCacheDynamic,
} from './previewCacheOverview';

/**
 * Data layer for the Cache Overview tab — TanStack query wrappers grouped by area.
 *
 * While the page is locked every query is disabled, so each one hands its
 * consumers a sample payload through `placeholderData` instead of leaving the
 * cards zeroed (see `lib/premiumPreview`). `placeholderData` never reaches the
 * query cache, so the fixture cannot survive into real data after an upgrade.
 *
 * A bound zone the edge serves for no site answers `edge_state: not_proxied`
 * (`CachingService::EDGE_NOT_PROXIED`): `select` turns it into an empty payload
 * flagged `notProxied`, which the cards read through `dataUnavailable` and
 * `dataAnswered`: each shows "Data unavailable" with its controls hidden, under
 * the page's domain setup notice. The preview never carries it.
 */

// Mirrors `CachingService::EDGE_NOT_PROXIED`.
const EDGE_NOT_PROXIED = 'not_proxied';

const notProxiedAs = ( empty ) => ( response ) =>
	response?.data?.edge_state === EDGE_NOT_PROXIED
		? { data: empty, notProxied: true }
		: response;

export const useCachePerformanceQuery = ( params ) =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.cachePerformance( params ),
		queryFn: () => getCachePerformanceStatistics( params ),
		select: notProxiedAs( {} ),
		preview: () => buildPreviewCachePerformance( params?.period ),
	} );

export const useCacheContentTypeQuery = ( params ) =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.cacheContentType( params ),
		queryFn: () => getContentTypeCacheStatistics( params ),
		select: notProxiedAs( [] ),
		preview: () => buildPreviewCacheContentType( params?.period ),
	} );

export const useCacheDynamicQuery = ( params ) =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.cacheDynamic( params ),
		queryFn: () => getDynamicCacheStatistics( params ),
		select: notProxiedAs( [] ),
		preview: () => buildPreviewCacheDynamic( params?.period ),
	} );
