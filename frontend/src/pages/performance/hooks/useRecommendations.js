import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { usePagedRows } from '../../tools/hooks/usePagedRows';

// The report's opportunities, worst first, a page at a time.
export const useRecommendations = ( audits ) => {
	const opportunities = Object.values( audits || {} )
		.filter( ( audit ) => audit.details?.type === 'opportunity' )
		.sort( ( a, b ) => ( a.score || 0 ) - ( b.score || 0 ) );
	const { pageRows, pagination } = usePagedRows( opportunities, {
		perPageOptions: PER_PAGE_OPTIONS,
	} );

	return { total: opportunities.length, rows: pageRows, pagination };
};
