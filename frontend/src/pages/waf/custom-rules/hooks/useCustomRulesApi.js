import {
	useQuery,
	useMutation,
	useQueryClient,
	keepPreviousData,
} from '@tanstack/react-query';
import {
	getCustomRules,
	createCustomRule,
	updateCustomRule,
	deleteCustomRule,
	toggleCustomRule,
	getCustomRulesStats,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

// Server-paged list. Returns the `{ data, total, pages }` envelope. Keeps the
// previous page's rows visible while the next page loads so the table doesn't
// flash empty on paging/search.
export const useCustomRulesQuery = ( params = {} ) =>
	useQuery( {
		queryKey: queryKeys.customRules( params ),
		queryFn: () => getCustomRules( params ),
		placeholderData: keepPreviousData,
	} );

export const useCustomRuleStatsQuery = () =>
	useQuery( {
		queryKey: queryKeys.customRuleStats(),
		queryFn: () => getCustomRulesStats( 24 ).then( ( r ) => r.data ),
	} );

export const useCreateCustomRuleMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( data ) => createCustomRule( data ),
		meta: { successToast: __( 'Custom rule created' ) },
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.customRulesAll(),
			} );
		},
	} );
};

export const useUpdateCustomRuleMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { id, data } ) => updateCustomRule( id, data ),
		meta: { successToast: __( 'Custom rule saved' ) },
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.customRulesAll(),
			} );
		},
	} );
};

export const useDeleteCustomRuleMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( id ) => deleteCustomRule( id ),
		meta: { successToast: __( 'Custom rule deleted' ) },
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.customRulesAll(),
			} );
		},
	} );
};

export const useToggleCustomRuleMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { id, enabled } ) => toggleCustomRule( id, enabled ),
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.customRulesAll(),
			} );
		},
	} );
};
