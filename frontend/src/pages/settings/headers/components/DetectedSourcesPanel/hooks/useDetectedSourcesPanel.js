import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, formatDate, sprintf } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';
import { useFormDirty } from 'components/UnsavedChanges';
import {
	useAllowCspSourcesMutation,
	useCspLearningQuery,
	useCspLearningSourcesQuery,
	useDismissCspSourcesMutation,
} from '../../../hooks/useSecurityHeadersApi';
import { HeaderPolicies } from '../../../headerKinds';
import {
	LearningStates,
	SOURCE_TABS,
	SourceActions,
	SourceStatuses,
	bulkAllowIds,
	focusAfterAnswer,
	listedSources,
	tabGroups,
} from '../../../learning';
import { headerFormId } from '../../../securityHeaders';

// "Nov 22, 2026": when the session started.
const SINCE_DATE = { month: 'short', day: 'numeric', year: 'numeric' };

// Each tab's name with its count.
const TAB_LABEL = {
	[ SourceStatuses.PENDING ]: ( count ) =>
		sprintf(
			/* translators: %d: how many detected sources wait for review. */
			__( 'Pending · %d' ),
			count
		),
	[ SourceStatuses.ALLOWED ]: ( count ) =>
		sprintf(
			/* translators: %d: how many detected sources were allowed. */
			__( 'Allowed · %d' ),
			count
		),
	[ SourceStatuses.DISMISSED ]: ( count ) =>
		sprintf(
			/* translators: %d: how many detected sources were dismissed. */
			__( 'Dismissed · %d' ),
			count
		),
};

// What an empty tab says; `none` is the Pending tab of a session that has
// detected nothing yet.
const EMPTY_TEXT = {
	none: () => __( 'No new sources yet' ),
	[ SourceStatuses.PENDING ]: () => __( 'Nothing is waiting for review' ),
	[ SourceStatuses.ALLOWED ]: () => __( 'No sources allowed yet' ),
	[ SourceStatuses.DISMISSED ]: () => __( 'No sources dismissed' ),
};

const loadingText = () => __( 'Loading…' );

const emptyKey = ( tab, counts ) =>
	SourceStatuses.PENDING === tab &&
	! SOURCE_TABS.some( ( status ) => counts?.[ status ] )
		? 'none'
		: tab;

/**
 * The element the focus goes to inside the list, or null when it is gone.
 *
 * @param {?Element} list   the list screen
 * @param {Object}   target `focusAfter()`'s target, or `{ others: id }`
 * @param {string}   action the action whose button takes the focus
 * @return {?Element} the element
 */
const focusTargetIn = ( list, target, action ) => {
	if ( ! list ) {
		return null;
	}
	if ( undefined !== target.others ) {
		return list.querySelector(
			`[data-source-id="${ target.others }"] [data-others] button`
		);
	}
	if ( undefined !== target.id ) {
		return (
			list.querySelector(
				`[data-source-id="${ target.id }"] [data-action="${ action }"] button`
			) ??
			list.querySelector( `[data-source-id="${ target.id }"] button` )
		);
	}
	if ( undefined !== target.directive ) {
		return list.querySelector(
			`[data-group="${ target.directive }"] [data-group-heading]`
		);
	}
	return list.querySelector( '[role="tab"][aria-selected="true"]' );
};

/**
 * The "Detected sources" panel: the session's sources by tab (Pending,
 * Allowed, Dismissed) and by CSP row, Allow and Dismiss per source and in
 * bulk, and one source's screen with every page it was reported on.
 *
 * What changes the saved CSP policy waits while the CSP form holds an edit:
 * every Allow and the Dismiss of an allowed source. A bulk Allow never takes a
 * sensitive source; that one is allowed alone, after a question. After an
 * action the focus goes to the same button of the next row, else to a group's
 * heading; an action that took no source leaves the focus on its row. The
 * source's screen opens on its back link, returns on Escape, and gives the
 * focus back to the source's "others" link, the list keeping its tab and
 * scroll.
 *
 * @param {Object}  props
 * @param {boolean} props.open   whether the panel is open
 * @param {boolean} props.active whether the Security headers tab is open
 */
export const useDetectedSourcesPanel = ( { open, active } ) => {
	const statusQuery = useCspLearningQuery( { active } );
	const running = LearningStates.RUNNING === statusQuery.data?.state;
	const sourcesQuery = useCspLearningSourcesQuery( {
		enabled: open,
		polling: open && active && running,
	} );
	const dirty = useFormDirty( headerFormId( HeaderPolicies.CSP ) );
	const allow = useAllowCspSourcesMutation();
	const dismiss = useDismissCspSourcesMutation();
	const [ tab, setTab ] = useState( SourceStatuses.PENDING );
	const [ sourceId, setSourceId ] = useState( null );
	const [ sensitive, setSensitive ] = useState( null );
	const [ focusRequest, setFocusRequest ] = useState( null );

	const listRef = useRef( null );
	const scrollRef = useRef( null );
	const panelRef = useRef( null );
	const savedScroll = useRef( 0 );

	// A closed panel opens on its list's Pending tab again.
	useEffect( () => {
		if ( ! open ) {
			setTab( SourceStatuses.PENDING );
			setSourceId( null );
			setSensitive( null );
			setFocusRequest( null );
			savedScroll.current = 0;
		}
	}, [ open ] );

	const listing = sourcesQuery.data;
	// A failed read shows no list: the rows it would show are not current.
	const shown = sourcesQuery.isError ? undefined : listing;
	// The tabs count from the status until the list answers, or while its
	// read failed: the status counts the same listed items.
	const counts = shown?.counts ?? statusQuery.data;
	const groups = tabGroups( shown, tab );
	const busy = allow.isPending || dismiss.isPending;
	const mutations = {
		[ SourceActions.ALLOW ]: allow,
		[ SourceActions.DISMISS ]: dismiss,
	};

	// The list is back (a return from a source's screen, an answer that
	// changed the rows): its scroll first, then the focus it was asked for.
	useLayoutEffect( () => {
		if ( null !== sourceId || ! scrollRef.current ) {
			return;
		}
		scrollRef.current.scrollTop = savedScroll.current;
	}, [ sourceId ] );
	// The buttons are disabled while a write is in flight, and a disabled
	// button takes no focus: the request waits for the write to settle.
	useEffect( () => {
		if ( ! focusRequest || null !== sourceId || busy ) {
			return;
		}
		// A target gone meanwhile (the source left the tab, the list was read
		// again) leaves the focus on the open tab.
		const element =
			focusTargetIn(
				listRef.current,
				focusRequest.target,
				focusRequest.action
			) ?? focusTargetIn( listRef.current, { tabs: true }, null );
		element?.focus();
		setFocusRequest( null );
	}, [ focusRequest, sourceId, busy ] );

	const run = ( action, ids, before ) =>
		mutations[ action ].mutate( ids, {
			onSuccess: ( data ) => {
				setSourceId( null );
				setFocusRequest( {
					target: focusAfterAnswer( before, ids, data?.done ),
					action,
				} );
			},
		} );

	const act = ( action, source ) => {
		if ( SourceActions.ALLOW === action && source.sensitive ) {
			setSensitive( source );
			return;
		}
		run( action, [ source.id ], groups );
	};

	const openSource = ( id ) => {
		savedScroll.current = scrollRef.current?.scrollTop ?? 0;
		setSourceId( id );
	};

	const back = ( { reread = false } = {} ) => {
		setFocusRequest( { target: { others: sourceId }, action: null } );
		setSourceId( null );
		if ( reread ) {
			sourcesQuery.refetch();
		}
	};

	const pendingIds = bulkAllowIds( listedSources( shown ) );

	return {
		panelRef,
		listRef,
		scrollRef,
		since: shown?.since
			? joinSentences(
					sprintf(
						/* translators: %s: the date learning mode started. */
						__( 'Sources reported by learning mode since %s' ),
						formatDate( shown.since, SINCE_DATE )
					),
					__(
						'Allowed sources are added to the corresponding directive'
					)
			  )
			: null,
		unverified: joinSentences(
			__( 'Reports come from visitors’ browsers and are not verified' ),
			__( 'Allow only sources you recognize' )
		),
		truncated: shown?.truncated
			? joinSentences(
					__(
						'The list is full, so new sources are no longer recorded'
					),
					__( 'Finish this review and start learning again' )
			  )
			: null,
		dirty,
		tab,
		tabs: SOURCE_TABS.map( ( key ) => ( {
			key,
			label: TAB_LABEL[ key ]( counts?.[ key ] ?? 0 ),
		} ) ),
		onSelectTab: setTab,
		groups,
		error: sourcesQuery.isError ? sourcesQuery.error : null,
		onRetry: () => sourcesQuery.refetch(),
		// Loading and empty share one box; only its text changes.
		emptyText: sourcesQuery.isLoading
			? loadingText()
			: EMPTY_TEXT[ emptyKey( tab, counts ) ](),
		busy,
		pending: SourceStatuses.PENDING === tab,
		onAction: act,
		onAllowGroup: ( group ) =>
			run( SourceActions.ALLOW, bulkAllowIds( group.sources ), groups ),
		canAllowGroup: ( group ) =>
			! busy && ! dirty && bulkAllowIds( group.sources ).length > 0,
		canAllowPending: ! busy && ! dirty && pendingIds.length > 0,
		onAllowPending: () =>
			run(
				SourceActions.ALLOW,
				pendingIds,
				tabGroups( shown, SourceStatuses.PENDING )
			),
		sourceId,
		onOpenSource: openSource,
		onBack: () => back(),
		onMissing: () => back( { reread: true } ),
		// Escape on a source's screen returns to the list instead of closing
		// the panel; a key pressed in a dialog raised over the panel is the
		// dialog's.
		onKeyDown: ( event ) => {
			if (
				'Escape' !== event.key ||
				null === sourceId ||
				! panelRef.current?.contains( event.target )
			) {
				return;
			}
			event.stopPropagation();
			back();
		},
		sensitive,
		sensitiveTitle: sensitive
			? sprintf(
					/* translators: %s: a CSP source, e.g. 'unsafe-inline' or data: */
					__( 'Allow %s?' ),
					sensitive.source
			  )
			: '',
		onConfirmSensitive: () => {
			const source = sensitive;
			setSensitive( null );
			run( SourceActions.ALLOW, [ source.id ], groups );
		},
		onCancelSensitive: () => setSensitive( null ),
	};
};
