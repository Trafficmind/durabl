import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getSortQueryRowStatus,
	getCachingLevelType,
	getBrowserCacheTtl,
	setSortQueryRowStatus,
	setCachingLevelType,
	setBrowserCacheTtl,
	purgeCache,
	getCacheState,
	setCacheEnabled,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
import { useGatedQuery } from 'hooks/useGatedQuery';

export const useSortQueryRowQuery = () =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.cacheSortQuery(),
		queryFn: getSortQueryRowStatus,
	} );

export const useCachingLevelQuery = () =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.cachingLevel(),
		queryFn: getCachingLevelType,
	} );

export const useBrowserCacheTtlQuery = () =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.browserCacheTtl(),
		queryFn: getBrowserCacheTtl,
	} );

/**
 * Static-asset rewrite state — `{ enabled, cache_domain }` off
 * `GET /domain-settings/cache`. Flat payload (a local option read), unlike the
 * Go-proxied cache endpoints above which nest theirs under `data`.
 * `cache_domain` is seeded by the backend on domain registration and is what
 * makes the toggle operable at all.
 */
export const useCacheStateQuery = () =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.cacheState(),
		queryFn: getCacheState,
	} );

export const useSetCacheEnabledMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( enabled ) => setCacheEnabled( enabled ),
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.cacheState() } ),
	} );
};

export const useSetSortQueryRowMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( params ) => setSortQueryRowStatus( params ),
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.cacheSortQuery() } ),
	} );
};

export const useSetCachingLevelMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( params ) => setCachingLevelType( params ),
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.cachingLevel() } ),
	} );
};

export const useSetBrowserCacheTtlMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( params ) => setBrowserCacheTtl( params ),
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.browserCacheTtl() } ),
	} );
};

export const usePurgeCacheMutation = () =>
	useMutation( {
		mutationFn: ( params ) => purgeCache( params ),
		meta: { successToast: __( 'Cache purged' ) },
	} );
