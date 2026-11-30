import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getCacheRule,
	createCacheRule,
	editCacheRule,
	deleteCacheRule,
	toggleCacheRuleEnabled,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
import { useGatedQuery } from 'hooks/useGatedQuery';
import { toggleCacheRuleCacheOptions } from './toggleCacheRuleCache';

// The rule list is shared with the Page caching card, so it lives at the page
// root: `../../hooks/useCacheRulesListQuery`. A locked page can't open the edit
// drawer, so the single-rule query has no preview of its own.
export const useCacheRuleQuery = ( ruleId ) =>
	useGatedQuery( 'caching', {
		queryKey: queryKeys.cacheRule( ruleId ),
		queryFn: () => getCacheRule( { ruleId } ),
		enabled: !! ruleId,
		// The edit drawer reports this read itself, with a Retry — the page
		// banner behind it would print the same failure a second time.
		meta: { skipErrorBanner: true },
	} );

export const useCreateCacheRuleMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => createCacheRule( payload ),
		meta: { successToast: __( 'Cache rule created' ) },
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.cacheRulesAll() } ),
	} );
};

export const useEditCacheRuleMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => editCacheRule( payload ),
		meta: { successToast: __( 'Cache rule saved' ) },
		onSuccess: ( _, { ruleId } ) => {
			qc.invalidateQueries( { queryKey: queryKeys.cacheRulesAll() } );
			qc.invalidateQueries( { queryKey: queryKeys.cacheRule( ruleId ) } );
		},
	} );
};

export const useDeleteCacheRuleMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => deleteCacheRule( payload ),
		meta: { successToast: __( 'Cache rule deleted' ) },
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.cacheRulesAll() } ),
	} );
};

/**
 * The optimistic flip lives in the query cache (`toggleCacheRuleCache`), not in
 * the list component: a local override is never cleared by a refetch, so the
 * row would keep showing the last value this session chose instead of the
 * server's.
 */
export const useToggleCacheRuleMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => toggleCacheRuleEnabled( payload ),
		...toggleCacheRuleCacheOptions( qc, queryKeys.cacheRulesAll() ),
	} );
};
