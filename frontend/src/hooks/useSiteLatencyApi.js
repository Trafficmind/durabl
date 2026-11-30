import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useMemo } from '@wordpress/element';
import { getSiteLatency } from '@api';
import { queryKeys } from 'lib/queryKeys';

// How often, and how many times, an answer still measuring is read again.
const SITE_LATENCY_POLL_MS = 4000;
const SITE_LATENCY_MAX_POLLS = 4;

/**
 * Whether a site latency answer is still being polled: it says a measurement
 * is pending and the re-reads are not used up yet. Failed reads count against
 * the limit too: a failure keeps the last pending answer and moves no data
 * counter, so counting answers alone would poll a failing panel for good.
 * @param state                  the query state (not the `useQuery` result,
 *                               which carries no `dataUpdateCount`)
 * @param state.data             the last answer
 * @param state.dataUpdateCount  answers received so far
 * @param state.errorUpdateCount failed reads so far
 */
const isSiteLatencyPolling = ( { data, dataUpdateCount, errorUpdateCount } ) =>
	Boolean( data?.pending ) &&
	dataUpdateCount + errorUpdateCount <= SITE_LATENCY_MAX_POLLS;

/**
 * Round trip from each country to this site's server and to the nearest edge.
 * Read again, a bounded number of times, while the answer says a measurement
 * is still pending.
 * @param root0
 * @param root0.countries ISO codes, busiest first
 * @param root0.enabled   whether the query may run
 */
export const useSiteLatencyQuery = ( { countries, enabled = true } ) =>
	useQuery( {
		queryKey: queryKeys.siteLatency( { countries } ),
		queryFn: () => getSiteLatency( { countries: countries.join( ',' ) } ),
		enabled: enabled && countries.length > 0,
		refetchInterval: ( query ) =>
			isSiteLatencyPolling( query.state ) ? SITE_LATENCY_POLL_MS : false,
		// The ping columns are an addition to the card: without them it still
		// shows the countries, so a failed read is no page-level failure.
		meta: { skipErrorBanner: true },
	} );

/**
 * Whether the site latency read for these countries is still being polled.
 * The counters live on the query state, so it is read from the cache; the
 * result's `dataUpdatedAt` and `errorUpdateCount` are the dependencies that
 * re-render the caller when a poll lands, including one whose answer is
 * unchanged.
 * @param countries ISO codes the query was made with
 * @param query     the `useSiteLatencyQuery()` result
 */
export const useSiteLatencyPolling = ( countries, query ) => {
	const queryClient = useQueryClient();
	const { dataUpdatedAt, errorUpdateCount } = query;
	return useMemo( () => {
		const state = queryClient.getQueryState(
			queryKeys.siteLatency( { countries } )
		);
		return Boolean( state ) && isSiteLatencyPolling( state );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- the two counters re-run it when a poll lands.
	}, [ queryClient, countries, dataUpdatedAt, errorUpdateCount ] );
};

/**
 * Measure this site's server again past the panel's cache. The panel
 * re-measures one server at most once per ten minutes. On success the read is
 * reset and seeded with the refresh answer. The poll count starts fresh, the
 * card keeps its values and a failed read clears.
 */
export const useRefreshSiteLatencyMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { countries } ) =>
			getSiteLatency( { countries: countries.join( ',' ), refresh: 1 } ),
		onSuccess: ( data, { countries } ) => {
			const queryKey = queryKeys.siteLatency( { countries } );
			// The refresh answer is itself a fresh read, so nothing is fetched
			// again. Both writes land before observers are notified, so no
			// render sees the reset query without data.
			queryClient
				.getQueryCache()
				.find( { queryKey, exact: true } )
				?.reset();
			queryClient.setQueryData( queryKey, data );
		},
	} );
};
