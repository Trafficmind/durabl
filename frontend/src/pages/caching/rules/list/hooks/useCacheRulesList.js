import { useState, useMemo } from '@wordpress/element';
import {
	useDeleteCacheRuleMutation,
	useToggleCacheRuleMutation,
} from '../../hooks/useCacheRulesApi';
import {
	ALL_CACHE_RULES,
	useCacheRulesListQuery,
} from '../../../hooks/useCacheRulesListQuery';
import { parseExpression } from '../../utils';
import { rulesPage } from './rulesPage';
import { RULE_TYPES_LABELS, CACHE_ELIGIBILITY_TYPES } from '../../constants';
import { __ } from 'lib/i18n';
import { isDomainNotRegistered } from 'lib/queryErrors';
import {
	isTrafficmindUnavailable,
	trafficmindConnectionMessage,
} from 'lib/trafficmindConnection';

// 3 rows of the 4-column card grid.
const PER_PAGE = 12;

// Looked up, never chosen by a ternary between two `__()` calls.
const EMPTY_TEXT = {
	empty: __( 'No rules found' ),
	failed: __( 'Failed to load cache rules.' ),
};

export const getRuleLabel = ( expression ) => {
	if ( ! expression || expression === 'true' ) {
		return __( 'All incoming requests' );
	}
	try {
		const groups = parseExpression( expression );
		if ( ! groups ) {
			return expression;
		}
		const fields = [
			...new Set(
				groups.flatMap( ( g ) => g.conditions.map( ( c ) => c.field ) )
			),
		];
		return fields.map( ( f ) => RULE_TYPES_LABELS[ f ] || f ).join( ', ' );
	} catch {
		return expression;
	}
};

export const useCacheRulesList = () => {
	const [ search, setSearch ] = useState( '' );
	const [ actionFilter, setActionFilter ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ deleteTarget, setDeleteTarget ] = useState( null );

	// Search stays server-side; the whole matching list comes back and the
	// action filter + pagination are applied locally so the two always agree
	// (cache-rule lists are small — the edge caps them at ~125 entries, and
	// `getCacheRulesList` asks for `CACHE_RULES_FETCH_LIMIT` rules in one call).
	// Built from the shared params, so the unsearched list stays the one cache entry
	// the Page caching card reads too.
	const query = useCacheRulesListQuery( {
		filters: { ...ALL_CACHE_RULES.filters, search },
	} );

	const deleteMutation = useDeleteCacheRuleMutation();
	const toggleMutation = useToggleCacheRuleMutation();

	const filteredRules = useMemo( () => {
		const all = query.data?.data ?? [];
		if ( ! actionFilter ) {
			return all;
		}
		const wantEligible = actionFilter === CACHE_ELIGIBILITY_TYPES.ELIGIBLE;
		return all.filter(
			( r ) => !! r.action_parameters?.cache === wantEligible
		);
	}, [ query.data, actionFilter ] );

	// `page` is clamped rather than reset: a deletion can drop the last page
	// out from under the held page number, and nothing else writes it back.
	const {
		totalPages,
		page: safePage,
		rules,
		rangeStart,
		rangeEnd,
		total,
	} = rulesPage( filteredRules, page, PER_PAGE );

	const goToPage = ( next ) =>
		setPage( Math.min( Math.max( 1, next ), totalPages ) );

	const handleSearch = ( val ) => {
		setSearch( val );
		setPage( 1 );
	};

	const handleActionFilter = ( val ) => {
		setActionFilter( val );
		setPage( 1 );
	};

	// The optimistic flip and its rollback both happen in the query cache
	// (`useToggleCacheRuleMutation`), so the switch keeps reading the list —
	// a local override here would survive every refetch and hide a rule
	// toggled in another tab or session.
	const handleToggle = ( ruleId, currentEnabled ) =>
		toggleMutation.mutate( { ruleId, enabled: ! currentEnabled } );

	const handleDelete = () => {
		if ( ! deleteTarget ) {
			return;
		}
		deleteMutation.mutate( { ruleId: deleteTarget.id } );
		setDeleteTarget( null );
	};

	// A failed load must not read as "no rules found" — that's a real,
	// plausible empty state on this list and indistinguishable from one.
	const emptyText =
		( ! query.isError && EMPTY_TEXT.empty ) ||
		( isTrafficmindUnavailable( query.error )
			? trafficmindConnectionMessage()
			: EMPTY_TEXT.failed );

	return {
		unavailable: query.isError,
		// No linked domain is a setup stage, not a broken read: the toolbar
		// (search, the action filter, Create rule) stays under the page's notice.
		keepControls: query.isError && isDomainNotRegistered( query.error ),
		// Search and the action filter narrow a list that could not be read,
		// and Create rule would add to it: the toolbar goes with a failed read,
		// unless it was only withheld for want of a linked domain.
		showToolbar: ! query.isError || isDomainNotRegistered( query.error ),
		isLoading: query.isLoading,
		isError: query.isError,
		emptyText,
		rules,
		// The pager is shown only past one page; its props are the
		// `components/TablePagination` contract.
		pagination:
			totalPages > 1
				? {
						rangeStart,
						rangeEnd,
						total,
						canGoPrev: safePage > 1,
						canGoNext: safePage < totalPages,
						onPrev: () => goToPage( safePage - 1 ),
						onNext: () => goToPage( safePage + 1 ),
				  }
				: null,
		search,
		handleSearch,
		actionFilter,
		handleActionFilter,
		handleToggle,
		deleteTarget,
		setDeleteTarget,
		handleDelete,
	};
};
