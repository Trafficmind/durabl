import {
	useQuery,
	useMutation,
	useQueryClient,
	keepPreviousData,
} from '@tanstack/react-query';
import {
	getRateLimitRules,
	createRateLimitRule,
	updateRateLimitRule,
	deleteRateLimitRule,
	toggleRateLimitRule,
	getRateLimitRulesStats,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

// Server-paged list; returns the `{ data, total, pages }` envelope and keeps the
// previous page visible while the next loads (no empty flash on paging/search).
export const useRateLimitsQuery = ( params = {} ) =>
	useQuery( {
		queryKey: queryKeys.rateLimits( params ),
		queryFn: () => getRateLimitRules( params ),
		placeholderData: keepPreviousData,
	} );

// `GET /rate-limits/stats` answers with the bare `[{ rule_id, stats: [{ period,
// value }] }]` list `EventsCell` reads — no `{ data }` envelope, unlike the
// custom-rules stats read next door, whose service wraps the list to carry
// `hours` alongside it. So the response is returned as it arrives.
export const useRateLimitStatsQuery = () =>
	useQuery( {
		queryKey: queryKeys.rateLimitStats(),
		queryFn: () => getRateLimitRulesStats(),
	} );

export const useCreateRateLimitMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( data ) => createRateLimitRule( data ),
		meta: { successToast: __( 'Rate limit rule created' ) },
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.rateLimitsAll(),
			} );
		},
	} );
};

export const useUpdateRateLimitMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { id, data } ) => updateRateLimitRule( id, data ),
		meta: { successToast: __( 'Rate limit rule saved' ) },
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.rateLimitsAll(),
			} );
		},
	} );
};

export const useDeleteRateLimitMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( id ) => deleteRateLimitRule( id ),
		meta: { successToast: __( 'Rate limit rule deleted' ) },
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.rateLimitsAll(),
			} );
		},
	} );
};

export const useToggleRateLimitMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { id, enabled } ) => toggleRateLimitRule( id, enabled ),
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.rateLimitsAll(),
			} );
		},
	} );
};
