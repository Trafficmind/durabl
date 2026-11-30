import { useMutation, useQueryClient } from '@tanstack/react-query';
import { setOwaspRuleEnabled, setOwaspRulesEnabled } from '@api';
import { queryKeys } from 'lib/queryKeys';

// Shared with the Vulnerability Scanner header, so it lives in `hooks/`.
export { useOwaspRulesQuery } from '../../../../hooks/useOwaspRules';
// Shared with the Dashboard's Top Attacks Blocked card, so it lives in `hooks/`.
export { useOwaspGroupsQuery } from '../../../../hooks/useOwaspGroups';

export const useSetOwaspRuleEnabledMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { id, enabled } ) => setOwaspRuleEnabled( id, enabled ),
		onMutate: async ( { id, enabled } ) => {
			await queryClient.cancelQueries( {
				queryKey: queryKeys.owaspRules( {} ),
			} );
			const snapshot = queryClient.getQueryData(
				queryKeys.owaspRules( {} )
			);
			queryClient.setQueryData( queryKeys.owaspRules( {} ), ( prev ) => {
				if ( ! Array.isArray( prev ) ) {
					return prev;
				}
				return prev.map( ( r ) =>
					String( r.rule_id ) === String( id ) ? { ...r, enabled } : r
				);
			} );
			return { snapshot };
		},
		onError: ( _err, _vars, context ) => {
			if ( context?.snapshot !== undefined ) {
				queryClient.setQueryData(
					queryKeys.owaspRules( {} ),
					context.snapshot
				);
			}
		},
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.owaspRulesAll(),
			} );
		},
	} );
};

export const useSetOwaspRulesEnabledMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { ruleIds, enabled } ) =>
			setOwaspRulesEnabled( ruleIds, enabled ),
		onMutate: async ( { ruleIds, enabled } ) => {
			await queryClient.cancelQueries( {
				queryKey: queryKeys.owaspRules( {} ),
			} );
			const snapshot = queryClient.getQueryData(
				queryKeys.owaspRules( {} )
			);
			const idSet = new Set( ruleIds.map( String ) );
			queryClient.setQueryData( queryKeys.owaspRules( {} ), ( prev ) => {
				if ( ! Array.isArray( prev ) ) {
					return prev;
				}
				return prev.map( ( r ) =>
					idSet.has( String( r.rule_id ) ) ? { ...r, enabled } : r
				);
			} );
			return { snapshot };
		},
		onError: ( _err, _vars, context ) => {
			if ( context?.snapshot !== undefined ) {
				queryClient.setQueryData(
					queryKeys.owaspRules( {} ),
					context.snapshot
				);
			}
		},
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.owaspRulesAll(),
			} );
		},
	} );
};
