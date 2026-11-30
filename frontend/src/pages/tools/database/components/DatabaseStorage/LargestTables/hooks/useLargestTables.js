import { formatCount } from 'lib/format';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { usePagedRows } from '../../../../../hooks/usePagedRows';
import { formatSize, largestTables } from '../../../../databaseView';
import { useDatabaseStorageQuery } from '../../../../hooks/useDatabaseApi';

/**
 * Business hook for the Largest tables card: every listed table, largest
 * first, a page at a time. The storage read already carries every listed row
 * (the backend lists the 2,000 largest), so the pages are cut here. A table's
 * share is its size against the largest one's.
 *
 * The card follows the storage read: it loads while the first measurement
 * runs and is unavailable when the read failed or the database would not
 * report its sizes.
 */
export const useLargestTables = () => {
	const query = useDatabaseStorageQuery();

	const storage = query.data?.storage;
	const running = 'running' === storage?.status;
	const ready =
		Boolean( storage?.computed_at ) && false !== storage.available;
	const listed = ready ? largestTables( storage.tables ) : [];
	const largest = listed[ 0 ]?.total ?? 0;
	const { pageRows, pagination } = usePagedRows( listed, {
		perPageOptions: PER_PAGE_OPTIONS,
	} );

	return {
		rows: pageRows.map( ( table ) => ( {
			name: table.name,
			share: largest ? ( table.total / largest ) * 100 : 0,
			rowCount: formatCount( table.rows ),
			data: formatSize( table.data ),
			index: formatSize( table.index ),
			total: formatSize( table.total ),
		} ) ),
		isLoading: query.isLoading || ( running && ! storage?.computed_at ),
		unavailable: query.isError || false === storage?.available,
		pagination,
	};
};
