import { useState, useEffect, useMemo } from '@wordpress/element';
import { formatBytes, formatNumberShort } from 'lib/utils';
import { requestTypeLabel } from 'lib/mappings';
import {
	useMostCrawledPathsQuery,
	useMostCrawledPatternsQuery,
} from '../../../../hooks/useCrawlersApi';
import { STATUS_FILTER_OPTIONS } from '../../../constants';
import { buildFilterParams } from '../../../../utils';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';

// Footer page-size picker (Figma "10 items").
const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

export const usePathsTableSection = ( { filters, period } ) => {
	const [ mode, setMode ] = useState( 'paths' );
	const [ statusFilter, setStatusFilter ] = useState( 0 );
	const [ page, setPage ] = useState( 0 );
	const [ perPage, setPerPageState ] = useState( DEFAULT_PER_PAGE );
	// A new page size starts from the first page.
	const setPerPage = ( value ) => {
		setPerPageState( Number( value ) );
		setPage( 0 );
	};

	const isPaths = mode === 'paths';

	useEffect( () => {
		setPage( 0 );
	}, [ period, filters, statusFilter, mode ] );

	const params = {
		period,
		_start: page * perPage,
		_end: page * perPage + perPage,
		status: statusFilter,
		...buildFilterParams( filters ),
	};

	const pathsQuery = useMostCrawledPathsQuery( params, {
		enabled: isPaths,
	} );
	const patternsQuery = useMostCrawledPatternsQuery( params, {
		enabled: ! isPaths,
	} );
	const activeQuery = isPaths ? pathsQuery : patternsQuery;

	const totalCount = activeQuery.data?.totalCount ?? 0;

	const items = useMemo(
		() =>
			( activeQuery.data?.data ?? [] ).map( ( row, i ) => ( {
				key: `${ row.path }-${ row.host }-${ i }`,
				path: row.path,
				host: row.host,
				href: row.host
					? `https://${ row.host }${ row.path }`
					: undefined,
				// The row's `request_type`, named by the shared vocabulary.
				contentType: requestTypeLabel( row.content_type ),
				bytesTransferred: formatBytes( row.bytes_sent ),
				allowedRequests: formatNumberShort( row.success_requests ),
				referralTraffic: formatNumberShort( row.referral_traffic ),
			} ) ),
		[ activeQuery.data ]
	);

	const rangeStart = totalCount === 0 ? 0 : page * perPage + 1;
	const rangeEnd = Math.min( totalCount, page * perPage + perPage );

	return {
		// The visible table is whichever mode is active, so its own read decides.
		unavailable: isPaths ? pathsQuery.isError : patternsQuery.isError,
		isPaths,
		setModeToPaths: () => setMode( 'paths' ),
		setModeToPatterns: () => setMode( 'patterns' ),
		statusFilter,
		setStatusFilter,
		statusOptions: STATUS_FILTER_OPTIONS,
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
	};
};
