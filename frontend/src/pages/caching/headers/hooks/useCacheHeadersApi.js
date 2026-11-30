import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getCacheHeaders,
	updateCacheHeaders,
	ensureCacheHeadersEdgeRule,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

/**
 * `GET /cache-headers`. The local read stays available after a downgrade so an
 * existing Page caching setting can still be inspected and switched off.
 */
export const useCacheHeadersQuery = () =>
	useQuery( {
		queryKey: queryKeys.cacheHeaders(),
		queryFn: getCacheHeaders,
	} );

/**
 * `PUT /cache-headers` (partial). The response is the full read, so it becomes
 * the cached answer directly.
 */
export const useUpdateCacheHeadersMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( data ) => updateCacheHeaders( data ),
		onSuccess: ( data ) =>
			qc.setQueryData( queryKeys.cacheHeaders(), data ),
	} );
};

/** `POST /cache-headers/edge-rule`, then re-read the recorded id and the rules. */
export const useEnsureEdgeRuleMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: () => ensureCacheHeadersEdgeRule(),
		meta: { successToast: __( 'Edge cache rule is on' ) },
		onSuccess: () => {
			qc.invalidateQueries( { queryKey: queryKeys.cacheHeaders() } );
			qc.invalidateQueries( { queryKey: queryKeys.cacheRulesAll() } );
		},
	} );
};
