import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getMetricCheckStatus, setMetricCheckStatus } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * The visitor data-collection consent (`/analytics/web/metric-status`), shared by its two
 * controls: the "Data collection" checkbox on Settings → General → Privacy and data and
 * the "Data Collection" toggle in Visitor Analytics' Visitor Sessions header. One query key,
 * so flipping it on either screen updates the other, and one wording — the card's row repeats
 * this toggle's tooltip so the two read as the one consent they are.
 *
 * **It is the fifth consent, written through this route rather than `/consent`**: the panel owns
 * the answer once a zone is bound, so the write goes upstream and `ConsentService` records it
 * (`Service/ConsentService.php`). Nothing here changes for that — the trail is the backend's.
 *
 * **Both controls are the network administrator's**: the flag is one answer for the whole
 * installation (`durabl_metric_status`, network-scoped) and both verbs of the route
 * demand `manage_network_options`. Neither reaches a subsite screen — Settings is registered
 * in the network admin alone, and the Visitor Sessions toggle, which sits on a page a blog
 * administrator does have, is mounted under `canManageNetwork()`. That gate belongs at the
 * *mount* site: it is what keeps this query from firing where it would only earn a 403.
 */
export const useMetricStatusQuery = () =>
	useQuery( {
		queryKey: queryKeys.metricStatus(),
		queryFn: getMetricCheckStatus,
	} );

export const useUpdateMetricStatusMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: ( status ) => setMetricCheckStatus( { status } ),
		onMutate: async ( status ) => {
			const queryKey = queryKeys.metricStatus();

			await qc.cancelQueries( { queryKey } );
			const previous = qc.getQueryData( queryKey );

			qc.setQueryData( queryKey, ( current ) => ( {
				...( current ?? {} ),
				status,
			} ) );

			return { previous, hadPrevious: undefined !== previous };
		},
		onError: ( err, variables, context ) => {
			if ( context?.hadPrevious ) {
				qc.setQueryData( queryKeys.metricStatus(), context.previous );
				return;
			}

			qc.removeQueries( {
				queryKey: queryKeys.metricStatus(),
				exact: true,
			} );
		},
		// No onSettled invalidation — same rationale as the consent mutation
		// above (and as the Visitor Analytics metric toggle): the optimistic
		// state already matches what was saved, so a refetch is a wasted call.
	} );
};
