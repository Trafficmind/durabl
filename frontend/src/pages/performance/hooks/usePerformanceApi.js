import {
	keepPreviousData,
	useQuery,
	useMutation,
	useQueryClient,
} from '@tanstack/react-query';
import { useEffect, useRef } from '@wordpress/element';
import {
	getPerformanceGrouped,
	getPerformanceList,
	getPerformanceUrlHistory,
	getPerformanceRaw,
	getPerformanceReport,
	getPerformanceUsage,
	getPerformanceDelivery,
	getTrackedUrls,
	addTrackedUrl,
	deleteTrackedUrl,
	startPerformanceScan,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { usePageGate } from 'hooks/useFeatureGate';
import { __ } from 'lib/i18n';
import {
	credentialRefetchInterval,
	credentialStateOrThrow,
} from '../credential';
import { runCountParams } from '../runs';

const POLL_MS = 15000;
const unfinished = ( run ) =>
	[ 'waiting', 'in_process' ].includes( run.status );
// A page of runs, or of URLs by their newest run: read again while one of
// them is unfinished.
const pollWhileRunning = ( query ) =>
	query.state.data?.data?.some( unfinished ) ? POLL_MS : false;
// The history and the allowance answer a missing credential as data
// (`credentialStateOrThrow`), so the page keeps that state on screen while the
// pending one is read again on its own (`credentialRefetchInterval`). A page
// keeps the rows it showed while the next one is read.
const pageQuery = ( queryKey, read, enabled ) => ( {
	queryKey,
	queryFn: () => read().catch( credentialStateOrThrow ),
	enabled,
	placeholderData: keepPreviousData,
	refetchInterval: ( query ) =>
		credentialRefetchInterval( query.state ) || pollWhileRunning( query ),
} );
// One page of the per-URL list (`getPerformanceGrouped()`), the history's read.
export const usePerformanceGroupedQuery = ( params ) => {
	const { enabled } = usePageGate( 'performance' );
	return useQuery(
		pageQuery(
			queryKeys.performanceGrouped( params ),
			() => getPerformanceGrouped( params ),
			enabled
		)
	);
};
// One page of the run list, narrowed by the query: a URL's run history and
// its counts.
export const usePerformanceListQuery = ( params ) => {
	const { enabled } = usePageGate( 'performance' );
	return useQuery(
		pageQuery(
			queryKeys.performanceList( params ),
			() => getPerformanceList( params ),
			enabled
		)
	);
};
// A URL's whole run history (`getPerformanceUrlHistory()`), the comparison's
// read: it pairs any two successful runs, whatever the run history shows. It
// is not polled, since one read is a page per hundred runs; the URL's newest
// run, polled alone, reads it again when it finishes (`useUrlRunsCount`).
export const usePerformanceUrlHistoryQuery = ( url ) => {
	const { enabled } = usePageGate( 'performance' );
	return useQuery( {
		queryKey: queryKeys.performanceUrlHistory( url ),
		queryFn: () => getPerformanceUrlHistory( url ),
		enabled,
	} );
};
// A URL's newest run and its total (`runCountParams()`), read again while
// that run is unfinished. Every other read of the URL polls only its own rows,
// or not at all, so when the run finishes they are all read again: a filtered
// page, the successful-run count and the whole history would otherwise keep
// the state from before.
export const useUrlRunsCount = ( url ) => {
	const client = useQueryClient();
	const count = usePerformanceListQuery( runCountParams( url ) );
	const running = ( count.data?.data ?? [] ).some( unfinished );
	const wasRunning = useRef( running );
	useEffect( () => {
		if ( wasRunning.current && ! running ) {
			client.invalidateQueries( {
				queryKey: queryKeys.performanceListAll(),
				predicate: ( query ) => query.queryKey[ 1 ]?.url === url,
			} );
			client.invalidateQueries( {
				queryKey: queryKeys.performanceUrlHistory( url ),
			} );
		}
		wasRunning.current = running;
	}, [ client, running, url ] );
	return count;
};
export const usePerformanceRawQuery = ( id ) => {
	const { enabled } = usePageGate( 'performance' );
	return useQuery( {
		queryKey: queryKeys.performanceRaw( id ),
		queryFn: () => getPerformanceRaw( id ),
		enabled: enabled && !! id,
	} );
};
// The HTML report is fetched on demand, for one download, and not kept: it is
// megabytes, and a second download should read the run again.
export const useFetchPerformanceReport = () => {
	const client = useQueryClient();
	return ( id ) =>
		client.fetchQuery( {
			queryKey: queryKeys.performanceReport( id ),
			queryFn: () => getPerformanceReport( id ),
			gcTime: 0,
		} );
};
export const usePerformanceUsageQuery = () => {
	const { enabled } = usePageGate( 'performance' );
	return useQuery( {
		queryKey: queryKeys.performanceUsage(),
		queryFn: () => getPerformanceUsage().catch( credentialStateOrThrow ),
		enabled,
		refetchInterval: ( query ) => credentialRefetchInterval( query.state ),
		meta: { skipErrorBanner: ( error ) => error?.data?.status === 404 },
	} );
};
export const usePerformanceDeliveryQuery = ( id, proxied ) => {
	const { enabled } = usePageGate( 'performance' );
	return useQuery( {
		queryKey: queryKeys.performanceDelivery( id ),
		queryFn: () => getPerformanceDelivery( id ),
		enabled: enabled && !! id && proxied,
	} );
};
// The one paid read: tracked URLs need their own capability. Without it the
// section shows a sample behind its upsell and asks the API for nothing.
export const useTrackedUrlsQuery = ( placeholderData ) => {
	const { enabled } = usePageGate( 'performanceTracked' );
	return useQuery( {
		queryKey: queryKeys.performanceTracked(),
		queryFn: getTrackedUrls,
		enabled,
		placeholderData,
	} );
};
export const useAddTrackedUrlMutation = () => {
	const client = useQueryClient();
	return useMutation( {
		mutationFn: addTrackedUrl,
		onSuccess: () =>
			client.invalidateQueries( {
				queryKey: queryKeys.performanceTracked(),
			} ),
		meta: { successToast: __( 'URL added to daily tracking' ) },
	} );
};
export const useDeleteTrackedUrlMutation = () => {
	const client = useQueryClient();
	return useMutation( {
		mutationFn: deleteTrackedUrl,
		onSuccess: () =>
			client.invalidateQueries( {
				queryKey: queryKeys.performanceTracked(),
			} ),
		meta: { successToast: __( 'URL removed from daily tracking' ) },
	} );
};
export const useStartPerformanceMutation = () => {
	const client = useQueryClient();
	return useMutation( {
		mutationFn: startPerformanceScan,
		onSuccess: () =>
			Promise.all( [
				client.invalidateQueries( {
					queryKey: queryKeys.performanceListAll(),
				} ),
				client.invalidateQueries( {
					queryKey: queryKeys.performanceUsage(),
				} ),
			] ),
		onError: ( error ) =>
			error?.data?.status === 429
				? client.invalidateQueries( {
						queryKey: queryKeys.performanceUsage(),
				  } )
				: undefined,
		meta: { skipErrorToast: true },
	} );
};
