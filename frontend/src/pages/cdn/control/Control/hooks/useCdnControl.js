import { useState, useEffect, useMemo, useRef } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { queryKeys } from 'lib/queryKeys';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import {
	useCdnSettingsQuery,
	useCdnFilesQuery,
	useCdnSyncStatusQuery,
	useCdnRefreshStatusQuery,
	useCdnScanStatusQuery,
	useCdnStorageQuery,
	useSetCdnEnabledMutation,
	useSetCdnLinkReplacementMutation,
} from '../../hooks/useCdnControlApi';
import {
	linkReplacementBlock,
	linkReplacementLocked,
	linksReady,
	storageHost,
} from './linkReplacement';
import { CustomHostStatuses } from '../../components/CdnCustomHost/hooks/customHost';

const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;
const SEARCH_DEBOUNCE_MS = 300;

export const useCdnControl = () => {
	const settingsQuery = useCdnSettingsQuery();
	const [ cdnEnabled, setCdnEnabled ] = useState( false );
	const [ replaceLinks, setReplaceLinks ] = useState( false );

	useEffect( () => {
		const data = settingsQuery.data?.data;
		if ( data ) {
			setCdnEnabled( !! data.enabled );
			setReplaceLinks( !! data.replace_links );
		}
	}, [ settingsQuery.data ] );

	const storageQuery = useCdnStorageQuery();
	const storageMissing =
		storageQuery.isSuccess && null === storageQuery.data?.data;
	// A storage was created before and deleted since: the notice says so rather
	// than that no storage exists yet.
	const storageReleased = !! settingsQuery.data?.data?.storage_released;
	// The installation's own storage host: no connected domain is needed.
	const host = storageHost(
		settingsQuery.data?.data,
		storageQuery.data?.data
	);
	// Only an active custom host serves asset links; until then the storage
	// host does.
	const customHostActive =
		CustomHostStatuses.ACTIVE ===
		storageQuery.data?.data?.custom_host?.status;
	const hostLoading =
		! host && ( settingsQuery.isLoading || storageQuery.isLoading );
	// Unknown, not absent: neither read answered, so "no storage yet" would be
	// a guess.
	const hostUnavailable =
		! host &&
		! hostLoading &&
		settingsQuery.isError &&
		! storageQuery.isSuccess;

	const enabledMutation = useSetCdnEnabledMutation();
	const linkReplacementMutation = useSetCdnLinkReplacementMutation();

	const enabledPending = enabledMutation.isPending;
	const replaceLinksPending = linkReplacementMutation.isPending;

	const handleCdnToggle = () => {
		if ( enabledPending ) {
			return;
		}

		const next = ! cdnEnabled;
		setCdnEnabled( next );
		enabledMutation.mutate(
			{ enabled: next },
			{ onError: () => setCdnEnabled( ! next ) }
		);
	};

	const qc = useQueryClient();
	const refreshStatusQuery = useCdnRefreshStatusQuery();
	const refreshStatus = refreshStatusQuery.data?.data ?? null;
	const isRefreshing = refreshStatus?.state === 'running';

	const scanStatusQuery = useCdnScanStatusQuery();
	const scanStatus = scanStatusQuery.data?.data ?? null;
	const isScanning = scanStatus?.state === 'running';

	// The counters move while a scan or a push runs, so they are polled with it.
	const syncStatusQuery = useCdnSyncStatusQuery( {
		polling: isRefreshing || isScanning,
	} );
	const syncStatus = syncStatusQuery.data?.data ?? null;
	const failedCount = syncStatus?.failed || 0;

	// Why link replacement cannot be switched on (`null` when it can).
	const replaceLinksBlock = linkReplacementBlock( {
		cdnEnabled,
		host,
		ready: linksReady( settingsQuery.data?.data, syncStatus ),
	} );
	const replaceLinksDisabled =
		settingsQuery.isLoading ||
		replaceLinksPending ||
		enabledPending ||
		linkReplacementLocked( { replaceLinks, block: replaceLinksBlock } );

	const handleReplaceLinksToggle = () => {
		if ( replaceLinksDisabled ) {
			return;
		}

		const next = ! replaceLinks;
		setReplaceLinks( next );
		linkReplacementMutation.mutate(
			{ enabled: next },
			{ onError: () => setReplaceLinks( ! next ) }
		);
	};

	const wasRefreshing = useRef( false );
	useEffect( () => {
		if ( wasRefreshing.current && ! isRefreshing ) {
			qc.invalidateQueries( { queryKey: queryKeys.cdnSyncStatus() } );
			qc.invalidateQueries( { queryKey: [ 'cdnFiles' ] } );
		}
		wasRefreshing.current = isRefreshing;
	}, [ isRefreshing, qc ] );

	const wasScanning = useRef( false );
	useEffect( () => {
		if ( wasScanning.current && ! isScanning ) {
			qc.invalidateQueries( { queryKey: queryKeys.cdnSyncStatus() } );
			qc.invalidateQueries( { queryKey: [ 'cdnFiles' ] } );
		}
		wasScanning.current = isScanning;
	}, [ isScanning, qc ] );

	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const [ statusFilter, setStatusFilter ] = useState( '' );
	const [ sourceFilter, setSourceFilter ] = useState( '' );
	const [ typeFilter, setTypeFilter ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ debouncedSearch, setDebouncedSearch ] = useState( '' );
	const [ sort, setSort ] = useState( { by: '', dir: 'asc' } );

	useEffect( () => {
		const id = setTimeout( () => {
			setDebouncedSearch( search );
			setPage( 1 );
		}, SEARCH_DEBOUNCE_MS );
		return () => clearTimeout( id );
	}, [ search ] );

	const filesQuery = useCdnFilesQuery( {
		page,
		perPage,
		status: statusFilter,
		source: sourceFilter,
		type: typeFilter,
		search: debouncedSearch,
		orderBy: sort.by,
		order: sort.dir,
	} );
	const filesData = filesQuery.data?.data ?? {};
	const files = filesData.items ?? [];
	const total = filesData.total ?? 0;
	const totalPages = useMemo(
		() => Math.max( 1, Math.ceil( total / perPage ) ),
		[ total, perPage ]
	);

	const bySource = useMemo(
		() => filesData.by_source ?? [],
		[ filesData.by_source ]
	);
	const scopeTotal = useMemo(
		() => bySource.reduce( ( sum, item ) => sum + item.files, 0 ),
		[ bySource ]
	);

	const handleStatusFilterChange = ( value ) => {
		setStatusFilter( value );
		setPage( 1 );
	};

	const handleTypeFilterChange = ( value ) => {
		setTypeFilter( value );
		setPage( 1 );
	};

	const handleSourceSelect = ( value ) => {
		setSourceFilter( ( prev ) => ( prev === value ? '' : value ) );
		setPage( 1 );
	};

	const handlePerPageChange = ( value ) => {
		setPerPage( Number( value ) || DEFAULT_PER_PAGE );
		setPage( 1 );
	};

	const handleSearchChange = ( value ) => setSearch( value );

	const handleSort = ( column ) => {
		setSort( ( prev ) => {
			if ( prev.by !== column ) {
				return { by: column, dir: 'asc' };
			}
			if ( prev.dir === 'asc' ) {
				return { by: column, dir: 'desc' };
			}
			return { by: '', dir: 'asc' };
		} );
		setPage( 1 );
	};

	return {
		filesUnavailable: filesQuery.isError,
		// settings
		cdnEnabled,
		replaceLinks,
		host,
		customHostActive,
		hostLoading,
		hostUnavailable,
		replaceLinksBlock,
		replaceLinksDisabled,
		failedCount,
		handleCdnToggle,
		handleReplaceLinksToggle,
		handleCdnTileClick: settingsQuery.isLoading
			? undefined
			: handleCdnToggle,
		handleReplaceLinksTileClick:
			settingsQuery.isLoading ||
			linkReplacementLocked( { replaceLinks, block: replaceLinksBlock } )
				? undefined
				: handleReplaceLinksToggle,
		settingsLoading: settingsQuery.isLoading,
		enabledPending,
		storageMissing,
		storageReleased,
		syncStatus,
		storage: storageQuery.data?.data ?? null,
		// files
		files,
		filesLoading: filesQuery.isLoading,
		total,
		scopeTotal,
		page,
		setPage,
		totalPages,
		perPage,
		handlePerPageChange,
		statusFilter,
		handleStatusFilterChange,
		typeFilter,
		handleTypeFilterChange,
		bySource,
		sourceFilter,
		handleSourceSelect,
		search,
		handleSearchChange,
		sort,
		handleSort,
	};
};
