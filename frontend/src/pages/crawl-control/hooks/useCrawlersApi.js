import { useCrawlReportQuery } from 'hooks/useCrawlReportSource';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getAICrawlers,
	updateAICrawlerStatus,
	updateAICrawlersStatusBatch,
	getAICrawlTotalRequestsStats,
	getCrawlersSummary,
	getMostCrawledPaths,
	getMostCrawledPathPatterns,
} from '@api';
import { queryKeys } from 'lib/queryKeys';

// The crawler list is free on every plan (TM-2942): no gate, no sample.
export const useCrawlersQuery = ( params ) =>
	useCrawlReportQuery( queryKeys.aiCrawlers, getAICrawlers, params );

export const useUpdateCrawlerStatusMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => updateAICrawlerStatus( payload ),
		// Optimistically flip the crawler's status in the cache instead of
		// refetching the whole list — one request (the PUT), instant UI, and
		// it stays put on reload since the backend persisted it.
		onMutate: async ( { crawler_id: crawlerId, code, status } ) => {
			await qc.cancelQueries( { queryKey: queryKeys.aiCrawlersAll() } );
			const prev = qc.getQueriesData( {
				queryKey: queryKeys.aiCrawlersAll(),
			} );
			qc.setQueriesData(
				{ queryKey: queryKeys.aiCrawlersAll() },
				( old ) => {
					if ( ! old || ! Array.isArray( old.data ) ) {
						return old;
					}
					return {
						...old,
						data: old.data.map( ( crawler ) => {
							// Bound rows are keyed by integer id; unbound
							// (local) rows have no id and are keyed by catalogue
							// code. Matching on id alone flips every local row
							// (all share id === undefined), so prefer the code
							// the mutation sends when it is present.
							const matches =
								null !== code && undefined !== code
									? crawler.code === code
									: crawler.id === crawlerId;
							return matches ? { ...crawler, status } : crawler;
						} ),
					};
				}
			);
			return { prev };
		},
		onError: ( _err, _vars, context ) => {
			context?.prev?.forEach( ( [ key, data ] ) =>
				qc.setQueryData( key, data )
			);
		},
	} );
};

export const useUpdateCrawlersStatusBatchMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => updateAICrawlersStatusBatch( payload ),
		// Same optimistic-cache-patch approach as the single-crawler mutation,
		// but flips every row whose id/code is in the batch in one pass.
		onMutate: async ( {
			crawler_ids: crawlerIds = [],
			codes = [],
			status,
		} ) => {
			await qc.cancelQueries( { queryKey: queryKeys.aiCrawlersAll() } );
			const prev = qc.getQueriesData( {
				queryKey: queryKeys.aiCrawlersAll(),
			} );
			qc.setQueriesData(
				{ queryKey: queryKeys.aiCrawlersAll() },
				( old ) => {
					if ( ! old || ! Array.isArray( old.data ) ) {
						return old;
					}
					return {
						...old,
						data: old.data.map( ( crawler ) => {
							const matches =
								crawlerIds.includes( crawler.id ) ||
								codes.includes( crawler.code );
							return matches ? { ...crawler, status } : crawler;
						} ),
					};
				}
			);
			return { prev };
		},
		onError: ( _err, _vars, context ) => {
			context?.prev?.forEach( ( [ key, data ] ) =>
				qc.setQueryData( key, data )
			);
		},
	} );
};

export const useCrawlTotalStatsQuery = ( params ) => {
	return useCrawlReportQuery(
		queryKeys.aiCrawlTotalStats,
		getAICrawlTotalRequestsStats,
		params
	);
};

export const useCrawlersSummaryQuery = ( params, { enabled = true } = {} ) => {
	return useCrawlReportQuery(
		queryKeys.crawlersSummary,
		getCrawlersSummary,
		params,
		{ enabled }
	);
};

export const useMostCrawledPathsQuery = ( params, { enabled = true } = {} ) => {
	return useCrawlReportQuery(
		queryKeys.mostCrawledPaths,
		getMostCrawledPaths,
		params,
		{ enabled }
	);
};

export const useMostCrawledPatternsQuery = (
	params,
	{ enabled = true } = {}
) => {
	return useCrawlReportQuery(
		queryKeys.mostCrawledPatterns,
		getMostCrawledPathPatterns,
		params,
		{ enabled }
	);
};
