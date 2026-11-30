import {
	useEffect,
	useMemo,
	useReducer,
	useRef,
	useState,
} from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { canManageNetwork } from 'lib/networkScope';
import { menuPageUrl } from 'lib/adminMenu';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { Flag } from 'components/Flag';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { getCountryName } from '../../../lib/countries';
import { getReasonPhrase } from '../../../lib/httpStatus';
import {
	FILTER_ORDER,
	GROUPED_COLUMNS,
	GROUP_VALUE_LABELS,
} from '../constants';
import { ActionDot } from '../components/ActionDot';
import { RowExpander } from '../components/RowExpander';
import { freshRowIds, searchFilter } from '../lib/logDisplay';
import { useBlockIpMutation } from './useBlockIpApi';
import { useRequestLogsQuery } from './useLiveTrafficApi';
import s from '../components/LiveTraffic/styles.module.css';

// The smallest page the picker offers, and the one the table opens with.
const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

const EMPTY_FILTERS = Object.fromEntries(
	FILTER_ORDER.map( ( key ) => [ key, '' ] )
);

const NO_IDS = new Set();

// Looked up, never chosen by a ternary between two `__()` calls, which the
// minifier folds into one call the extractor cannot read.
const EMPTY_LABEL = {
	filtered: __( 'No requests match the current filter' ),
	none: __( 'No requests recorded yet' ),
};

const BLOCK_LABEL = {
	idle: __( 'Block IP' ),
	pending: __( 'Blocking…' ),
};

/* Status-code badge tone: 2xx green, 3xx amber, everything else red. */
const responseTone = ( status ) => {
	const code = Number( status );
	if ( code >= 200 && code < 300 ) {
		return BadgeTones.SUCCESS;
	}
	if ( code >= 300 && code < 400 ) {
		return BadgeTones.CAUTION;
	}
	return BadgeTones.CRITICAL;
};

/**
 * @param {Object} [root0]
 * @param {Object} [root0.initialFilters] filters to open with, e.g. the address
 *                                        Whois Lookup's "Show in Live traffic" sent
 */
export const useLiveTraffic = ( { initialFilters } = {} ) => {
	const [ mode, setMode ] = useState( 'list' );

	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );

	const [ groupBy, setGroupBy ] = useState( '' );
	const [ filters, setFilters ] = useState( () => ( {
		...EMPTY_FILTERS,
		...initialFilters,
	} ) );
	// The toolbar's search box, kept apart from the Filters panel's fields:
	// it stands for `ip` or `url` depending on what was typed (`searchFilter`).
	const [ search, setSearch ] = useState( '' );

	const [ refresh, triggerRefresh ] = useReducer( ( x ) => x + 1, 0 );

	const [ expandedId, setExpandedId ] = useState( null );

	const params = useMemo( () => {
		const p = { page, per_page: perPage };
		if ( groupBy ) {
			p.group_by = groupBy;
		}
		for ( const key of FILTER_ORDER ) {
			const value = filters[ key ];
			if ( value !== '' && value !== null && value !== undefined ) {
				p[ key ] = value;
			}
		}
		// The search box is the latest word on the field it stands for, so it
		// replaces a value the Filters panel set for the same field.
		const searched = searchFilter( search );
		if ( searched ) {
			p[ searched.key ] = searched.value;
		}
		return p;
	}, [ page, perPage, filters, groupBy, search ] );

	const query = useRequestLogsQuery( params, refresh );

	const rows = Array.isArray( query.data?.data ) ? query.data.data : [];
	const total = Number.isFinite( query.data?.total ) ? query.data.total : 0;

	useEffect( () => {
		if ( query.data?.mode === 'grouped' ) {
			setMode( 'grouped' );
		} else if ( query.data ) {
			setMode( 'list' );
		}
	}, [ query.data ] );

	useEffect( () => {
		setExpandedId( null );
	}, [ page, perPage, filters, groupBy, search, refresh ] );

	// New-row highlight. Each view — one set of filters, grouping, search, page
	// and page size — starts from its first read, which marks nothing; every
	// later read of the same view (Refresh) marks the rows that arrived since.
	// The marks last until the next read replaces them. The read Refresh asks
	// for shows the previous answer as a placeholder until it lands, which is
	// not a read of its own.
	const viewKey = JSON.stringify( params );
	const seen = useRef( { view: null, max: null } );
	const [ newIds, setNewIds ] = useState( NO_IDS );

	useEffect( () => {
		if ( ! query.data || query.isPlaceholderData ) {
			return;
		}
		const list =
			'grouped' !== query.data.mode && Array.isArray( query.data.data )
				? query.data.data
				: [];
		if ( seen.current.view !== viewKey ) {
			// An empty first read still opens the view: a row that arrives
			// next is new, so the baseline is an id below every real one.
			seen.current = {
				view: viewKey,
				max: freshRowIds( list, null ).max ?? 0,
			};
			setNewIds( NO_IDS );
			return;
		}
		const fresh = freshRowIds( list, seen.current.max );
		seen.current = { view: viewKey, max: fresh.max };
		setNewIds( fresh.ids.size > 0 ? fresh.ids : NO_IDS );
	}, [ query.data, query.isPlaceholderData, viewKey ] );

	const isNewRow = ( row ) => newIds.has( String( row?.id ) );

	const toggleExpanded = ( row ) => {
		if ( ! row?.id ) {
			return;
		}
		setExpandedId( ( prev ) => ( prev === row.id ? null : row.id ) );
	};

	const applyFilters = ( next ) => {
		setFilters( { ...EMPTY_FILTERS, ...next } );
		setPage( 1 );
	};

	const handleSearch = ( text ) => {
		setSearch( text );
		setPage( 1 );
	};

	const handleGroupChange = ( value ) => {
		setGroupBy( value );
		setPage( 1 );
		setMode( value ? 'grouped' : 'list' );
	};

	const handlePerPageChange = ( value ) => {
		setPerPage( Number( value ) || DEFAULT_PER_PAGE );
		setPage( 1 );
	};

	// An expanded row's "View recent requests": the log narrowed to that
	// address alone, from its first page, with the row closed.
	const viewRecentRequests = ( ip ) => {
		if ( ! ip ) {
			return;
		}
		setFilters( { ...EMPTY_FILTERS, ip } );
		setSearch( '' );
		setPage( 1 );
		setExpandedId( null );
	};

	// Its toast reports the block or its failure, as on every Tools tab.
	const block = useBlockIpMutation();

	// Blocking an IP writes an access rule, and the rule set is the network's
	// one firewall — `/waf-access-rules/manual-block-ip` refuses a subsite
	// administrator. Without this the button was on screen and did nothing.
	const canBlockIp = canManageNetwork();

	const handleBlockIP = ( ip ) => {
		if ( ! ip || ! canBlockIp ) {
			return;
		}
		block.mutate( ip );
	};

	const blockingIp = block.isPending ? block.variables : null;

	// Once this host is proxied the edge does the logging and the local recorder
	// stands down (`WafKernel::register()`), so the table stops filling.
	const { data: installationStatus } = useInstallationStatusQuery();

	const isGrouped = mode === 'grouped';
	const hasFilter =
		Object.values( filters ).some( ( v ) => v !== '' ) ||
		null !== searchFilter( search );

	let emptyLabel = null;
	if ( rows.length === 0 ) {
		emptyLabel = EMPTY_LABEL[ hasFilter ? 'filtered' : 'none' ];
	}

	const groupedColumns = [
		{
			key: 'group',
			header: GROUP_VALUE_LABELS[ groupBy ] || GROUPED_COLUMNS[ 0 ].label,
			className: s.colGroup,
			headClassName: s.headCell,
			cellClassName: s.cellText,
			truncate: true,
			render: ( row ) => {
				if ( row.group_by === 'system_type' ) {
					return <ActionDot action={ row.group_value } />;
				}
				// A status code is named as on every other screen: "404 Not Found".
				if ( row.group_by === 'response_status' && row.group_value ) {
					return getReasonPhrase( row.group_value );
				}
				return row.group_value || '—';
			},
		},
		{
			key: 'requests',
			header: GROUPED_COLUMNS[ 1 ].label,
			className: s.colCount,
			headClassName: s.headCell,
			cellClassName: s.cellText,
			truncate: true,
			render: ( row ) => row.requests,
		},
		{
			key: 'proxied',
			header: GROUPED_COLUMNS[ 2 ].label,
			className: s.colCount,
			headClassName: s.headCell,
			render: ( row ) => (
				<Badge tone={ BadgeTones.SUCCESS }>{ row.proxied }</Badge>
			),
		},
		{
			key: 'blocked',
			header: GROUPED_COLUMNS[ 3 ].label,
			className: s.colCount,
			headClassName: s.headCell,
			render: ( row ) => (
				<Badge tone={ BadgeTones.CRITICAL }>{ row.blocked }</Badge>
			),
		},
		{
			key: 'challenged',
			header: GROUPED_COLUMNS[ 4 ].label,
			className: s.colCount,
			headClassName: s.headCell,
			render: ( row ) => (
				<Badge tone={ BadgeTones.CAUTION }>{ row.challenged }</Badge>
			),
		},
		{
			key: 'lastSeen',
			header: GROUPED_COLUMNS[ 5 ].label,
			className: s.colTime,
			headClassName: s.headCell,
			cellClassName: s.cellText,
			truncate: true,
			render: ( row ) => formatDateTimeStamp( row.last_seen ),
		},
		// The action column exists only in the IP grouping, the one whose rows
		// can carry Block IP. It is dropped as well for an administrator who
		// cannot manage the network: access rules are the network's one
		// firewall, so the route refuses the write and the button would be inert.
		...( canBlockIp && 'ip' === groupBy
			? [
					{
						// Only a row with a real group_value gets the button; a row
						// without one renders an empty cell of the same fixed width.
						key: 'action',
						header: '',
						className: s.colAction,
						render: ( row ) =>
							row.group_by === 'ip' && !! row.group_value ? (
								<Button
									variant="dangerSubtle"
									disabled={ blockingIp === row.group_value }
									onClick={ () =>
										handleBlockIP( row.group_value )
									}
								>
									{
										BLOCK_LABEL[
											blockingIp === row.group_value
												? 'pending'
												: 'idle'
										]
									}
								</Button>
							) : null,
					},
			  ]
			: [] ),
	];

	const ungroupedColumns = [
		{
			// No title: the row's expand control. Its wrapper also carries the
			// row's state, which the stylesheet reads to tint the whole row
			// (`.rowExpanded`, `.rowNew`).
			key: 'expand',
			header: '',
			className: s.colExpand,
			render: ( row ) => {
				const isExpanded = expandedId === row.id;
				return (
					<span
						className={ classNames(
							s.expandCell,
							isExpanded && s.rowExpanded,
							! isExpanded && isNewRow( row ) && s.rowNew
						) }
					>
						<RowExpander
							expanded={ isExpanded }
							onClick={ () => toggleExpanded( row ) }
							label={ __( 'Request details' ) }
						/>
					</span>
				);
			},
		},
		{
			key: 'location',
			header: __( 'Location' ),
			className: s.colLocation,
			headClassName: s.headCell,
			render: ( row ) => (
				<span className={ s.location }>
					<Flag code={ row.country } size={ 22 } round />
					<TruncatedLabel
						bare
						className={ s.cellText }
						text={ row.country || '—' }
					/>
				</span>
			),
		},
		{
			key: 'url',
			header: __( 'URL' ),
			className: s.colUrl,
			headClassName: s.headCell,
			render: ( row ) => (
				<TruncatedLabel
					interactive
					text={ row.uri }
					className={ s.urlLabel }
				/>
			),
		},
		{
			key: 'time',
			header: __( 'Time' ),
			className: s.colTime,
			headClassName: s.headCell,
			cellClassName: s.cellText,
			truncate: true,
			render: ( row ) => formatDateTimeStamp( row.created_at ),
		},
		{
			key: 'ip',
			header: __( 'IP address' ),
			className: s.colIp,
			headClassName: s.headCell,
			render: ( row ) => (
				<>
					<TruncatedLabel
						bare
						className={ s.cellText }
						text={ row.ip || '—' }
					/>
					<TruncatedLabel
						bare
						className={ s.cellSecondary }
						text={
							row.country
								? getCountryName( row.country )
								: __( 'Unknown' )
						}
					/>
				</>
			),
		},
		{
			key: 'status',
			header: __( 'Status' ),
			className: s.colStatus,
			headClassName: classNames( s.headCell, s.headCentered ),
			render: ( row ) =>
				row.response_status ? (
					<Badge
						tone={ responseTone( row.response_status ) }
						className={ s.statusBadge }
					>
						<TruncatedLabel
							bare
							text={ getReasonPhrase( row.response_status ) }
						/>
					</Badge>
				) : (
					<span className={ s.cellText }>—</span>
				),
		},
	];

	return {
		loggingOnEdge: !! installationStatus?.edge_logging,
		// Where the edge's own request log is read: Analytics → Real-time HTTP,
		// off the admin menu (null where this screen has no such entry).
		edgeLogUrl: menuPageUrl( document, 'durabl-analytics', {
			subpage: 'realtime',
		} ),
		rows,
		loading: query.isLoading,
		unavailable: query.isError,
		isGrouped,
		columns: isGrouped ? groupedColumns : ungroupedColumns,
		emptyLabel,
		pagination: {
			rangeStart: total === 0 ? 0 : ( page - 1 ) * perPage + 1,
			rangeEnd: Math.min( page * perPage, total ),
			total,
			canGoPrev: page > 1,
			canGoNext: page * perPage < total,
			onPrev: () => setPage( ( p ) => Math.max( 1, p - 1 ) ),
			onNext: () => setPage( ( p ) => p + 1 ),
			// Shown once there is more than one smallest page, so the picker
			// stays reachable after a larger size swallowed every row.
			show: total > DEFAULT_PER_PAGE,
			perPageOptions: PER_PAGE_OPTIONS,
			perPage,
			onPerPageChange: handlePerPageChange,
		},
		groupBy,
		filters,
		search,
		expandedId,
		toggleExpanded,
		newIds,
		// The rows DataTable tints (`isRowActive`), which also lets the tint
		// reach over the card's side padding; the stylesheet picks the colour.
		isRowTinted: ( row ) => expandedId === row.id || isNewRow( row ),
		applyFilters,
		handleSearch,
		handleGroupChange,
		viewRecentRequests,
		triggerRefresh,
	};
};
