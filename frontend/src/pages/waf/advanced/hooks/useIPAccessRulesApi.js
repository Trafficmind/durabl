import {
	useQuery,
	useMutation,
	useQueryClient,
	keepPreviousData,
} from '@tanstack/react-query';
import {
	getWAFAccessRules,
	createWAFAccessRule,
	deleteWAFAccessRule,
	getLastRuleActions,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

// Returns the full `{ data, total, pages }` envelope (not just the rows) so the
// table can page; keepPreviousData avoids a flash to empty between pages.
export const useWAFAccessRulesQuery = ( params = {} ) =>
	useQuery( {
		queryKey: queryKeys.wafAccessRules( params ),
		queryFn: () => getWAFAccessRules( params ),
		placeholderData: keepPreviousData,
	} );

export const useCreateWAFAccessRuleMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( data ) => createWAFAccessRule( data ),
		meta: { successToast: __( 'Access rule created' ) },
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.wafAccessRulesAll(),
			} );
		},
	} );
};

export const useDeleteWAFAccessRuleMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( id ) => deleteWAFAccessRule( id ),
		meta: { successToast: __( 'Access rule deleted' ) },
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.wafAccessRulesAll(),
			} );
		},
	} );
};

export const useLastRuleActionsQuery = ( ruleId, enabled ) =>
	useQuery( {
		queryKey: queryKeys.lastRuleActions( ruleId ),
		queryFn: () => getLastRuleActions( ruleId ).then( ( r ) => r.data ),
		enabled: !! enabled,
		staleTime: 30_000,
	} );
