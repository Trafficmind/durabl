import { usePerformanceGroupedQuery } from './usePerformanceApi';
import { makeColumns } from '../components/columns';
import { groupedParams, nextSort } from '../runs';
import { credentialStateOf } from '../credential';
import { useServerPage } from './paging';

// A row of the per-URL list as the table holds it: the URL, its newest run
// in the cells and its run count in the History column.
const groupOf = ( latest ) => ( {
	url: latest.url,
	latest,
	count: Number.isFinite( latest.runs_count ) ? latest.runs_count : null,
} );

/**
 * The history: one row per URL, its newest run in the cells, and a History
 * button with the URL's run count opening its run history in a drawer
 * (`useRunHistory`). The panel groups, sorts and pages the URLs
 * (`/performance/grouped`); each read is the page shown. Rows are keyed by
 * URL, so a new run or the poll does not move the page.
 *
 * @param {Object} view `useHistoryView()`'s state, held above the switch to a
 *                      run's details
 */
export const useBenchmarkingList = ( view ) => {
	const {
		sort,
		setSort,
		setPage,
		setPerPage,
		drawer,
		openDrawer,
		updateDrawer,
		closeDrawer,
	} = view;

	const { data, error, isLoading, isError } = usePerformanceGroupedQuery(
		groupedParams( view )
	);
	// Only the current answer: a failed re-read is a broken read, not the
	// setup stage it may leave behind as data.
	const noCredential = null !== credentialStateOf( { data, error } );
	const rows = ( Array.isArray( data?.data ) ? data.data : [] ).map(
		groupOf
	);
	const pagination = useServerPage( data?.totalCount, {
		...view,
		setPerPage: ( perPage ) => {
			setPerPage( perPage );
			setPage( 0 );
		},
	} );

	return {
		columns: makeColumns( {
			runCount: ( group ) => group.count,
			openHistory: openDrawer,
		} ),
		rows,
		getRowKey: ( group ) => group.url,
		onRowClick: ( group ) => openDrawer( group.url ),
		sort,
		onSort: ( key ) => {
			setSort( nextSort( sort, key ) );
			setPage( 0 );
		},
		drawer,
		updateDrawer,
		closeDrawer,
		isLoading,
		unavailable: isError || noCredential,
		// No credential yet is a setup stage, not a broken read: the run-test
		// form, the usage counter and the column headers stay under the banner.
		keepControls: noCredential,
		pagination,
	};
};
