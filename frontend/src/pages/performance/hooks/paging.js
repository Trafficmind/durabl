import { useEffect } from '@wordpress/element';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';

// The smallest page size, which the history and the run history open on.
export const SMALLEST_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

/**
 * The pager `DataTable` draws for one page the panel read, out of its total.
 * A shorter list (a run gone, a filter, a larger page size) never strands the
 * table past its last page: the page steps back to it.
 *
 * @param {?number}  total           the server's total, unknown while read
 * @param {Object}   view
 * @param {number}   view.page       the page read, from 0
 * @param {number}   view.perPage    rows a page
 * @param {Function} view.setPage    `( page ) => void`
 * @param {Function} view.setPerPage `( perPage ) => void`, which starts over
 *                                   at the first page
 * @return {Object} the pager
 */
export const useServerPage = (
	total,
	{ page, perPage, setPage, setPerPage }
) => {
	const known = Number.isFinite( total ) ? total : 0;
	const last = Math.max( 0, Math.ceil( known / perPage ) - 1 );
	const stranded = Number.isFinite( total ) && page > last;

	useEffect( () => {
		if ( stranded ) {
			setPage( last );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- setPage is a new function on every render.
	}, [ stranded, last ] );

	const current = Math.min( page, last );
	const start = current * perPage;
	const rangeEnd = Math.min( known, start + perPage );

	return {
		rangeStart: known === 0 ? 0 : start + 1,
		rangeEnd,
		total: known,
		canGoPrev: current > 0,
		canGoNext: rangeEnd < known,
		onPrev: () => setPage( Math.max( 0, current - 1 ) ),
		onNext: () => setPage( current + 1 ),
		// Shown past one smallest page, so the picker stays reachable after a
		// larger size took every row.
		show: known > SMALLEST_PAGE,
		perPageOptions: PER_PAGE_OPTIONS,
		perPage,
		onPerPageChange: ( value ) =>
			setPerPage( Number( value ) || SMALLEST_PAGE ),
	};
};
