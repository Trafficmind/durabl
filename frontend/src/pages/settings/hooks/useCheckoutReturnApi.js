import { useQuery, useQueryClient } from '@tanstack/react-query';
import { getCheckoutStatus } from '@api';
import { queryKeys } from 'lib/queryKeys';

// How often, and how many times, the purchase is asked again: as the Plans
// page asks after a payment confirmed in the page.
const STATUS_POLL_MS = 2000;
const STATUS_POLLS = 30;
// A purchase is settled once live, or once it ended unpaid.
const SETTLED = [ 'active', 'trialing', 'incomplete_expired', 'canceled' ];

const spentOf = ( state ) =>
	( state?.dataUpdateCount ?? 0 ) + ( state?.errorUpdateCount ?? 0 ) >=
	STATUS_POLLS;

/**
 * The state of a purchase whose payment left the page, asked again until it is
 * settled; `spent` once it has been asked its last time.
 *
 * @param {?string} uuid The purchase, null when the return names none.
 */
export const useCheckoutReturnStatusQuery = ( uuid ) => {
	const client = useQueryClient();
	const query = useQuery( {
		queryKey: queryKeys.checkoutStatus( uuid ),
		queryFn: () => getCheckoutStatus( uuid ),
		enabled: Boolean( uuid ),
		refetchInterval: ( q ) =>
			SETTLED.includes( q.state.data?.status ) || spentOf( q.state )
				? false
				: STATUS_POLL_MS,
		meta: { skipErrorToast: true },
	} );
	return {
		...query,
		spent: spentOf(
			client.getQueryState( queryKeys.checkoutStatus( uuid ) )
		),
	};
};
