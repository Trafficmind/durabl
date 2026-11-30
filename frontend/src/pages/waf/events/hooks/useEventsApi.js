import { useQuery, keepPreviousData } from '@tanstack/react-query';
import {
	getEventsStatisticsByAction,
	getEventsSummaryBySource,
	getEventsByService,
	getEventsBySource,
	getEventsTotals,
	getSecurityEventsSampled,
	getRequestsOverTime,
} from '@api';
import { queryKeys } from 'lib/queryKeys';

export const useEventsSummaryByActionQuery = ( params = {}, options = {} ) =>
	useQuery( {
		queryKey: queryKeys.securityEventsSummaryByAction( params ),
		queryFn: () =>
			getEventsStatisticsByAction( params ).then( ( r ) =>
				Array.isArray( r ) ? r : []
			),
		...options,
	} );

export const useEventsSummaryBySourceQuery = ( params = {}, options = {} ) =>
	useQuery( {
		queryKey: queryKeys.securityEventsSummaryBySource( params ),
		queryFn: () =>
			getEventsSummaryBySource( params ).then( ( r ) =>
				Array.isArray( r ) ? r : []
			),
		...options,
	} );

// Service breakdown → the Threat Detection Summary bar.
export const useEventsByServiceQuery = ( params = {} ) =>
	useQuery( {
		queryKey: queryKeys.securityEventsByService( params ),
		queryFn: () =>
			getEventsByService( params ).then( ( r ) =>
				Array.isArray( r ) ? r : []
			),
	} );

// Multi-dimension breakdown → the Activity Breakdown grid.
export const useEventsBySourceQuery = ( params = {} ) =>
	useQuery( {
		queryKey: queryKeys.securityEventsBySource( params ),
		queryFn: () =>
			getEventsBySource( params ).then( ( r ) =>
				Array.isArray( r ) ? r : []
			),
	} );

// Blocked / challenged / allowed totals → the Events KPI row. A malformed body
// throws, so a failure is `isError` and never a row of zeros.
export const useEventsTotalsQuery = ( params = {} ) =>
	useQuery( {
		queryKey: queryKeys.securityEventsTotals( params ),
		queryFn: () =>
			getEventsTotals( params ).then( ( r ) => {
				if ( ! r || 'object' !== typeof r ) {
					throw new Error( 'Malformed events totals.' );
				}
				return r;
			} ),
	} );

// Paginated sampled request logs (Log Snapshots table). Returns the full
// `{ data, totalCount }` envelope — keepPreviousData holds the current page on
// screen while the next one loads instead of flashing empty.
export const useSecurityEventsSampledQuery = ( params = {} ) =>
	useQuery( {
		queryKey: queryKeys.securityEventsSampled( params ),
		queryFn: () => getSecurityEventsSampled( params ),
		placeholderData: keepPreviousData,
	} );

// All requests over the period, `[{ period, value }]` — what the Allowed KPI's
// sparkline is drawn from, less the blocked and challenged ones.
export const useRequestsOverTimeQuery = ( params = {} ) =>
	useQuery( {
		queryKey: queryKeys.requestsOverTime( params ),
		queryFn: () =>
			getRequestsOverTime( params ).then( ( r ) =>
				Array.isArray( r ) ? r : []
			),
	} );
