import { _n, sprintf } from 'lib/i18n';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { usePagedRows } from '../../../../hooks/usePagedRows';

// The board's page sizes: the longer lists take the shared pager's own
// options (10, 25, 50); the plugin and theme lists open on 5, the one size
// the shared list does not have, put in front of its first two.
const FIVE = {
	value: 5,
	label: sprintf(
		/* translators: %d: rows per page */
		_n( '%d item', '%d items', 5 ),
		5
	),
};
const sizeOptions = ( smallest ) =>
	5 === smallest
		? [ FIVE, ...PER_PAGE_OPTIONS.slice( 0, 2 ) ]
		: PER_PAGE_OPTIONS;

/**
 * Business hook for a Site Information table: the current page and the
 * pager's props. A table without a page size shows every row and no pager.
 *
 * @param {Array}  rows       every row
 * @param {number} [pageSize] the smallest page
 * @return {{pageRows: Array, pagination: ?Object}} the page and the pager
 */
export const useInfoTable = ( rows, pageSize ) => {
	const paged = usePagedRows(
		rows,
		pageSize
			? { perPageOptions: sizeOptions( pageSize ) }
			: { perPage: Math.max( 1, rows.length ) }
	);
	return {
		pageRows: paged.pageRows,
		pagination: pageSize ? paged.pagination : null,
	};
};
