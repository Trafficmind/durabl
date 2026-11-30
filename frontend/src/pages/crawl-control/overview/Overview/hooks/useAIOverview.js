import { useMemo } from '@wordpress/element';
import {
	useCrawlTotalStatsQuery,
	useCrawlersSummaryQuery,
	useMostCrawledPathsQuery,
} from '../../../hooks/useCrawlersApi';
import { EMPTY_FILTERS } from '../../../constants';
import { buildFilterParams } from '../../../utils';

export const useAIOverview = ( { period, filters = EMPTY_FILTERS } ) => {
	const params = useMemo(
		() => ( {
			domainId: null,
			period,
			...buildFilterParams( filters ),
		} ),
		[ period, filters ]
	);

	const totalStatsQuery = useCrawlTotalStatsQuery( params );
	const summaryQuery = useCrawlersSummaryQuery( params );
	const topPathQuery = useMostCrawledPathsQuery( {
		...params,
		_start: 0,
		_end: 1,
	} );

	return {
		totalRequestsStats: totalStatsQuery.data?.data ?? null,
		companyStats: Array.isArray( summaryQuery.data?.data?.company_stats )
			? summaryQuery.data.data.company_stats
			: [],
		topStatusCode: summaryQuery.data?.data?.top_status_code ?? null,
		mostCrawledPath:
			Array.isArray( topPathQuery.data?.data ) &&
			topPathQuery.data.data.length > 0
				? topPathQuery.data.data[ 0 ]
				: null,
		isSummaryLoading: summaryQuery.isLoading,
		isTotalStatsLoading: totalStatsQuery.isLoading,
		// The total-stats read describes measured activity; the crawler cards
		// use the company-summary read. Query failures also reach the page banner.
		summaryUnavailable: totalStatsQuery.isError,
		crawlersUnavailable: summaryQuery.isError,
	};
};
