import { useEffect, useMemo, useState } from '@wordpress/element';
import { useRobotsAvailabilityQuery } from '../../../hooks/useRobotsAvailabilityApi';
import { buildFilterParams } from '../../../../utils';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import useMediaQuery from 'lib/useMediaQuery';
import { robotsCoverageView } from '../../../robotsCoverage';

// Footer page-size picker (Figma "10 items").
const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

// The phone width of the table's stylesheet.
const PHONE_QUERY = '(max-width: 768px)';

// The empty table keeps a full page's height on wider screens; on a phone,
// where that is most of the screen with one line in it, DataTable's default.
const EMPTY_HEIGHT = 620;
const PHONE_EMPTY_HEIGHT = 250;

/**
 * Availability table view-model: paginated robots.txt hostnames with their
 * request sparkline, success/failure counts and HTTP status, 10/25/50 per page.
 * Owns its own crawler/company/category filters and the Filters-panel
 * open/close state (self-contained, like the Crawlers tab's own filters).
 * @param {Object} root0
 * @param {string} root0.period
 */
export const useAvailabilityTable = ( { period } ) => {
	const isPhone = useMediaQuery( PHONE_QUERY );
	const [ page, setPage ] = useState( 0 );
	const [ perPage, setPerPageState ] = useState( DEFAULT_PER_PAGE );
	// A new page size starts from the first page.
	const setPerPage = ( value ) => {
		setPerPageState( Number( value ) );
		setPage( 0 );
	};
	const [ filters, setFilters ] = useState( {
		category: '',
		crawler: '',
		company: '',
	} );

	useEffect( () => {
		setPage( 0 );
	}, [ period, filters ] );

	const params = {
		period,
		_start: page * perPage,
		_end: page * perPage + perPage,
		...buildFilterParams( filters ),
	};

	const { data, isError, isLoading } = useRobotsAvailabilityQuery( params );

	const totalCount = data?.totalCount ?? 0;

	const items = useMemo(
		() =>
			( data?.data ?? [] ).map( ( row, i ) => ( {
				key: `${ row.path }-${ i }`,
				path: row.path,
				requestsHistory: row.requests_history || [],
				successful: row.successful || 0,
				unsuccessful: row.unsuccessful || 0,
				// Status comes straight from the API — it already reports the
				// "trafficmind_managed" sentinel while managing and the origin
				// HTTP code otherwise. The mutation re-queries this table on
				// toggle so the value stays in sync with the policy.
				status: row.status,
				// Local rows only: `declared`, `not_set` or `unknown`.
				contentSignal: row.content_signal ?? 'unknown',
			} ) ),
		[ data ]
	);

	const rangeStart = totalCount === 0 ? 0 : page * perPage + 1;
	const rangeEnd = Math.min( totalCount, page * perPage + perPage );

	return {
		coverage: robotsCoverageView( data?.coverage ),
		unavailable: isError,
		isLoading,
		items,
		rangeStart,
		rangeEnd,
		totalCount,
		// Only when there is more than the smallest page to page through.
		showPagination: totalCount > DEFAULT_PER_PAGE,
		perPage,
		setPerPage,
		perPageOptions: PER_PAGE_OPTIONS,
		canGoPrev: page > 0,
		canGoNext: rangeEnd < totalCount,
		goPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
		goNext: () => setPage( ( p ) => p + 1 ),
		filters,
		setFilters,
		emptyHeight: isPhone ? PHONE_EMPTY_HEIGHT : EMPTY_HEIGHT,
	};
};
