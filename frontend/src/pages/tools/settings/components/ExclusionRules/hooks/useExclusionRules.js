import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { formatCount } from 'lib/format';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import {
	useCreateIgnoreRuleMutation,
	useDeleteIgnoreRuleMutation,
	useIgnoreRulesQuery,
	useUpdateIgnoreRuleMutation,
} from '../../../../hooks/useLiveTrafficApi';
import { describeExpression } from '../../ExclusionRuleDrawer/exclusionConditions';

// Rules per page (the board shows six).
export const RULES_PER_PAGE = 6;

const excludedText = ( count ) =>
	count
		? sprintf(
				/* translators: %s: how many requests the rule kept out of the log. */
				__( '%s excluded' ),
				formatCount( count )
		  )
		: '—';

/**
 * Business hook for the exclusion rules of Tools → Settings: one page of the
 * stored rules, searched and paged on the server. A switch saves at once, the
 * drawer creates or edits a rule, and Delete asks first.
 */
export const useExclusionRules = () => {
	// The drawer's form: a save the server refuses for a field focuses it.
	const { ref: drawerFormRef, focusInvalid } = useFocusFirstInvalid();
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ creating, setCreating ] = useState( false );
	const [ editing, setEditing ] = useState( null );
	const [ deleting, setDeleting ] = useState( null );

	const query = useIgnoreRulesQuery( {
		search,
		page,
		per_page: RULES_PER_PAGE,
	} );
	const create = useCreateIgnoreRuleMutation();
	const update = useUpdateIgnoreRuleMutation();
	const remove = useDeleteIgnoreRuleMutation();

	const items = query.data?.items ?? [];
	const total = query.data?.total ?? 0;
	const pageCount = Math.max( 1, Math.ceil( total / RULES_PER_PAGE ) );

	// Deleting the last rule of the last page leaves it empty.
	useEffect( () => {
		if ( query.data && page > pageCount ) {
			setPage( pageCount );
		}
	}, [ query.data, page, pageCount ] );

	const rangeStart = items.length ? ( page - 1 ) * RULES_PER_PAGE + 1 : 0;

	const rules = items.map( ( rule ) => ( {
		key: rule.id,
		title: rule.name,
		description: describeExpression( rule.expression ),
		enabled: rule.enabled,
		excludedText: excludedText( rule.hits_24h ),
		onToggle: () =>
			update.mutate( { id: rule.id, enabled: ! rule.enabled } ),
		onEdit: () => setEditing( rule ),
		onDelete: () => setDeleting( rule ),
	} ) );

	// What the server refused on the last save — the name or the expression
	// as sent, named by `data.params` (too long) or `invalid_expression` — so
	// the drawer frames that field while it still holds it. The shared error
	// toast says why.
	const [ refused, setRefused ] = useState( null );
	const refusedBy =
		( { name, expression } ) =>
		( error ) => {
			const params = error?.data?.params ?? {};
			const expressionRefused =
				params.expression || 'invalid_expression' === error?.code;
			setRefused( {
				name: params.name ? name : null,
				expression: expressionRefused ? expression : null,
			} );
			if ( params.name || expressionRefused ) {
				focusInvalid();
			}
		};

	const closeDrawer = () => {
		setCreating( false );
		setEditing( null );
		setRefused( null );
	};

	return {
		rules,
		loaded: query.data !== undefined,
		search,
		setSearch: ( value ) => {
			setSearch( value );
			setPage( 1 );
		},
		pagination: {
			show: total > RULES_PER_PAGE,
			rangeStart,
			rangeEnd: rangeStart ? rangeStart + items.length - 1 : 0,
			total,
			canGoPrev: page > 1,
			canGoNext: page < pageCount,
			onPrev: () => setPage( page - 1 ),
			onNext: () => setPage( page + 1 ),
		},
		drawerOpen: creating || null !== editing,
		// The rule being edited, or null while the drawer creates one.
		editedRule: editing,
		saving: create.isPending || update.isPending,
		openCreate: () => setCreating( true ),
		closeDrawer,
		refused,
		drawerFormRef,
		// The drawer's own check on Create or Save focuses the same way.
		focusDrawerInvalid: focusInvalid,
		saveRule: ( { name, expression } ) =>
			editing
				? update.mutate(
						{ id: editing.id, name, expression },
						{
							onSuccess: closeDrawer,
							onError: refusedBy( { name, expression } ),
						}
				  )
				: create.mutate(
						{ name, expression, enabled: true },
						{
							onSuccess: closeDrawer,
							onError: refusedBy( { name, expression } ),
						}
				  ),
		deletingRule: deleting,
		// The stored rule's own name: `deleting` is the route's rule, not a
		// list row, so it has no `title`.
		deletingName: deleting?.name ?? '',
		deleting: remove.isPending,
		cancelDelete: () => setDeleting( null ),
		confirmDelete: () =>
			remove.mutate( deleting.id, {
				onSettled: () => setDeleting( null ),
			} ),
	};
};
