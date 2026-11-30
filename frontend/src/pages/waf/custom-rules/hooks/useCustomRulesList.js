import { useState, useCallback, useEffect } from '@wordpress/element';
import {
	useCustomRulesQuery,
	useCustomRuleStatsQuery,
	useDeleteCustomRuleMutation,
	useToggleCustomRuleMutation,
} from './useCustomRulesApi';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';

const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

/**
 * Business hook for the Custom Rules table (Figma 128:7888). Owns all UI state
 * (search, action filter, page, per-row saving/pending state, the create/edit
 * panels) and derives the pagination range. Server does the paging/filtering.
 */
export const useCustomRulesList = () => {
	const [ search, setSearch ] = useState( '' );
	const [ actionFilter, setActionFilter ] = useState( '' );
	const [ page, setPage ] = useState( 0 );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const [ savingIds, setSavingIds ] = useState( () => new Set() );
	const [ deleteTarget, setDeleteTarget ] = useState( null );
	const [ editingId, setEditingId ] = useState( null );
	const [ isCreating, setIsCreating ] = useState( false );

	const { data, isFetching, isError } = useCustomRulesQuery( {
		search: search || undefined,
		action: actionFilter || undefined,
		page: page + 1,
		per_page: perPage,
	} );
	const { data: stats } = useCustomRuleStatsQuery();
	const deleteRule = useDeleteCustomRuleMutation();
	const toggleRule = useToggleCustomRuleMutation();

	const rules = data?.data ?? [];
	const totalItems = data?.total ?? 0;
	const editingRule = editingId
		? rules.find( ( r ) => String( r.id ) === String( editingId ) )
		: null;

	// Reset to the first page whenever the result set changes shape.
	useEffect( () => {
		setPage( 0 );
	}, [ search, actionFilter, perPage ] );

	const totalPages = Math.max( 1, Math.ceil( totalItems / perPage ) );
	const safePage = Math.min( page, totalPages - 1 );

	// After a deletion shrinks the result set, `page` can point past the last
	// available page and the server returns an empty set (false "No data").
	// Clamp `page` down so the query key updates and refetches the corrected
	// page. Once clamped the condition is false, so this cannot loop.
	useEffect( () => {
		if ( page > totalPages - 1 ) {
			setPage( totalPages - 1 );
		}
	}, [ page, totalPages ] );
	const rangeStart = totalItems === 0 ? 0 : safePage * perPage + 1;
	const rangeEnd = Math.min( safePage * perPage + rules.length, totalItems );

	const handleToggle = useCallback(
		( rule, enabled ) => {
			setSavingIds( ( prev ) => new Set( prev ).add( rule.id ) );
			toggleRule.mutate(
				{ id: rule.id, enabled },
				{
					onSettled: () =>
						setSavingIds( ( prev ) => {
							const next = new Set( prev );
							next.delete( rule.id );
							return next;
						} ),
				}
			);
		},
		[ toggleRule ]
	);

	const handleEdit = useCallback( ( rule ) => {
		setIsCreating( false );
		setEditingId( ( current ) => ( current === rule.id ? null : rule.id ) );
	}, [] );
	const closeEdit = useCallback( () => setEditingId( null ), [] );

	const handleCreate = useCallback( () => {
		setEditingId( null );
		setIsCreating( true );
	}, [] );
	const closeCreate = useCallback( () => setIsCreating( false ), [] );

	const handleDelete = useCallback(
		( rule ) => {
			deleteRule.reset();
			setDeleteTarget( rule );
		},
		[ deleteRule ]
	);
	const cancelDelete = useCallback( () => setDeleteTarget( null ), [] );
	const confirmDelete = useCallback( () => {
		if ( ! deleteTarget ) {
			return;
		}
		const { id } = deleteTarget;
		setDeleteTarget( null );
		deleteRule.mutate( id );
	}, [ deleteTarget, deleteRule ] );

	return {
		unavailable: isError,
		rules,
		stats,
		// `isLoading` is always a subset of `isFetching` (isPending &&
		// isFetching), so this is just `isFetching` under DataTable's prop name.
		isLoading: isFetching,
		search,
		setSearch,
		actionFilter,
		setActionFilter,
		savingIds,
		editingId,
		editingRule,
		isCreating,
		handleEdit,
		closeEdit,
		handleCreate,
		closeCreate,
		handleToggle,
		deleteTarget,
		handleDelete,
		cancelDelete,
		confirmDelete,
		rangeStart,
		rangeEnd,
		totalItems,
		// Only when there is more than the smallest page to page through.
		showPagination: totalItems > DEFAULT_PER_PAGE,
		perPage,
		setPerPage,
		canGoPrev: safePage > 0,
		canGoNext: safePage < totalPages - 1,
		onPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
		onNext: () => setPage( ( p ) => Math.min( totalPages - 1, p + 1 ) ),
	};
};
