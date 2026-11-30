import { useState, useCallback, useEffect } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { RULE_ACTIONS, RULE_ACTION_LABELS, RULE_TYPES } from '../../constants';
import { errorMessage } from '../../common/utils';
import { useWafEnforcementQuery } from 'hooks/useWafEnforcement';
import {
	useWAFAccessRulesQuery,
	useDeleteWAFAccessRuleMutation,
} from './useIPAccessRulesApi';
import { pageAfterDeletion } from './pageAfterDeletion';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { sourceOptions } from './sourceOptions';

const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

export const ACTION_OPTIONS = [
	{ value: '', label: __( 'All actions' ) },
	...Object.values( RULE_ACTIONS ).map( ( a ) => ( {
		value: a,
		label: RULE_ACTION_LABELS[ a ],
	} ) ),
];

/**
 * Business hook for the IP Access List table (Figma 144:11421). Owns all UI
 * state (search, action/source filters, page, the expanded last-actions row,
 * the create panel, the delete target) and derives the pagination range. The
 * server does the filtering/paging.
 */
export const useIPAccessRulesList = () => {
	const [ search, setSearch ] = useState( '' );
	const [ actionFilter, setActionFilter ] = useState( '' );
	const [ sourceFilter, setSourceFilter ] = useState( '' );
	const [ page, setPage ] = useState( 0 );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const [ expandedId, setExpandedId ] = useState( null );
	const [ deleteTarget, setDeleteTarget ] = useState( null );
	const [ deleteError, setDeleteError ] = useState( null );
	const [ isCreating, setIsCreating ] = useState( false );

	// The sources a rule carries follow who owns the configuration: the panel
	// reports its own vocabulary once a zone is bound (`configured: remote`).
	const { data: enforcement } = useWafEnforcementQuery();

	// A source picked before the owner changed is not offered on this list.
	const sourceFilterOptions = sourceOptions( enforcement?.configured );
	const activeSourceFilter = sourceFilterOptions.some(
		( option ) => option.value === sourceFilter
	)
		? sourceFilter
		: '';

	const { data, isFetching, isError } = useWAFAccessRulesQuery( {
		search: search || undefined,
		action: actionFilter || undefined,
		source: activeSourceFilter || undefined,
		page: page + 1,
		per_page: perPage,
	} );
	const deleteRule = useDeleteWAFAccessRuleMutation();

	const rules = data?.data ?? [];
	const totalItems = data?.total ?? 0;

	// Reset to the first page whenever the result set changes shape.
	useEffect( () => {
		setPage( 0 );
	}, [ search, actionFilter, sourceFilter, perPage ] );

	const totalPages = Math.max( 1, Math.ceil( totalItems / perPage ) );
	const safePage = Math.min( page, totalPages - 1 );

	// A deletion can shrink the set so `page` points past the last page (empty
	// result → false "No data"). Clamp down so the query refetches the right
	// page; the guard makes this run at most once.
	useEffect( () => {
		if ( page > totalPages - 1 ) {
			setPage( totalPages - 1 );
		}
	}, [ page, totalPages ] );

	const rangeStart = totalItems === 0 ? 0 : safePage * perPage + 1;
	const rangeEnd = Math.min( safePage * perPage + rules.length, totalItems );

	const handleToggleActions = useCallback( ( rule ) => {
		setExpandedId( ( current ) =>
			current === rule.id ? null : rule.id
		);
	}, [] );

	const handleCreate = useCallback( () => setIsCreating( true ), [] );
	const closeCreate = useCallback( () => setIsCreating( false ), [] );

	const handleDelete = useCallback(
		( rule ) => {
			deleteRule.reset();
			setDeleteError( null );
			setDeleteTarget( rule );
		},
		[ deleteRule ]
	);
	const cancelDelete = useCallback( () => {
		setDeleteError( null );
		setDeleteTarget( null );
	}, [] );
	const confirmDelete = useCallback( () => {
		if ( ! deleteTarget ) {
			return;
		}
		const { id } = deleteTarget;
		// Step back a page when this row is the last one on a non-first page so
		// the next fetch never targets a now-empty page.
		const landingPage = pageAfterDeletion( rules.length, safePage );
		setDeleteError( null );
		deleteRule.mutate( id, {
			onSuccess: () => {
				setDeleteTarget( null );
				setPage( landingPage );
			},
			onError: ( error ) =>
				setDeleteError(
					errorMessage(
						error,
						__( 'Failed to delete the rule. Please try again.' )
					)
				),
		} );
	}, [ deleteTarget, deleteRule, rules.length, safePage ] );

	return {
		unavailable: isError,
		rules,
		// Whether the page on screen lists a country rule, for the warning that
		// such rules do not match while Country detection is off.
		listsCountryRules: rules.some(
			( rule ) => rule.configuration_type === RULE_TYPES.COUNTRY
		),
		// `isLoading` (isPending && isFetching) is always a subset of
		// `isFetching`, so this is just `isFetching` under a name DataTable
		// expects — never `isLoading || isFetching` (redundant OR).
		isLoading: isFetching,
		search,
		setSearch,
		actionFilter,
		setActionFilter,
		actionOptions: ACTION_OPTIONS,
		sourceFilter: activeSourceFilter,
		setSourceFilter,
		sourceOptions: sourceFilterOptions,
		expandedId,
		handleToggleActions,
		isCreating,
		handleCreate,
		closeCreate,
		deleteTarget,
		deleteError,
		isDeleting: deleteRule.isPending,
		handleDelete,
		cancelDelete,
		confirmDelete,
		rangeStart,
		rangeEnd,
		totalItems,
		showPagination: totalItems > DEFAULT_PER_PAGE,
		perPage,
		setPerPage,
		canGoPrev: safePage > 0,
		canGoNext: safePage < totalPages - 1,
		onPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
		onNext: () => setPage( ( p ) => Math.min( totalPages - 1, p + 1 ) ),
	};
};
