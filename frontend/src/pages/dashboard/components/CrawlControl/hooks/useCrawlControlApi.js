import { useCrawlReportQuery } from 'hooks/useCrawlReportSource';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { getAICrawlers, updateAICrawlerStatus } from '@api';
import { queryKeys } from 'lib/queryKeys';

export const useDashboardCrawlersQuery = ( params ) =>
	useCrawlReportQuery( queryKeys.aiCrawlers, getAICrawlers, params, {
		staleTime: 0,
	} );

export const useUpdateDashboardCrawlerStatusMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => updateAICrawlerStatus( payload ),
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.aiCrawlersAll() } ),
	} );
};
