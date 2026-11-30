import { useEffect, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { isDomainNotRegistered } from 'lib/queryErrors';
import {
	isTrafficmindUnavailable,
	trafficmindConnectionMessage,
} from 'lib/trafficmindConnection';
import {
	useBotBlacklistCategoriesQuery,
	useSetBotBlacklistCategoriesStatusMutation,
} from '../../../hooks/useBotDetectionSettingsApi';
import { bulkDisableState } from './categoriesBulk';

const PAGE_SIZE = 10;

/**
 * Owns the Categories panel: search/type filters, pagination, row selection,
 * the per-category enable/disable toggle and the header's bulk "Disable"
 * toggle over the selected rows (with in-flight tracking so only the rows
 * being changed show as updating).
 */
export const useCategoriesPanel = () => {
	const [ search, setSearch ] = useState( '' );
	const [ type, setType ] = useState( '' );
	const [ page, setPage ] = useState( 0 );
	const [ updatingIds, setUpdatingIds ] = useState( [] );
	const [ selectedIds, setSelectedIds ] = useState( [] );

	// A new filter or page shows other rows: a selection the operator can no
	// longer see must not be what the bulk toggle acts on.
	useEffect( () => {
		setPage( 0 );
	}, [ search, type ] );
	useEffect( () => {
		setSelectedIds( [] );
	}, [ search, type, page ] );

	const params = {
		name: search || undefined,
		type: type || undefined,
		_start: page * PAGE_SIZE,
		_end: page * PAGE_SIZE + PAGE_SIZE,
	};

	const { data, isLoading, isError, error } =
		useBotBlacklistCategoriesQuery( params );
	const statusMutation = useSetBotBlacklistCategoriesStatusMutation();

	const emptyLabel = isError
		? isTrafficmindUnavailable( error )
			? trafficmindConnectionMessage()
			: __( 'Failed to load categories.' )
		: undefined;

	const totalCount = data?.totalCount ?? 0;

	const items = ( data?.data ?? [] ).map( ( row ) => ( {
		id: row.id,
		name: row.name,
		type: row.type,
		description: row.description,
		enabled: Boolean( row.enabled ),
		count:
			'asn' === ( row.type || '' ).toLowerCase()
				? row.total_asns_count ?? 0
				: row.total_ips_count ?? 0,
	} ) );

	// Cleared from the request's own promise, not a per-call `onSettled`:
	// TanStack runs those for the latest `mutate()` alone, so a row toggled
	// while a bulk request was in flight would leave the bulk rows locked.
	const setStatus = ( ids, enabled ) => {
		setUpdatingIds( ( prev ) => [ ...prev, ...ids ] );
		statusMutation
			.mutateAsync( { category_ids: ids, enabled } )
			// The shared MutationCache toasts the failure.
			.catch( () => {} )
			.finally( () =>
				setUpdatingIds( ( prev ) =>
					prev.filter( ( item ) => ! ids.includes( item ) )
				)
			);
	};

	const toggleCategory = ( id, enabled ) => setStatus( [ id ], enabled );

	const selectedItems = items.filter( ( item ) =>
		selectedIds.includes( item.id )
	);
	const allSelected =
		items.length > 0 && selectedItems.length === items.length;

	const toggleSelect = ( item ) =>
		setSelectedIds( ( prev ) =>
			prev.includes( item.id )
				? prev.filter( ( id ) => id !== item.id )
				: [ ...prev, item.id ]
		);
	const toggleSelectAll = () =>
		setSelectedIds( allSelected ? [] : items.map( ( item ) => item.id ) );

	// The header's "Disable" switch over the selected rows (see categoriesBulk).
	const { active: bulkActive, nextEnabled } =
		bulkDisableState( selectedItems );
	const isBulkUpdating = selectedItems.some( ( item ) =>
		updatingIds.includes( item.id )
	);
	const handleBulkToggle = () => {
		if ( selectedItems.length === 0 || isBulkUpdating ) {
			return;
		}
		setStatus(
			selectedItems.map( ( item ) => item.id ),
			nextEnabled
		);
	};

	const rangeStart = totalCount === 0 ? 0 : page * PAGE_SIZE + 1;
	const rangeEnd = Math.min( totalCount, page * PAGE_SIZE + PAGE_SIZE );

	return {
		unavailable: isError,
		// No linked domain is a setup stage, not a broken read: the table
		// keeps its search, filters and headers under the page's notice.
		keepControls: isError && isDomainNotRegistered( error ),
		search,
		setSearch,
		type,
		setType,
		items,
		isLoading,
		emptyLabel,
		totalCount,
		rangeStart,
		rangeEnd,
		showPagination: totalCount > PAGE_SIZE,
		canGoPrev: page > 0,
		canGoNext: rangeEnd < totalCount,
		goPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
		goNext: () => setPage( ( p ) => p + 1 ),
		updatingIds,
		toggleCategory,
		selectedCount: selectedItems.length,
		isSelected: ( item ) => selectedIds.includes( item.id ),
		toggleSelect,
		allSelected,
		toggleSelectAll,
		bulkActive,
		isBulkUpdating,
		handleBulkToggle,
	};
};
