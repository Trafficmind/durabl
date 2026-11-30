import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { dismissWafLapseNotice, getWafEnforcement } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { WafHandoverState } from 'lib/wafSource';

// The poll's two cadences: the move settles within seconds, every other change
// behind this answer (DNS finishing, a subscription lapsing) within minutes.
const POLL_PENDING_MS = 5000;
const POLL_MS = 60000;

/**
 * Where the WAF rules run and how far the handover to the bound zone has got
 * (`GET /waf/enforcement`). Read by the WAF page's status line, its country-rule
 * warning and its access-rule source filter; one query key, so all of them share
 * one cache entry. Every route behind it is the network administrator's, so mount
 * it only on a screen that manages the network.
 *
 * Deliberately **ungated**: the state it reports includes a lapsed subscription,
 * where the site is no longer bound to a zone at all.
 *
 * Polled, on `useInstallationStatusQuery`'s pair and for its reason: everything
 * behind this answer moves without the page doing anything, and the app default
 * is `refetchOnWindowFocus: false` with a 60s `staleTime`, so the status line
 * would otherwise keep naming a stale state for as long as the tab stayed open.
 * Faster while the handover is pending, so the page picks the moved rules up
 * (the WAF page invalidates its rule reads on the transition) as soon as it
 * settles. The read costs no panel call.
 */
export const useWafEnforcementQuery = () =>
	useQuery( {
		queryKey: queryKeys.wafEnforcement(),
		queryFn: getWafEnforcement,
		staleTime: 0,
		refetchInterval: ( query ) =>
			query.state.data?.handover?.state === WafHandoverState.PENDING
				? POLL_PENDING_MS
				: POLL_MS,
	} );

/**
 * One read of `GET /waf/enforcement` on demand, through the shared cache entry,
 * for a control outside the WAF page that wants the answer only after a write
 * instead of polling it on every screen.
 *
 * @return {Function} `() => Promise<Object|undefined>`, undefined on a failed read
 */
export const useFetchWafEnforcement = () => {
	const queryClient = useQueryClient();
	return () =>
		queryClient
			.fetchQuery( {
				queryKey: queryKeys.wafEnforcement(),
				queryFn: getWafEnforcement,
			} )
			.catch( () => undefined );
};

/**
 * Close the lapse notice for this administrator. The response carries the settled
 * state, so it is seeded straight into the cache rather than invalidated — there
 * is nothing left to learn from a refetch.
 */
export const useDismissWafLapseNoticeMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: dismissWafLapseNotice,
		onSuccess: ( { dismissed, ...state } ) => {
			qc.setQueryData( queryKeys.wafEnforcement(), state );
		},
	} );
};
