import { useMemo } from '@wordpress/element';
import { useCrawlTotalStatsQuery } from '../../../hooks/useCrawlersApi';
import { buildFilterParams } from '../../../utils';

// period/filters are owned by the page header (PageHeader period selector +
// HeaderFilters panel in CrawlControl.jsx) — this tab only reads them.
export const useAIMetrics = ( { period, filters } ) => {
	const params = useMemo(
		() => ( {
			domainId: null,
			period,
			...buildFilterParams( filters ),
		} ),
		[ period, filters ]
	);

	const totalStatsQuery = useCrawlTotalStatsQuery( params );

	return {
		totalRequestsStats: totalStatsQuery.data?.data ?? null,
	};
};
