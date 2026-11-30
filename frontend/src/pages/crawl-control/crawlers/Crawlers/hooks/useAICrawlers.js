import { useState, useMemo, useEffect, useRef } from '@wordpress/element';
import {
	useCrawlersQuery,
	useUpdateCrawlerStatusMutation,
	useUpdateCrawlersStatusBatchMutation,
} from '../../../hooks/useCrawlersApi';
import { shouldConfirmBlock } from 'lib/crawlerCatalogue';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';

const sortByRequests = ( a, b ) =>
	( b.success_requests ?? 0 ) +
	( b.blocked_requests ?? 0 ) -
	( ( a.success_requests ?? 0 ) + ( a.blocked_requests ?? 0 ) );

// Stable per-crawler key for selection/pending (id when bound, code/name local).
const keyOf = ( c ) => c?.id ?? c?.code ?? c?.name;

// Footer page-size picker (Figma "10 items"); the list is paged client-side.
const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

// How long "Copy Agent" shows its copied state.
const COPIED_STATE_MS = 1500;

export const useAICrawlers = ( { period, onTabSelect } = {} ) => {
	const [ filters, setFilters ] = useState( {
		category: '',
		crawler: '',
		company: '',
	} );
	const [ showInactive, setShowInactive ] = useState( true );
	const [ selectedKeys, setSelectedKeys ] = useState( () => new Set() );
	const [ pendingIds, setPendingIds ] = useState( () => new Set() );
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPageState ] = useState( DEFAULT_PER_PAGE );
	// A new page size starts from the first page.
	const setPerPage = ( value ) => {
		setPerPageState( Number( value ) );
		setPage( 1 );
	};
	// Blocking a reserved row (Unknown Bots, Other Crawlers) is the one action on
	// this table whose blast radius is larger than its row — it 403s many clients
	// the operator never sees listed. Both entry points park the intent here first and
	// only `confirmPendingBlock` applies it; `null` means nothing is parked.
	const [ pendingBlock, setPendingBlock ] = useState( null );

	const crawlersQuery = useCrawlersQuery( { period } );
	const statusMutation = useUpdateCrawlerStatusMutation();
	const batchStatusMutation = useUpdateCrawlersStatusBatchMutation();

	const crawlers = useMemo( () => {
		const data = crawlersQuery.data?.data;
		if ( ! Array.isArray( data ) ) {
			return [];
		}
		return [ ...data ].sort( sortByRequests );
	}, [ crawlersQuery.data ] );

	const filteredCrawlers = useMemo( () => {
		return crawlers.filter(
			( crawler ) =>
				// "Show inactive" is on by default so every crawler is
				// listed; turning it off hides blocked (inactive) crawlers.
				( showInactive || crawler.status !== 'blocked' ) &&
				( ! filters.crawler || crawler.name === filters.crawler ) &&
				( ! filters.category ||
					crawler.category === filters.category ) &&
				( ! filters.company || crawler.company === filters.company )
		);
	}, [ crawlers, filters, showInactive ] );

	// ── Pagination (client-side over the filtered set) ──
	// Reset to the first page whenever the filtered set changes.
	useEffect( () => {
		setPage( 1 );
	}, [ filters, showInactive ] );

	const total = filteredCrawlers.length;
	const pageCount = Math.max( 1, Math.ceil( total / perPage ) );
	const safePage = Math.min( page, pageCount );
	const pagedCrawlers = useMemo(
		() =>
			filteredCrawlers.slice(
				( safePage - 1 ) * perPage,
				safePage * perPage
			),
		[ filteredCrawlers, safePage, perPage ]
	);
	const rangeStart = total === 0 ? 0 : ( safePage - 1 ) * perPage + 1;
	const rangeEnd = Math.min( safePage * perPage, total );

	// ── Selection ──
	const isSelected = ( crawler ) => selectedKeys.has( keyOf( crawler ) );
	const selectedCrawlers = useMemo(
		() =>
			filteredCrawlers.filter( ( c ) => selectedKeys.has( keyOf( c ) ) ),
		[ filteredCrawlers, selectedKeys ]
	);
	// Reflects only the current page — "select all" is scoped per page, not
	// across the full filtered set.
	const allSelected =
		pagedCrawlers.length > 0 &&
		pagedCrawlers.every( ( c ) => selectedKeys.has( keyOf( c ) ) );

	const toggleSelect = ( crawler ) => {
		const key = keyOf( crawler );
		setSelectedKeys( ( prev ) => {
			const next = new Set( prev );
			if ( next.has( key ) ) {
				next.delete( key );
			} else {
				next.add( key );
			}
			return next;
		} );
	};

	// Only touches rows on the current page; selections made on other pages
	// are left untouched so a bulk action can still span multiple pages.
	const toggleSelectAll = () => {
		setSelectedKeys( ( prev ) => {
			const pageFullySelected =
				pagedCrawlers.length > 0 &&
				pagedCrawlers.every( ( c ) => prev.has( keyOf( c ) ) );

			const next = new Set( prev );
			pagedCrawlers.forEach( ( c ) => {
				const key = keyOf( c );
				if ( pageFullySelected ) {
					next.delete( key );
				} else {
					next.add( key );
				}
			} );
			return next;
		} );
	};

	const applyStatusChange = ( crawler, status ) => {
		// Bound rows carry an integer id; local rows carry a catalogue code.
		// Either uniquely keys the row for pending/duplicate-submit tracking.
		const key = crawler?.id ?? crawler?.code;
		if ( null === key || undefined === key ) {
			return;
		}

		setPendingIds( ( prev ) => {
			const next = new Set( prev );
			next.add( key );
			return next;
		} );
		statusMutation.mutate(
			{ crawler_id: crawler.id, code: crawler.code, status },
			{
				onSettled: () =>
					setPendingIds( ( prev ) => {
						const next = new Set( prev );
						next.delete( key );
						return next;
					} ),
			}
		);
	};

	const handleStatusChange = ( crawler, status ) => {
		if ( shouldConfirmBlock( crawler, status ) ) {
			setPendingBlock( {
				kind: 'single',
				crawler,
				crawlers: [ crawler ],
			} );
			return;
		}

		applyStatusChange( crawler, status );
	};

	// Master "Block" toggle over the selected rows: on = all blocked.
	const bulkActive =
		selectedCrawlers.length > 0 &&
		selectedCrawlers.every( ( c ) => c.status === 'blocked' );
	const isBulkUpdating = selectedCrawlers.some( ( c ) =>
		pendingIds.has( keyOf( c ) )
	);

	// One batch request instead of N individual PUTs. Bound rows are sent by
	// integer id, local (unbound) rows by catalogue code — the backend uses
	// whichever list applies to its mode.
	const applyBulkToggle = ( status ) => {
		const keys = selectedCrawlers.map( keyOf );
		setPendingIds( ( prev ) => new Set( [ ...prev, ...keys ] ) );

		const crawlerIds = selectedCrawlers
			.map( ( c ) => c.id )
			.filter( ( id ) => null !== id && undefined !== id );
		const codes = selectedCrawlers
			.map( ( c ) => c.code )
			.filter( ( code ) => null !== code && undefined !== code );

		batchStatusMutation.mutate(
			{ crawler_ids: crawlerIds, codes, status },
			{
				onSettled: () =>
					setPendingIds( ( prev ) => {
						const updated = new Set( prev );
						keys.forEach( ( key ) => updated.delete( key ) );
						return updated;
					} ),
			}
		);
	};

	const handleBulkToggle = () => {
		if ( selectedCrawlers.length === 0 || isBulkUpdating ) {
			return;
		}

		const status = bulkActive ? 'allowed' : 'blocked';
		// The gate is on the status, not the row: unblocking needs no warning, and
		// a selection is only stopped when the reserved row is actually in it.
		const reserved = selectedCrawlers.filter( ( c ) =>
			shouldConfirmBlock( c, status )
		);
		if ( reserved.length > 0 ) {
			setPendingBlock( { kind: 'bulk', crawlers: reserved } );
			return;
		}

		applyBulkToggle( status );
	};

	const confirmPendingBlock = () => {
		const intent = pendingBlock;
		setPendingBlock( null );

		if ( ! intent ) {
			return;
		}

		if ( 'bulk' === intent.kind ) {
			applyBulkToggle( 'blocked' );
			return;
		}

		applyStatusChange( intent.crawler, 'blocked' );
	};

	const cancelPendingBlock = () => setPendingBlock( null );

	// ── Row actions ──
	const copy = ( text ) => window.navigator?.clipboard?.writeText?.( text );
	// Deep-links to the Metrics tab pre-filtered to this crawler.
	const handleViewMetrics = ( crawler ) =>
		onTabSelect?.( 'metrics', { crawler: crawler?.name } );
	// "Copy Agent" and "Copy Directive" each show a copied state (Figma:
	// filled check) for a moment after the click, on that row's item only.
	const [ copiedKey, setCopiedKey ] = useState( null );
	const copiedTimer = useRef( null );
	useEffect( () => () => clearTimeout( copiedTimer.current ), [] );
	const markCopied = ( kind, crawler ) => {
		setCopiedKey( `${ kind }:${ keyOf( crawler ) }` );
		clearTimeout( copiedTimer.current );
		copiedTimer.current = setTimeout(
			() => setCopiedKey( null ),
			COPIED_STATE_MS
		);
	};
	const isCopied = ( kind, crawler ) =>
		copiedKey === `${ kind }:${ keyOf( crawler ) }`;
	const handleCopyAgent = ( crawler ) => {
		copy( crawler?.pattern ?? crawler?.user_agent ?? crawler?.name ?? '' );
		markCopied( 'agent', crawler );
	};
	const isAgentCopied = ( crawler ) => isCopied( 'agent', crawler );
	const handleCopyDirective = ( crawler ) => {
		const isBlocked = crawler?.status === 'blocked';
		copy(
			`User-agent: ${ crawler?.name ?? '' }\nDisallow:${
				isBlocked ? ' /' : ''
			}`
		);
		markCopied( 'directive', crawler );
	};
	const isDirectiveCopied = ( crawler ) => isCopied( 'directive', crawler );

	return {
		crawlers,
		isLoading: crawlersQuery.isLoading,
		unavailable: crawlersQuery.isError,
		filteredCrawlers,
		pagedCrawlers,
		total,
		rangeStart,
		rangeEnd,
		// Footer only when the set is more than the smallest page — hidden on the
		// empty state and no-results-with-filters, and kept on a larger page
		// size so its picker can always be switched back.
		showPagination: total > DEFAULT_PER_PAGE,
		perPage,
		setPerPage,
		perPageOptions: PER_PAGE_OPTIONS,
		canPrevPage: safePage > 1,
		canNextPage: safePage < pageCount,
		goPrevPage: () => setPage( ( p ) => Math.max( 1, p - 1 ) ),
		goNextPage: () => setPage( ( p ) => Math.min( pageCount, p + 1 ) ),
		filters,
		setFilters,
		showInactive,
		setShowInactive,
		handleStatusChange,
		isCrawlerUpdating: ( crawler ) =>
			pendingIds.has( crawler?.id ?? crawler?.code ),
		// selection
		isSelected,
		allSelected,
		selectedCount: selectedCrawlers.length,
		toggleSelect,
		toggleSelectAll,
		// bulk + actions
		bulkActive,
		isBulkUpdating,
		handleBulkToggle,
		// confirmation gate for the reserved-row block
		pendingBlock,
		confirmPendingBlock,
		cancelPendingBlock,
		handleViewMetrics,
		handleCopyAgent,
		isAgentCopied,
		isDirectiveCopied,
		handleCopyDirective,
	};
};
