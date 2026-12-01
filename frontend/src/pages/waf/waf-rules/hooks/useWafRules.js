import { useState, useMemo, useEffect } from '@wordpress/element';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { useOwaspGroupRequest } from 'hooks/useOwaspGroupRequest';
import {
	OWASP_RULES_ANCHOR,
	announceOwaspGroup,
	dropOwaspGroupFromUrl,
	dropOwaspRulesAnchor,
	owaspGroupFromUrl,
} from 'lib/owaspRulesLink';
import {
	useOwaspRulesQuery,
	useOwaspGroupsQuery,
	useSetOwaspRuleEnabledMutation,
} from './useWafRulesApi';

const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

export const useWafRules = () => {
	const [ currentGroupId, setCurrentGroupId ] = useState( owaspGroupFromUrl );
	const [ search, setSearch ] = useState( '' );
	const [ statusFilter, setStatusFilter ] = useState( '' );
	const [ page, setPage ] = useState( 0 );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const [ savingIds, setSavingIds ] = useState( () => new Set() );

	const {
		data: apiRules = [],
		isLoading,
		isError: isRulesError,
	} = useOwaspRulesQuery();
	const { data: groups = [] } = useOwaspGroupsQuery();
	const updateRule = useSetOwaspRuleEnabledMutation();
	const landing = useScrollToHash( OWASP_RULES_ANCHOR, ! isLoading );

	const [ scrollRequest, setScrollRequest ] = useState( 0 );

	useEffect( () => {
		dropOwaspGroupFromUrl();
	}, [] );

	useEffect( () => {
		announceOwaspGroup( currentGroupId );
	}, [ currentGroupId ] );

	useEffect( () => () => announceOwaspGroup( null ), [] );

	useEffect( () => {
		if ( landing.landed ) {
			dropOwaspRulesAnchor();
		}
	}, [ landing.landed ] );

	useOwaspGroupRequest( ( groupId ) => {
		dropOwaspGroupFromUrl();
		dropOwaspRulesAnchor();
		setCurrentGroupId( groupId );
		setScrollRequest( ( count ) => count + 1 );
	} );

	useEffect( () => {
		if ( scrollRequest > 0 ) {
			landing.ref.current?.scrollIntoView( {
				behavior: 'smooth',
				block: 'start',
			} );
		}
	}, [ scrollRequest, landing.ref ] );

	// Build a group_id → group_name map from the groups list
	const groupMap = useMemo(
		() => new Map( groups.map( ( g ) => [ String( g.id ), g.name ] ) ),
		[ groups ]
	);

	// Join rules with groups to populate group_name
	const allRules = useMemo( () => {
		if ( ! apiRules.length ) {
			return apiRules;
		}
		return apiRules.map( ( r ) => ( {
			...r,
			group_name:
				r.group_name ?? groupMap.get( String( r.group_id ) ) ?? null,
		} ) );
	}, [ apiRules, groupMap ] );

	const filteredRules = useMemo( () => {
		let rules = allRules;
		if ( currentGroupId !== null ) {
			rules = rules.filter(
				( r ) => String( r.group_id ) === String( currentGroupId )
			);
		}
		if ( search ) {
			const q = search.toLowerCase();
			rules = rules.filter(
				( r ) =>
					String( r.rule_id ).includes( q ) ||
					( r.description || '' ).toLowerCase().includes( q )
			);
		}
		if ( statusFilter === 'enabled' ) {
			rules = rules.filter( ( r ) => r.enabled !== false );
		} else if ( statusFilter === 'disabled' ) {
			rules = rules.filter( ( r ) => r.enabled === false );
		}
		return rules;
	}, [ allRules, currentGroupId, search, statusFilter ] );

	// Reset to the first page whenever the filtered set changes shape.
	useEffect( () => {
		setPage( 0 );
	}, [ currentGroupId, search, statusFilter, perPage ] );

	const totalItems = filteredRules.length;
	const totalPages = Math.max( 1, Math.ceil( totalItems / perPage ) );
	const safePage = Math.min( page, totalPages - 1 );
	const rules = filteredRules.slice(
		safePage * perPage,
		safePage * perPage + perPage
	);
	const rangeStart = totalItems === 0 ? 0 : safePage * perPage + 1;
	const rangeEnd = Math.min( safePage * perPage + perPage, totalItems );

	// Boolean enable/disable per rule (the panel model — a toggle always writes
	// an explicit state; there's no reset-to-paranoia-default path).
	const handleToggle = ( rule, enabled ) => {
		setSavingIds( ( prev ) => new Set( prev ).add( rule.rule_id ) );
		updateRule.mutate(
			{ id: rule.rule_id, enabled },
			{
				onSettled: () => {
					setSavingIds( ( prev ) => {
						const next = new Set( prev );
						next.delete( rule.rule_id );
						return next;
					} );
				},
			}
		);
	};

	const handleRowToggle = ( rule ) => {
		if ( ! savingIds.has( rule.rule_id ) ) {
			handleToggle( rule, ! rule.enabled );
		}
	};

	return {
		rulesRef: landing.ref,
		rulesLanded: landing.landed,
		unavailable: isRulesError,
		rules,
		isLoading,
		groups,
		currentGroupId,
		setCurrentGroupId,
		search,
		setSearch,
		statusFilter,
		setStatusFilter,
		savingIds,
		handleToggle,
		handleRowToggle,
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
