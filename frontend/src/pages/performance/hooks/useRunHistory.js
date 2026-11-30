import { __ } from 'lib/i18n';
import { usePerformanceListQuery, useUrlRunsCount } from './usePerformanceApi';
import {
	comparableCountParams,
	nextSort,
	opensReport,
	runHistoryParams,
} from '../runs';
import { PERIOD_OPTIONS, STATUS_OPTIONS } from '../constants';
import { makeRunColumns } from '../components/columns';
import { useServerPage } from './paging';

const runsOf = ( data ) => ( Array.isArray( data?.data ) ? data.data : [] );

/**
 * A URL's run history, the drawer's first view (Figma 12776:223519): one page
 * of the URL's runs, the panel narrowing them by period (`since`) and status,
 * sorting and paging them (`/performance/list`). The count in the head is the
 * server's total for the URL, read on its own; Compare runs needs two
 * successful runs of it, whatever the filters show, also read on its own.
 *
 * @param {Object}   drawer   `useHistoryView()`'s drawer: the URL, its
 *                            filters, sort and page
 * @param {Function} update   `( patch ) => void`, merging into the drawer
 * @param {Function} onSelect opens a run's details, by id
 */
export const useRunHistory = ( drawer, update, onSelect ) => {
	const { url, period, status, sort } = drawer;
	const page = usePerformanceListQuery(
		runHistoryParams( drawer, Date.now() )
	);
	const all = useUrlRunsCount( url );
	const comparable = usePerformanceListQuery( comparableCountParams( url ) );
	const rows = runsOf( page.data );
	// Unknown until the URL's runs are counted.
	const total = all.data
		? all.data.totalCount ?? runsOf( all.data ).length
		: null;
	// Both translated up front, then chosen: a ternary between two calls
	// would leave both strings out of the catalogue.
	const noRuns = __( 'No runs yet' );
	const noMatch = __( 'No runs match these filters' );
	const pagination = useServerPage( page.data?.totalCount, {
		page: drawer.page,
		perPage: drawer.perPage,
		setPage: ( value ) => update( { page: value } ),
		setPerPage: ( perPage ) => update( { perPage, page: 0 } ),
	} );

	return {
		url,
		total,
		periodOptions: PERIOD_OPTIONS,
		period,
		setPeriod: ( value ) => update( { period: value, page: 0 } ),
		statusOptions: STATUS_OPTIONS,
		status,
		setStatus: ( value ) => update( { status: value, page: 0 } ),
		canCompare: ( comparable.data?.totalCount ?? 0 ) >= 2,
		openCompare: () => update( { view: 'compare' } ),
		columns: makeRunColumns( onSelect ),
		rows,
		getRowKey: ( run ) => run.id,
		// A run with a report opens it from anywhere on its row, which alone
		// takes the pointer and the hover; its start stays the link.
		onRowClick: ( run ) => onSelect( run.id ),
		isRowClickable: opensReport,
		sort,
		onSort: ( key ) => update( { sort: nextSort( sort, key ), page: 0 } ),
		isLoading: page.isLoading,
		// A failed refetch keeps the runs already shown.
		unavailable: page.isError && rows.length === 0,
		// The URL has runs, and the filters leave none of them.
		emptyLabel: total > 0 ? noMatch : noRuns,
		pagination,
	};
};
