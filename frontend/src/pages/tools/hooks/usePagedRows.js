import { useState } from '@wordpress/element';

/**
 * Pages a list that is already in the browser: the rows of the current page
 * and the props of the shared pager (`TablePagination`, or `DataTable`'s
 * `pagination`). The current page is clamped to the last one, so a list that
 * shrinks never leaves the table on an empty page.
 *
 * With `perPageOptions` the pager carries the page-size picker: the table opens
 * on the first option, and a new size starts again on the first page. The
 * pager is then shown once there is more than one smallest page, so the picker
 * stays reachable after a larger size swallowed every row. Without options the
 * page size is the fixed `perPage`, and the pager is shown past one page.
 *
 * @param {Array}  rows                  every row, in the order shown
 * @param {Object} [opts]
 * @param {Array}  [opts.perPageOptions] `{ value, label }[]`, smallest first
 * @param {number} [opts.perPage]        the page size of a table without a picker
 * @return {{ pageRows: Array, pagination: Object, toFirstPage: Function }} the
 *         current page's rows, the pager's props, and a reset to the first page
 *         (for a caller whose filter changes the list)
 */
export const usePagedRows = (
	rows,
	{ perPageOptions, perPage: fixed } = {}
) => {
	const smallest = perPageOptions ? perPageOptions[ 0 ].value : fixed;
	const [ page, setPage ] = useState( 1 );
	const [ chosen, setChosen ] = useState( smallest );

	const perPage = perPageOptions ? chosen : fixed;
	const pageCount = Math.max( 1, Math.ceil( rows.length / perPage ) );
	const current = Math.min( page, pageCount );
	const start = ( current - 1 ) * perPage;
	const pageRows = rows.slice( start, start + perPage );

	const pagination = {
		show: rows.length > smallest,
		rangeStart: pageRows.length ? start + 1 : 0,
		rangeEnd: start + pageRows.length,
		total: rows.length,
		canGoPrev: current > 1,
		canGoNext: current < pageCount,
		onPrev: () => setPage( current - 1 ),
		onNext: () => setPage( current + 1 ),
	};

	if ( perPageOptions ) {
		pagination.perPageOptions = perPageOptions;
		pagination.perPage = perPage;
		pagination.onPerPageChange = ( value ) => {
			setChosen( Number( value ) || smallest );
			setPage( 1 );
		};
	}

	return { pageRows, pagination, toFirstPage: () => setPage( 1 ) };
};
