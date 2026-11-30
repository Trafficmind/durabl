import { useEffect, useState } from '@wordpress/element';
import { formatMillisecondsFixed } from 'lib/utils';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { useLCPElementsApi } from '../../../../../hooks/useVisitorAnalyticsApi';

// The route returns the top N elements and no total, so the table reads this
// many once and pages through them here.
const FETCH_ITEMS = '100';

const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

// LCP rating tone (matches the existing thresholds: good ≤1.5s, poor >2.5s).
const lcpTone = ( ms ) => {
	if ( ms > 2500 ) {
		return 'poor';
	}
	if ( ms > 1500 ) {
		return 'needs';
	}
	return 'good';
};

/**
 * LCP Elements table (Figma 10531:229650) — top elements identified as the
 * Largest Contentful Paint candidate, from the `core-web-vitals-lcp-element`
 * endpoint. Reads the top 100 and pages through them in the browser; shapes
 * the rows (formatted LCP + rating tone) and owns the page and page size.
 * @param {Object}  props
 * @param {string}  props.period
 * @param {boolean} props.isInitialized
 */
export const useLCPElementsTable = ( { period, isInitialized } ) => {
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const [ page, setPage ] = useState( 0 );

	const { data, isLoading, unavailable } = useLCPElementsApi( {
		period,
		items: FETCH_ITEMS,
		isInitialized,
	} );

	// A new period or page size starts from the first page.
	useEffect( () => setPage( 0 ), [ period, perPage ] );

	const all = data ?? [];
	const total = all.length;
	const start = page * perPage;

	const rows = all.slice( start, start + perPage ).map( ( row ) => {
		const ms = Number( row.avg_lcp ?? 0 );
		return {
			element: row.element,
			lcpText: formatMillisecondsFixed( ms ),
			tone: lcpTone( ms ),
			counts: row.counts,
		};
	} );

	const rangeEnd = Math.min( total, start + perPage );

	return {
		unavailable,
		rows,
		isLoading,
		pagination: {
			// Only when there is more than the smallest page to page through.
			show: total > DEFAULT_PER_PAGE,
			rangeStart: total === 0 ? 0 : start + 1,
			rangeEnd,
			total,
			canGoPrev: page > 0,
			canGoNext: rangeEnd < total,
			onPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
			onNext: () => setPage( ( p ) => p + 1 ),
			perPageOptions: PER_PAGE_OPTIONS,
			perPage,
			onPerPageChange: ( value ) => setPerPage( Number( value ) ),
		},
	};
};
