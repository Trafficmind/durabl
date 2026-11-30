import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getCrawlControlDomain, switchMarkdown } from '@api';
import { queryKeys } from 'lib/queryKeys';

export const useCrawlDomainQuery = () => {
	return useQuery( {
		queryKey: queryKeys.crawlDomain(),
		queryFn: getCrawlControlDomain,
	} );
};

export const useSwitchMarkdownMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( params ) => switchMarkdown( params ),
		// Returned, so the save stays pending until the domain is read again:
		// the panel flips the flag and answers without it, and the switch
		// keeps its answer meanwhile (`crawlEdgeConfiguration`'s `saving`).
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.crawlDomain() } ),
	} );
};
