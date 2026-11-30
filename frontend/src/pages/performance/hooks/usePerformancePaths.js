import { useQuery, keepPreviousData } from '@tanstack/react-query';
import { getPerformancePaths } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { usePageGate } from 'hooks/useFeatureGate';

// Loads the site's published pages/posts (`{ path, title }[]`) so the run-test
// form can offer them in a searchable picker instead of a free-text input. The
// `search` term is filtered server-side (the list is capped), so it is part of
// the query key; previous results are kept while a new term loads to avoid the
// picker flashing empty between keystrokes.
export const usePerformancePaths = ( search = '', allowed = true ) => {
	const { enabled } = usePageGate( 'performance' );
	const { data, isLoading, isFetching } = useQuery( {
		queryKey: queryKeys.performancePaths( search ),
		queryFn: () => getPerformancePaths( search ),
		staleTime: 5 * 60 * 1000,
		placeholderData: keepPreviousData,
		enabled: enabled && allowed,
	} );

	return {
		paths: Array.isArray( data ) ? data : [],
		isLoading,
		isFetching,
	};
};
