import { useMemo, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { menuPageUrl } from 'lib/adminMenu';
import { DEFAULT_PERIOD } from 'constants/periods';
import { useCrawlReportSource } from 'hooks/useCrawlReportSource';
import {
	crawlerCategory,
	crawlerCompany,
	crawlerName,
	shouldConfirmBlock,
} from 'lib/crawlerCatalogue';
import {
	useDashboardCrawlersQuery,
	useUpdateDashboardCrawlerStatusMutation,
} from './useCrawlControlApi';

// The card shares a row with Requests Trend; "View all" opens the full list.
const MAX_ROWS = 5;

// Build a select's options from the distinct values of a field across the
// fetched crawlers (sorted), prefixed with an "all" reset entry. Values are the
// raw field values so the client-side filter can match them exactly.
/**
 * Distinct field values → select options, prefixed with an "all" reset entry.
 *
 * The option **value** is the raw catalogue field, because that is what the rows
 * are filtered on; `labelOf` only decides what is shown, which is why the sort
 * runs on the label rather than the value.
 *
 * @param {Array}    rows     catalogue rows.
 * @param {string}   field    the row field the option value comes from.
 * @param {string}   allLabel label of the leading "all" reset entry.
 * @param {Function} labelOf  `( row ) => string` display label for a row.
 * @return {Array} `{ value, label }` options.
 */
const toOptions = ( rows, field, allLabel, labelOf ) => {
	const seen = new Map();

	rows.forEach( ( row ) => {
		const value = row[ field ];
		if ( value && ! seen.has( value ) ) {
			seen.set( value, labelOf( row ) );
		}
	} );

	return [
		{ value: '', label: allLabel },
		...[ ...seen.entries() ]
			.map( ( [ value, label ] ) => ( { value, label } ) )
			.sort( ( a, b ) => a.label.localeCompare( b.label ) ),
	];
};

const fmtCount = ( n ) => {
	const num = Number( n ) || 0;
	if ( num >= 1_000_000 ) {
		return ( num / 1_000_000 ).toFixed( 1 ).replace( /\.0$/, '' ) + 'M';
	}
	if ( num >= 1_000 ) {
		return ( num / 1_000 ).toFixed( 1 ).replace( /\.0$/, '' ) + 'K';
	}
	return String( num );
};

const mapCrawler = ( crawler ) => ( {
	// Bound rows carry an integer id (used by the remote status mutation);
	// local rows carry a catalogue code (used by the local mutation). Keep both.
	id: crawler.id,
	code: crawler.code,
	name: crawler.name,
	company: crawler.company,
	category: crawler.category,
	active: crawler.status !== 'blocked',
	allowed: fmtCount( crawler.success_requests ),
	blocked: fmtCount( crawler.blocked_requests ),
	// Raw { period, value } points — MiniChart (shared with the Crawl Control
	// page's table) does its own date formatting off `period`, same as
	// CrawlerRow.
	history: Array.isArray( crawler.requests_history )
		? crawler.requests_history
		: [],
} );

export const useCrawlControl = ( { period = DEFAULT_PERIOD } = {} ) => {
	const [ pendingId, setPendingId ] = useState( null );
	// A block parked until it is confirmed; null means nothing is parked.
	const [ pendingBlock, setPendingBlock ] = useState( null );

	// UI filter state (reflects what's in the dropdowns)
	const [ crawlerValue, setCrawlerValue ] = useState( '' );
	const [ operatorValue, setOperatorValue ] = useState( '' );
	const [ categoryValue, setCategoryValue ] = useState( '' );

	// Applied filter state (drives the query — only updates on Apply)
	const [ appliedCrawler, setAppliedCrawler ] = useState( '' );
	const [ appliedOperator, setAppliedOperator ] = useState( '' );
	const [ appliedCategory, setAppliedCategory ] = useState( '' );

	// The /ai-crawlers list isn't server-filterable beyond `period`, so we
	// fetch once per period and filter client-side — same as the full Crawl
	// Control page.
	const {
		data: rawData,
		isError,
		isLoading,
	} = useDashboardCrawlersQuery( { period } );

	const updateStatus = useUpdateDashboardCrawlerStatusMutation();

	// "View all" opens the full list on the source this card reads, off the admin
	// menu (null where this screen has no Crawl Control entry). An unresolved
	// source is sent as `auto`, which the page resolves the same way.
	const { source: reportSource } = useCrawlReportSource();
	const viewAllUrl = useMemo(
		() =>
			menuPageUrl( document, 'durabl-crawl-control', {
				subpage: 'crawlers',
				report_source: reportSource ?? 'auto',
			} ),
		[ reportSource ]
	);

	// Full mapped list (drives both the filter options and the filtered rows).
	const allRows = useMemo(
		() =>
			Array.isArray( rawData?.data )
				? rawData.data.map( mapCrawler )
				: [],
		[ rawData ]
	);

	// Filter dropdown options derived from the live data so their values match.
	const crawlerOptions = useMemo(
		() => toOptions( allRows, 'name', __( 'All Crawlers' ), crawlerName ),
		[ allRows ]
	);
	const operatorOptions = useMemo(
		() =>
			toOptions(
				allRows,
				'company',
				__( 'All Operators' ),
				crawlerCompany
			),
		[ allRows ]
	);
	const categoryOptions = useMemo(
		() =>
			toOptions(
				allRows,
				'category',
				__( 'All Categories' ),
				crawlerCategory
			),
		[ allRows ]
	);

	// Client-side filter (exact match on the applied values), then cap rows.
	const rows = useMemo(
		() =>
			allRows
				.filter(
					( row ) =>
						( ! appliedCrawler || row.name === appliedCrawler ) &&
						( ! appliedOperator ||
							row.company === appliedOperator ) &&
						( ! appliedCategory ||
							row.category === appliedCategory )
				)
				.slice( 0, MAX_ROWS ),
		[ allRows, appliedCrawler, appliedOperator, appliedCategory ]
	);

	const isFiltered = Boolean(
		appliedCrawler || appliedOperator || appliedCategory
	);

	const handleReset = () => {
		setCrawlerValue( '' );
		setOperatorValue( '' );
		setCategoryValue( '' );
	};

	// Closing the panel is the caller's job now (FiltersToggle owns that
	// state) — it calls this then closes itself.
	const handleApply = () => {
		setAppliedCrawler( crawlerValue );
		setAppliedOperator( operatorValue );
		setAppliedCategory( categoryValue );
	};

	const applyToggleActive = ( crawler, currentActive ) => {
		// Bound rows key on integer id; local rows on catalogue code.
		const key = crawler?.id ?? crawler?.code;
		if ( null === key || undefined === key ) {
			return;
		}

		setPendingId( key );
		updateStatus.mutate(
			{
				crawler_id: crawler.id,
				code: crawler.code,
				status: currentActive ? 'blocked' : 'allowed',
			},
			{ onSettled: () => setPendingId( null ) }
		);
	};

	// Blocking a reserved row (Unknown Bots, Other Crawlers) reaches clients the
	// operator never sees listed, so this card asks first exactly as the Crawl
	// Control table does — the list and the switch are the same on both screens.
	const handleToggleActive = ( crawler, currentActive ) => {
		// The switch here reads "allowed", so turning it off is the block: the gate
		// is on the resulting status, never on the click.
		const status = currentActive ? 'blocked' : 'allowed';

		if ( shouldConfirmBlock( crawler, status ) ) {
			setPendingBlock( {
				crawler,
				currentActive,
				crawlers: [ crawler ],
			} );
			return;
		}

		applyToggleActive( crawler, currentActive );
	};

	const confirmPendingBlock = () => {
		const intent = pendingBlock;
		setPendingBlock( null );

		if ( ! intent ) {
			return;
		}

		applyToggleActive( intent.crawler, intent.currentActive );
	};

	// Nothing to undo: applyToggleActive is what raises the row's pending state,
	// and it has not run yet.
	const cancelPendingBlock = () => setPendingBlock( null );

	return {
		rows,
		period,
		isLoading,
		isError,
		isFiltered,
		viewAllUrl,
		// Allow/Block works in both modes: bound sites proxy the platform,
		// unbound sites persist locally and are enforced by AiCrawlerFirewall.
		showControls: true,
		pendingId,
		crawlerOptions,
		operatorOptions,
		categoryOptions,
		crawlerValue,
		setCrawlerValue,
		operatorValue,
		setOperatorValue,
		categoryValue,
		setCategoryValue,
		handleReset,
		handleApply,
		handleToggleActive,
		pendingBlock,
		confirmPendingBlock,
		cancelPendingBlock,
	};
};
