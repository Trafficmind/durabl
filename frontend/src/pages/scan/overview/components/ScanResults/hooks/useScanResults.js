import { useState, useEffect, useCallback } from '@wordpress/element';
import { refusedFilePost, submitFilePost } from 'lib/filePost';
import { toastBus } from 'lib/toastBus';
import {
	useScanResultsList,
	useScanResultsCount,
	useScanIgnoredCount,
	useScanDeletedFiles,
	useScanIssueMutations,
} from '../../../../hooks/useScanApi';
import { ISSUE_STATUS, fileActionId } from '../../../../constants';
import { SCAN_AREA, SCAN_AREA_META } from '../../../../scanAreas';
import { LIST_STATE, listStateFor } from './scanResultsState';

const DEFAULT_PER_PAGE = 10;

// A refused submission opens no tab, so the click says so instead of doing
// nothing.
const openView = ( action, args ) => {
	if ( ! submitFilePost( action, args ) ) {
		toastBus.error( refusedFilePost().message );
	}
};

// Opens the full server-side scan log for a run in a new tab.
const openScanLog = ( runId ) => {
	if ( ! runId ) {
		return;
	}
	openView( 'durabl_view_scan_log', { run_id: runId } );
};

// Opens a scanned file / diff view in a new tab.
const openIssueView = ( actionId, issue ) => {
	const wpAction =
		actionId === 'view_file' ? 'durabl_view_file' : 'durabl_view_diff';
	openView( wpAction, { issue_id: fileActionId( issue ) } );
};

/**
 * Business hook for the Scan Results table. Server state flows through the
 * TanStack data hooks (`useScanResultsList` / `useScanResultsCount` /
 * `useScanIgnoredCount` / `useScanIssueMutations`); this hook owns only the
 * UI state (active tab, page, severity filter, dialog/error state) and the
 * action handlers. The list
 * holds the run's issues and the background-monitoring findings alike, so it
 * is read once a run is known — or known not to exist, when the background
 * findings are all it can show.
 * @param {Object}   root0
 * @param {?Object}  root0.currentRun
 * @param {boolean}  root0.noRun            Status loaded and no scan has run yet.
 * @param {boolean}  root0.runUnavailable   The status or run read failed.
 * @param {Function} [root0.onIssueDeleted]
 * @param {boolean}  root0.scanActive
 */
export const useScanResults = ( {
	currentRun,
	noRun,
	runUnavailable,
	onIssueDeleted,
	scanActive,
} ) => {
	const runId = currentRun?.id ?? null;
	const [ active, setActive ] = useState( 'results' );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const [ page, setPage ] = useState( 1 );
	const [ severity, setSeverity ] = useState( '' );
	const [ area, setArea ] = useState( SCAN_AREA.ALL );
	const [ pendingDelete, setPendingDelete ] = useState( null );
	const [ pendingRepair, setPendingRepair ] = useState( null );

	// A plugin or theme area lists components rather than findings, so the
	// findings table is the view of "all", WordPress and PHP alone.
	const areaMeta = SCAN_AREA_META[ area ] ?? null;
	const componentView = active === 'results' && !! areaMeta?.inventory;
	const component = active === 'results' ? areaMeta?.component ?? '' : '';

	// A running scan writes its issues chunk by chunk, so the list and its
	// counter stay live while it runs and are re-read at the scan's cadence.
	const runKnown = runId !== null || noRun;
	const listQuery = useScanResultsList( {
		runId,
		active,
		page,
		perPage,
		severity,
		component,
		// The Deleted Files tab lists copies, not findings: nothing to read here.
		enabled: ! componentView && runKnown && active !== 'deleted',
		scanActive,
	} );
	const newCountQuery = useScanResultsCount( {
		runId,
		severity,
		enabled: runKnown,
		scanActive,
	} );
	const ignoredCountQuery = useScanIgnoredCount( {
		severity,
		enabled: runKnown,
	} );
	// One row is enough: the counter reads the total over every page.
	const deletedQuery = useScanDeletedFiles( { page: 1, perPage: 1 } );
	const { updateMutation, deleteMutation, invalidate } =
		useScanIssueMutations();

	const issues = listQuery.data?.data ?? [];
	const total = listQuery.data?.total ?? 0;
	const newCount = newCountQuery.data ?? 0;
	const ignoredCount = ignoredCountQuery.data ?? 0;
	const deletedCount = deletedQuery.data?.total ?? 0;
	const loading = listQuery.isLoading;
	// The open tab's list stands on its own read; a failed count only hides the counter.
	const listUnavailable = runUnavailable || listQuery.isError;
	const unavailable = listUnavailable || newCountQuery.isError;
	const listState = listStateFor( {
		scanActive,
		componentView,
		unavailable: listUnavailable,
		noRun,
		hasRun: currentRun !== null,
		loading,
		hasRows: issues.length > 0,
	} );
	const showCount =
		listState === LIST_STATE.READY &&
		! unavailable &&
		newCountQuery.data !== undefined;
	// The ignored counter shows when the found one would, and a failed read hides it alone.
	const showIgnoredCount =
		listState === LIST_STATE.READY &&
		! unavailable &&
		! ignoredCountQuery.isError &&
		ignoredCountQuery.data !== undefined;

	// The deleted-files counter shows once that list was read; a failed read hides it alone.
	const showDeletedCount =
		! deletedQuery.isError && deletedQuery.data !== undefined;

	// Reset to page 1 when the tab / severity / area / run / page size changes.
	useEffect( () => {
		setPage( 1 );
	}, [ active, runId, severity, area, perPage ] );

	// A later page that never loaded has no pagination to leave it by. A failed
	// refetch keeps its rows and pagination, so it stays where it is.
	const pageFailed = listQuery.isError && ! listQuery.data;
	useEffect( () => {
		if ( pageFailed && page > 1 ) {
			setPage( 1 );
		}
	}, [ pageFailed, page ] );

	// Current page emptied (last item ignored/deleted) but data remains — step
	// back so the user lands on a non-empty page.
	useEffect( () => {
		if ( ! loading && issues.length === 0 && total > 0 && page > 1 ) {
			setPage( ( p ) => p - 1 );
		}
	}, [ loading, issues.length, total, page ] );

	// Errors surface via the global mutation error toast; success is quiet
	// (a status flip). mark_fixed toasts its success via the mutation's meta.
	const handleIgnore = ( id, status = ISSUE_STATUS.IGNORED ) =>
		updateMutation.mutate( { id, status } );

	const handleUnignore = ( id ) =>
		updateMutation.mutate( { id, status: ISSUE_STATUS.NEW } );

	const handleAction = useCallback(
		( actionId, issue ) => {
			switch ( actionId ) {
				case 'view_file':
				case 'view_diff':
					openIssueView( actionId, issue );
					break;
				case 'delete_file':
					setPendingDelete( issue );
					break;
				case 'repair_file':
					setPendingRepair( issue );
					break;
				case 'mark_fixed':
					deleteMutation.mutate( issue.id, {
						onSuccess: () => onIssueDeleted?.( issue ),
					} );
					break;
				default:
					break;
			}
		},
		[ deleteMutation, onIssueDeleted ]
	);

	// The Delete/Repair dialogs run the mutation themselves; on success we just
	// reconcile local state and refetch the list.
	const handleDeleteSuccess = ( issue ) => {
		setPendingDelete( null );
		onIssueDeleted?.( issue );
		invalidate();
	};

	const handleRepairSuccess = ( issue ) => {
		setPendingRepair( null );
		onIssueDeleted?.( issue );
		invalidate();
	};

	return {
		active,
		setActive,
		issues,
		unavailable,
		noRun,
		listState,
		showCount,
		newCount,
		showIgnoredCount,
		ignoredCount,
		showDeletedCount,
		deletedCount,
		total,
		page,
		setPage,
		perPage,
		setPerPage,
		severity,
		setSeverity,
		area,
		setArea,
		componentView,
		pendingDelete,
		setPendingDelete,
		pendingRepair,
		setPendingRepair,
		handleIgnore,
		handleUnignore,
		handleAction,
		handleDeleteSuccess,
		handleRepairSuccess,
		openFullLog: () => openScanLog( runId ),
	};
};
