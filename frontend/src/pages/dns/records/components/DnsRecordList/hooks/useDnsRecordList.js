import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { PencilLucideIcon, Trash2Icon } from 'assets/icons';
import { Badge, BadgeTones } from 'components/Badge';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { dnsProxyRecordTypes } from 'lib/utils';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { DNS_RECORD_TYPES, TTL_SELECT_OPTIONS } from '../../../constants';
import {
	useDnsRecordsQuery,
	useDeleteDnsRecordMutation,
	useBulkDeleteDnsRecordsMutation,
} from '../../../hooks/useDnsRecordsApi';
import { pageWindow, pagerState } from './recordsPage';
import {
	isExportAvailable,
	isZoneReadRefused,
	keepsRecordControls,
	recordsEmptyLabel,
} from './recordsEmptyLabel';
import styles from '../styles.module.css';

const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

const TYPE_OPTIONS = [
	{ value: '', label: __( 'All types' ) },
	...Object.values( DNS_RECORD_TYPES ).map( ( value ) => ( {
		value,
		label: value,
	} ) ),
];

const STATUS_OPTIONS = [
	{ value: '', label: __( 'All statuses' ) },
	{ value: 'true', label: __( 'Proxied' ) },
	{ value: 'false', label: __( 'DNS only' ) },
];

const getTTLLabel = ( value ) => {
	const option = Object.values( TTL_SELECT_OPTIONS ).find(
		( opt ) => opt.value === value
	);
	return option ? option.label : String( value );
};

// Looked up, never chosen by a ternary between two `__()` calls, which the
// minifier folds into one call the extractor cannot read.
const PROXY_STATUS_LABEL = {
	proxied: __( 'Proxied' ),
	dnsOnly: __( 'DNS only' ),
};

// Proxied in the accent tone, DNS only in the shared grey (the design's AFTER
// board, Pages Edits 4 p. 11).
const PROXY_STATUS_TONE = {
	proxied: BadgeTones.ACCENT,
	dnsOnly: BadgeTones.SILVER,
};

const ProxyStatusBadge = ( { type, proxyStatus } ) => {
	const state =
		dnsProxyRecordTypes.includes( type ) && !! proxyStatus
			? 'proxied'
			: 'dnsOnly';
	return (
		<Badge tone={ PROXY_STATUS_TONE[ state ] }>
			{ PROXY_STATUS_LABEL[ state ] }
		</Badge>
	);
};

/**
 * Business hook for the whole Records tab: search/filter/sort state, the
 * paginated query, row selection + bulk delete, and the add/edit form and
 * single-delete confirm state. One hook owns it all — the toolbar and table
 * share sort/selection state too tightly to split across separate hooks.
 *
 * `readOnly` (no active subscription, zone still bound): the records are listed,
 * searched and exported, but every write is withheld — no selection, no row
 * actions, no add/import (the routes would answer 402 anyway). Export is withdrawn
 * only when the read failed (`exportAvailable`); a refusal is then the table's
 * empty state.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.readOnly] list without the write controls.
 */
export const useDnsRecordList = ( { readOnly = false } = {} ) => {
	const [ page, setPage ] = useState( 0 );
	const [ perPage, setPerPageState ] = useState( DEFAULT_PER_PAGE );
	const [ search, setSearch ] = useState( '' );
	const [ typeFilter, setTypeFilter ] = useState( '' );
	const [ statusFilter, setStatusFilter ] = useState( '' );
	// { by, dir } | null — sorts only the currently-loaded page, matching the
	// prior AdvanceTable behavior (manualSorting: false re-sorted whatever
	// page was already fetched, not the full result set).
	const [ sort, setSort ] = useState( null );
	const [ selectedIds, setSelectedIds ] = useState( () => new Set() );

	const [ formState, setFormState ] = useState( null );
	const [ deleteTarget, setDeleteTarget ] = useState( null );
	const [ isBulkDeleteOpen, setIsBulkDeleteOpen ] = useState( false );

	useEffect( () => {
		setPage( 0 );
	}, [ search, typeFilter, statusFilter ] );

	// A new page size starts over at the first page, which the old window's
	// offset may lie past.
	const setPerPage = ( value ) => {
		setPerPageState( Number( value ) );
		setPage( 0 );
	};

	const params = {
		...pageWindow( page, perPage ),
		search: search || undefined,
		type: typeFilter || undefined,
		proxy_status: statusFilter || undefined,
	};

	const { data, isLoading, isError, error } = useDnsRecordsQuery( params, {
		readOnly,
	} );
	const totalCount = data?.totalCount ?? 0;

	const emptyLabel = recordsEmptyLabel( { isError, error, readOnly } );
	// A refusal of the lapsed read is shown as the table's answer, not as the
	// "Data unavailable" block, which would drop the label that explains it.
	const refused = isZoneReadRefused( { isError, error, readOnly } );
	const exportAvailable = isExportAvailable( { isError, readOnly } );

	const rows = useMemo( () => {
		const fetchedRows = data?.data ?? [];
		if ( ! sort ) {
			return fetchedRows;
		}
		const dir = sort.dir === 'desc' ? -1 : 1;
		return [ ...fetchedRows ].sort( ( a, b ) => {
			const av = a[ sort.by ];
			const bv = b[ sort.by ];
			if ( av === bv ) {
				return 0;
			}
			return av > bv ? dir : -dir;
		} );
	}, [ data, sort ] );

	const handleSort = ( key ) =>
		setSort( ( prev ) => {
			if ( ! prev || prev.by !== key ) {
				return { by: key, dir: 'asc' };
			}
			return prev.dir === 'asc' ? { by: key, dir: 'desc' } : null;
		} );

	// ── Selection (bulk delete) ──────────────────────────────────────────────
	const isSelected = ( row ) => selectedIds.has( row.id );
	const toggleSelected = ( row ) =>
		setSelectedIds( ( prev ) => {
			const next = new Set( prev );
			if ( next.has( row.id ) ) {
				next.delete( row.id );
			} else {
				next.add( row.id );
			}
			return next;
		} );
	const allSelected =
		rows.length > 0 && rows.every( ( row ) => selectedIds.has( row.id ) );
	const toggleAllSelected = () =>
		setSelectedIds( ( prev ) => {
			if (
				rows.length > 0 &&
				rows.every( ( row ) => prev.has( row.id ) )
			) {
				return new Set();
			}
			return new Set( rows.map( ( row ) => row.id ) );
		} );

	// `selectedIds` can outlive the page it was built from (a filter/sort
	// change swaps `rows` under it, a row can be deleted individually while
	// checked) — everything that acts on "the selection" reads only the
	// intersection with what's actually on screen, so a bulk delete can never
	// target a row the user can no longer see.
	const selectedRows = useMemo(
		() => rows.filter( ( row ) => selectedIds.has( row.id ) ),
		[ rows, selectedIds ]
	);

	// ── Add / edit form ──────────────────────────────────────────────────────
	const openAddForm = () => setFormState( { mode: 'add' } );
	const openEditForm = ( record ) => setFormState( { mode: 'edit', record } );
	const closeForm = () => setFormState( null );

	// ── Single delete ────────────────────────────────────────────────────────
	const deleteMutation = useDeleteDnsRecordMutation();
	const requestDelete = ( record ) => setDeleteTarget( record );
	const cancelDelete = () => setDeleteTarget( null );
	const confirmDelete = () => {
		if ( ! deleteTarget ) {
			return;
		}
		deleteMutation.mutate(
			{ id: deleteTarget.id },
			{
				onSuccess: () => {
					setDeleteTarget( null );
					setSelectedIds( ( prev ) => {
						if ( ! prev.has( deleteTarget.id ) ) {
							return prev;
						}
						const next = new Set( prev );
						next.delete( deleteTarget.id );
						return next;
					} );
				},
			}
		);
	};

	// ── Bulk delete ──────────────────────────────────────────────────────────
	const bulkDeleteMutation = useBulkDeleteDnsRecordsMutation();
	const openBulkDelete = () => setIsBulkDeleteOpen( true );
	const cancelBulkDelete = () => setIsBulkDeleteOpen( false );
	const confirmBulkDelete = async () => {
		const ids = selectedRows.map( ( row ) => row.id );
		if ( ! ids.length ) {
			return;
		}
		try {
			if ( ids.length === 1 ) {
				await deleteMutation.mutateAsync( { id: ids[ 0 ] } );
			} else {
				await bulkDeleteMutation.mutateAsync( { ids } );
			}
			setSelectedIds( new Set() );
			setIsBulkDeleteOpen( false );
		} catch {
			// Failure is surfaced by the global mutation error toast; keep the
			// dialog open so the user can retry.
		}
	};

	const columns = useMemo(
		() => [
			{
				key: 'type',
				header: __( 'Type' ),
				sortable: true,
				className: styles.colType,
				render: ( row ) => row.type,
			},
			{
				key: 'name',
				header: __( 'Name' ),
				sortable: true,
				className: styles.colName,
				truncate: true,
				render: ( row ) => row.name,
			},
			{
				key: 'content',
				header: __( 'Value' ),
				sortable: true,
				className: styles.colValue,
				render: ( row ) => (
					<TruncatedLabel
						bare
						className={ styles.valueCell }
						text={ row.content }
					/>
				),
			},
			{
				key: 'proxy_status',
				header: __( 'Proxy status' ),
				sortable: true,
				className: styles.colProxy,
				render: ( row ) => (
					<ProxyStatusBadge
						type={ row.type }
						proxyStatus={ row.proxy_status }
					/>
				),
			},
			{
				key: 'ttl',
				header: __( 'TTL' ),
				sortable: true,
				className: styles.colTtl,
				render: ( row ) => getTTLLabel( row.ttl ),
			},
			{
				key: 'actions',
				header: '',
				className: styles.colActions,
				render: ( row ) => (
					<div className={ styles.actionsCell }>
						{ /* Figma's 20px glyphs at a 1.3px stroke. */ }
						<RowActionsMenu
							label={ __( 'Record actions' ) }
							hug
							items={ [
								{
									key: 'edit',
									label: __( 'Edit' ),
									icon: (
										<PencilLucideIcon
											size={ 20 }
											strokeWidth={ 1.56 }
										/>
									),
									onClick: () => openEditForm( row ),
								},
								{
									key: 'delete',
									label: __( 'Delete' ),
									icon: (
										<Trash2Icon
											size={ 20 }
											strokeWidth={ 1.56 }
										/>
									),
									onClick: () => requestDelete( row ),
								},
							] }
						/>
					</div>
				),
			},
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[]
	);
	const visibleColumns = useMemo(
		() =>
			readOnly
				? columns.filter( ( column ) => 'actions' !== column.key )
				: columns,
		[ columns, readOnly ]
	);

	const pager = pagerState( {
		page,
		perPage,
		totalCount,
		smallestPage: DEFAULT_PER_PAGE,
	} );
	const selectedCount = selectedRows.length;

	return {
		// table
		readOnly,
		exportAvailable,
		columns: visibleColumns,
		rows,
		isLoading,
		unavailable: isError && ! refused,
		keepControls: keepsRecordControls( { isError, error } ),
		getRowKey: ( row ) => String( row.id ),
		emptyLabel,
		sort,
		onSort: handleSort,
		selection: readOnly
			? undefined
			: {
					isSelected,
					onToggle: toggleSelected,
					allSelected,
					onToggleAll: toggleAllSelected,
					rowLabel: __( 'Select row' ),
					allLabel: __( 'Select all rows' ),
			  },
		onRowClick: readOnly ? undefined : toggleSelected,
		pagination: {
			...pager,
			total: totalCount,
			onPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
			onNext: () => setPage( ( p ) => p + 1 ),
			perPageOptions: PER_PAGE_OPTIONS,
			perPage,
			onPerPageChange: setPerPage,
		},

		// toolbar
		search,
		handleSearch: setSearch,
		typeFilter,
		handleType: setTypeFilter,
		typeOptions: TYPE_OPTIONS,
		statusFilter,
		handleStatus: setStatusFilter,
		statusOptions: STATUS_OPTIONS,
		selectedCount: readOnly ? 0 : selectedCount,
		bulkDeleteLabel: sprintf(
			/* translators: %d: number of selected records */
			_n( 'Delete %d record', 'Delete %d records', selectedCount ),
			selectedCount
		),
		isBulkDeleteOpen,
		openBulkDelete,
		cancelBulkDelete,
		confirmBulkDelete,
		isBulkDeleting:
			deleteMutation.isPending || bulkDeleteMutation.isPending,

		// add/edit form
		formState,
		openAddForm,
		closeForm,

		// single delete
		deleteTarget,
		cancelDelete,
		confirmDelete,
		isDeleting: deleteMutation.isPending,
	};
};
