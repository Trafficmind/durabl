import { useState } from '@wordpress/element';
import { ALL_STATUSES, DEFAULT_SORT } from '../runs';
import { SMALLEST_PAGE } from './paging';

// A URL's run history as it opens (Figma 12776:223519): the last 30 days,
// every status, newest first, on its first page.
export const newRunHistory = ( url ) => ( {
	url,
	view: 'history',
	period: '30d',
	status: ALL_STATUSES,
	sort: DEFAULT_SORT,
	page: 0,
	perPage: SMALLEST_PAGE,
} );

/**
 * Where the reader is in the history: the table's page, its size and its
 * sort, and the drawer open on a URL — its view (`history` or `compare`), its
 * filters, sort and page. Held by the page, above the switch to a run's
 * details, which unmounts the table: Back then returns to the drawer the run
 * was opened from, as it was.
 *
 * @return {Object} the state and its setters
 */
export const useHistoryView = () => {
	const [ page, setPage ] = useState( 0 );
	const [ perPage, setPerPage ] = useState( SMALLEST_PAGE );
	const [ sort, setSort ] = useState( DEFAULT_SORT );
	const [ drawer, setDrawer ] = useState( null );

	return {
		page,
		setPage,
		perPage,
		setPerPage,
		sort,
		setSort,
		drawer,
		// Another URL starts over on its own run history.
		openDrawer: ( url ) => setDrawer( newRunHistory( url ) ),
		updateDrawer: ( patch ) =>
			setDrawer( ( current ) =>
				current ? { ...current, ...patch } : current
			),
		closeDrawer: () => setDrawer( null ),
	};
};
