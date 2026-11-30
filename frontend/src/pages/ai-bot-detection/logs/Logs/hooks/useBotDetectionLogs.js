import { useEffect, useMemo, useState } from '@wordpress/element';
import dayjs from 'dayjs';
import { __ } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { getCountryName } from 'lib/countries';
import { isDomainNotRegistered } from 'lib/queryErrors';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { useNetworkSitesSettingsQuery } from 'hooks/useNetworkSitesSettingsQuery';
import {
	isTrafficmindUnavailable,
	trafficmindConnectionMessage,
} from 'lib/trafficmindConnection';
import {
	useBotDetectionDomainApi,
	useBotDetectionActionsQuery,
	useBotDetectionUnlockApi,
} from '../../hooks/useBotDetectionLogsApi';
import { useManualActionForm } from '../../components/ManualActionForm/hooks/useManualActionForm';
import {
	buildEvidence,
	hasEvidence,
} from '../../components/DecisionEvidence/evidence';
import { showsDomainColumn } from '../../hooks/domainColumn';
import { LIST_MODES, DEFAULT_LIST_MODE } from '../../constants';

// The smallest page; the pager (and its size picker) shows once there is more.
const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

// Score is the only column either listing sorts on; anything else keeps the
// newest-first default upstream.
const SORTABLE_COLUMN = 'score';

// No score_from/score_to here: an empty string would reach the API as a bound
// of 0, and "at most 0" hides every scored row. Absent means unbounded.
const DEFAULT_FILTERS = {
	action_type: '',
	status: '',
	date_from: '',
	date_to: '',
	score_from: '',
	score_to: '',
};

// Only an empty field clears a bound — 0 is a meaningful lower bound.
const scoreBound = ( value ) => {
	const trimmed = String( value ?? '' ).trim();

	return '' === trimmed || ! Number.isFinite( Number( trimmed ) )
		? undefined
		: Number( trimmed );
};

/**
 * Business hook for the Bot Detection Logs tab: the listing mode, search +
 * filter state, sorting, pagination (with its page size), the mapped table
 * rows, and the Add-Action modal.
 */
export const useBotDetectionLogs = () => {
	const { currentDomain, error: domainError } = useBotDetectionDomainApi();
	const networkSettings = useNetworkSitesSettingsQuery();
	const domainName = currentDomain?.name;

	// The mode picks the source of the whole listing: the access rules, or the
	// detections that never became one. Actions is the default — it is what
	// the page is primarily for, the log being the wider, noisier view behind it.
	const [ mode, setMode ] = useState( DEFAULT_LIST_MODE );
	// `search` is already debounced by the shared SearchInput, so it only
	// updates when the user pauses typing.
	const [ search, setSearch ] = useState( '' );
	// `filters` is what the query runs on (applied); `draft` is the in-panel
	// edit buffer committed only on Apply — matches the shared HeaderFilters.
	const [ filters, setFilters ] = useState( DEFAULT_FILTERS );
	const [ draft, setDraft ] = useState( DEFAULT_FILTERS );
	const [ sort, setSort ] = useState( null );
	const [ page, setPage ] = useState( 0 );
	// Keyed by row key, not id: a log row has no id.
	const [ expandedKey, setExpandedKey ] = useState( null );
	const [ perPage, setPerPageState ] = useState( DEFAULT_PER_PAGE );
	// A new page size starts from the first page.
	const setPerPage = ( value ) => {
		setPerPageState( Number( value ) );
		setPage( 0 );
	};

	const isLogsMode = LIST_MODES.LOGS === mode;

	// Any mode/filter/search/sort change resets to the first page.
	useEffect( () => {
		setPage( 0 );
	}, [ mode, search, filters, sort ] );

	const params = {
		// Actions is the upstream default, so only the other mode is sent.
		mode: isLogsMode ? mode : undefined,
		domain: domainName,
		ip: search || undefined,
		// A log row is a detection, not a rule: it has no applied action
		// and no lifecycle, so neither filter applies to it.
		action_type: ( ! isLogsMode && filters.action_type ) || undefined,
		status: ( ! isLogsMode && filters.status ) || undefined,
		date_from: filters.date_from || undefined,
		date_to: filters.date_to || undefined,
		score_from: scoreBound( filters.score_from ),
		score_to: scoreBound( filters.score_to ),
		_sort: sort ? SORTABLE_COLUMN : undefined,
		_order: sort ?? undefined,
		_start: page * perPage,
		_end: page * perPage + perPage,
	};

	const {
		data,
		isLoading,
		isError: isActionsError,
		error: actionsError,
	} = useBotDetectionActionsQuery( params, !! domainName );

	// The domain lookup gates the whole listing (the actions query stays
	// disabled without a resolved name), so its own failure must count too —
	// otherwise a failed domain read silently blanked the table with no
	// query error of its own to point at.
	const isError = isActionsError || Boolean( domainError );
	const failedError = actionsError ?? domainError;
	// No linked domain is a setup stage, not a broken read: the table keeps
	// its search, filters and headers under the page's notice.
	const keepControls = isError && isDomainNotRegistered( failedError );
	const emptyLabel = isError
		? isTrafficmindUnavailable( failedError )
			? trafficmindConnectionMessage()
			: __( 'Failed to load bot detection logs.' )
		: undefined;

	const totalCount = Number( data?.totalCount || 0 );

	const items = useMemo(
		() =>
			( Array.isArray( data?.data ) ? data.data : [] ).map(
				( row, i ) => {
					const code = row.country_code || '';
					// A log row has no rule behind it, and the panel says so with
					// an EMPTY id rather than a missing one (`id` carries no
					// `omitempty`). Normalising it away here is what keeps `??`
					// below from handing every log row the same key `''` — which
					// duplicates React keys across the whole page, so one
					// expander opens every row and rows survive a mode switch.
					const ruleId = row.id || undefined;
					const mapped = {
						// The same IP can appear more than once in the log, so
						// its key falls back to the index too.
						key: `${ ruleId ?? `${ row.ip_address }-${ i }` }`,
						id: ruleId,
						ip: row.ip_address,
						countryCode: code,
						countryName: code ? getCountryName( code ) : '',
						// The site the traffic hit; a rule's `domain` is the zone, so
						// the zone stands in only for a rule from before `host`.
						host: row.host || row.domain || '',
						// The recorded host alone, without that fallback.
						trafficHost: row.host || '',
						action: row.action,
						score: Math.round( Number( row.score ) || 0 ),
						rawScore: Number( row.score ) || 0,
						isManual: row.source === 'manual_bot_detection',
						startedText: formatDateTimeStamp(
							row.action_time_start
						),
						endedText: formatDateTimeStamp( row.action_time_end ),
						status: row.status,
						scoreDetails: row.score_details,
						skipReason: row.score_details?.skip_reason || '',
						// Absent, not 0, when none was recorded.
						threshold: row.threshold ?? null,
						asn: Number( row.asn ) || 0,
						asnOrganization: row.asn_organization || '',
						userAgent: row.user_agent || '',
					};
					const evidence = buildEvidence( mapped );

					// A row expands when there is anything to show: a score
					// breakdown, or the decision and source behind it.
					return {
						...mapped,
						evidence,
						expandable:
							Boolean( mapped.scoreDetails ) ||
							hasEvidence( evidence ),
					};
				}
			),
		[ data ]
	);

	const {
		showModal,
		setShowModal,
		manualAction,
		setManualAction,
		ipError,
		ipFieldRef,
		canSubmit,
		handleCreate,
	} = useManualActionForm( { currentDomain } );

	const unlockMutation = useBotDetectionUnlockApi();
	// The row being unlocked right now — the table disables just that button so
	// a double click can't fire the same unlock twice.
	const removingId = unlockMutation.isPending
		? unlockMutation.variables?.id
		: null;

	// Removing an action lifts a block/challenge, so it's confirmed first (the
	// row button used to fire the mutation straight away).
	const [ removeTarget, setRemoveTarget ] = useState( null );
	const requestRemove = ( id ) => setRemoveTarget( id );
	const cancelRemove = () => setRemoveTarget( null );
	const confirmRemove = () => {
		if ( removeTarget && ! unlockMutation.isPending ) {
			unlockMutation.mutate(
				{ id: removeTarget },
				{ onSuccess: () => setRemoveTarget( null ) }
			);
		}
	};

	// Switching the mode switches the source, so the rule-only filters go with
	// it — left behind they would narrow the next listing invisibly.
	const changeMode = ( next ) => {
		setMode( next );
		setFilters( ( prev ) => ( {
			...prev,
			action_type: '',
			status: '',
		} ) );
		setDraft( ( prev ) => ( { ...prev, action_type: '', status: '' } ) );
	};

	// Score sorts descending first (the interesting end), then ascending, then
	// back to the newest-first default.
	const toggleSort = ( columnKey ) => {
		if ( SORTABLE_COLUMN !== columnKey ) {
			return;
		}
		setSort( ( prev ) => {
			if ( null === prev ) {
				return 'desc';
			}
			return 'desc' === prev ? 'asc' : null;
		} );
	};

	// A row without a breakdown stays flat instead of expanding into an empty
	// panel.
	const toggleExpanded = ( row ) => {
		if ( ! row.expandable ) {
			return;
		}
		setExpandedKey( ( prev ) => ( prev === row.key ? null : row.key ) );
	};

	const setDraftField = ( key, value ) =>
		setDraft( ( prev ) => ( { ...prev, [ key ]: value } ) );

	// The date filters are stored/queried as 'YYYY-MM-DD' strings; the shared
	// DatePicker works in JS Date objects, so convert at the edges.
	const setDraftDate = ( key, date ) =>
		setDraftField( key, date ? dayjs( date ).format( 'YYYY-MM-DD' ) : '' );
	const draftDateFrom = draft.date_from
		? dayjs( draft.date_from ).toDate()
		: null;
	const draftDateTo = draft.date_to ? dayjs( draft.date_to ).toDate() : null;
	// Neither field can pick a future date; Date From is additionally capped
	// at Date To (and vice versa via minDate) so the range stays valid.
	const today = new Date();
	const draftDateFromMax =
		draftDateTo && draftDateTo < today ? draftDateTo : today;

	// The panel (components/FiltersToggle) seeds the draft from the
	// currently-applied filters right as it opens (its `onOpen` callback).
	const seedDraft = () => setDraft( filters );

	// Closing the panel is the caller's job now (FiltersToggle owns that
	// state) — it calls this then closes itself.
	const applyFilters = () => {
		setFilters( draft );
	};

	// Resets the draft inputs only (like HeaderFilters) — commit with Apply.
	const resetFilters = () => setDraft( DEFAULT_FILTERS );

	const rangeStart = totalCount === 0 ? 0 : page * perPage + 1;
	const rangeEnd = Math.min( totalCount, page * perPage + perPage );

	return {
		unavailable: isError,
		keepControls,
		// Only a network has other sites whose traffic the Domain column could name.
		showDomain: showsDomainColumn( networkSettings.data ),
		items,
		expandedKey,
		toggleExpanded,
		isLoading,
		emptyLabel,
		mode,
		isLogsMode,
		changeMode,
		sort: sort ? { by: SORTABLE_COLUMN, dir: sort } : undefined,
		toggleSort,
		search,
		setSearch,
		draft,
		setDraftField,
		setDraftDate,
		draftDateFrom,
		draftDateTo,
		draftDateFromMax,
		today,
		applyFilters,
		resetFilters,
		seedDraft,
		rangeStart,
		rangeEnd,
		totalCount,
		showPagination: totalCount > DEFAULT_PER_PAGE,
		perPage,
		perPageOptions: PER_PAGE_OPTIONS,
		setPerPage,
		canGoPrev: page > 0,
		canGoNext: rangeEnd < totalCount,
		goPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
		goNext: () => setPage( ( p ) => p + 1 ),
		showModal,
		setShowModal,
		manualAction,
		setManualAction,
		ipError,
		ipFieldRef,
		canSubmit,
		handleCreate,
		requestRemove,
		removeTarget,
		cancelRemove,
		confirmRemove,
		isRemoving: unlockMutation.isPending,
		removingId,
	};
};
