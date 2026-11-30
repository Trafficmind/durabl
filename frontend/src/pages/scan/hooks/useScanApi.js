import {
	keepPreviousData,
	useQuery,
	useMutation,
	useMutationState,
	useQueryClient,
} from '@tanstack/react-query';
import {
	getScanStatus,
	getScanReputation,
	getScanRun,
	startScan,
	stopScan,
	getIgnoredIssues,
	updateScanIssue,
	updateScanResult,
	ignoreScanResults,
	deleteScanIssue,
	getScanResults,
	getDeletedFiles,
	restoreDeletedFile,
	getScanInventory,
	installScanUpdates,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
export { useScanSettings } from 'hooks/useScanSettings';
import {
	SCAN_STATUS,
	ISSUE_STATUS,
	IGNORE_RESULTS_MAX_IDS,
	isMonitoringId,
} from '../constants';
import { countFindings } from '../scanAreas';

// Build the shared issue-list query params, dropping an empty severity or area filter.
const issueParams = ( { page, perPage, severity, component } ) => ( {
	page,
	per_page: perPage,
	...( severity ? { severity } : {} ),
	...( component ? { component } : {} ),
} );

export const DONE_STATUSES = new Set( [
	SCAN_STATUS.COMPLETED,
	SCAN_STATUS.FAILED,
	SCAN_STATUS.STOPPED,
	SCAN_STATUS.TIMED_OUT,
] );

// ── Status + run ──────────────────────────────────────────────────────────────

export const useScanStatus = ( { scanActive } ) =>
	useQuery( {
		queryKey: queryKeys.scanStatus(),
		queryFn: getScanStatus,
		// Poll every 2 s only while a scan is active — either flagged locally
		// (optimistic start) or the backend still reports it locked/running.
		// Once settled the interval returns false so polling STOPS instead of
		// running forever when idle. A later fetch that reports locked/running
		// (self-heal / a scan settling) resumes the 2 s cadence on its own.
		refetchInterval: ( query ) => {
			const data = query.state.data;
			const active =
				scanActive ||
				!! data?.is_locked ||
				!! data?.is_stopping ||
				data?.status === SCAN_STATUS.RUNNING;
			return active ? 2000 : false;
		},
	} );

// Reputation-card snapshots (spamvertising + spam_check), persisted server-side
// on every scan run. Polls at 2s while a scan is active so the cards fill in as
// those two checks (run #1/#2, early in the run) complete, then stops — the
// last snapshot stays cached until the next run.
export const useScanReputation = ( { scanActive } = {} ) =>
	useQuery( {
		queryKey: queryKeys.scanReputation(),
		queryFn: getScanReputation,
		refetchInterval: scanActive ? 2000 : false,
	} );

// The run object carries no live progress the UI shows mid-scan (the gauge,
// stages and log all read from scanStatus) — only finished_at/counts, which
// matter once. So it does NOT poll: the initial fetch covers the open run and
// useScanOverview's completion effect refetches it once when the scan settles.
// Polling it every 2s would just duplicate that single completion fetch.
export const useScanRun = ( { runId } ) =>
	useQuery( {
		queryKey: queryKeys.scanRun( runId ),
		queryFn: () => getScanRun( runId ),
		enabled: !! runId,
		refetchInterval: false,
	} );

// ── Start / stop ──────────────────────────────────────────────────────────────

export const useScanActionMutations = () => {
	const qc = useQueryClient();

	const startMutation = useMutation( {
		mutationFn: startScan,
		// A start failure has no surface of its own any more — the shared error
		// toast is it.
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.scanStatus() } ),
	} );

	const stopMutation = useMutation( {
		mutationFn: ( { runId } ) => stopScan( runId ),
		// `useScanActions` handles exactly one failure itself: the run was
		// already stopped elsewhere, which it reconciles by re-reading status —
		// nothing went wrong, so nothing to say. Every other refusal still
		// toasts.
		meta: { skipErrorToast: ( err ) => err?.code === 'scan_not_running' },
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.scanStatus() } ),
	} );

	return { startMutation, stopMutation };
};

// ── Browser-driven advance (top, server-independent driver) ────────────────────

// ── Issues ────────────────────────────────────────────────────────────────────

// Background detections land between scans, so the Scan Results reads are re-read
// once a minute while shown.
const MONITORING_REFRESH_MS = 60000;

// A running scan writes its issues chunk by chunk (`ScanRunService`), so while it
// runs the Scan Results reads follow the status poll's cadence
// (`hooks/useScanStatusApi.js`) and show what the run has found so far.
const SCAN_POLL_MS = 2000;

const resultsRefresh = ( scanActive ) =>
	scanActive ? SCAN_POLL_MS : MONITORING_REFRESH_MS;

// The inventory calls `get_plugins()` and `wp_get_themes()` on every read, so
// mid-scan it is re-read more slowly than the findings, leaving a single-worker
// host free for the scan's own `/advance` requests.
const INVENTORY_SCAN_POLL_MS = 10000;

const inventoryRefresh = ( scanActive ) =>
	scanActive ? INVENTORY_SCAN_POLL_MS : MONITORING_REFRESH_MS;

// The run id when there is one: Scan Results lists the background findings alone without it.
const runParam = ( runId ) => ( runId ? { run_id: runId } : {} );

// Page of Scan Results for the active tab: results = the run's NEW issues and the
// background-monitoring findings in one list (no run: the latter alone); ignored =
// every ignored issue. Keyed under `scanIssues`, so every issue invalidation reaches it.
export const useScanResultsList = ( {
	runId,
	active,
	page,
	perPage,
	severity,
	component = '',
	enabled = true,
	scanActive = false,
} ) =>
	useQuery( {
		queryKey: queryKeys.scanIssues( {
			results: true,
			runId,
			active,
			page,
			perPage,
			severity,
			component,
		} ),
		queryFn: () =>
			active === 'results'
				? getScanResults( {
						...runParam( runId ),
						status: ISSUE_STATUS.NEW,
						...issueParams( {
							page,
							perPage,
							severity,
							component,
						} ),
				  } )
				: getIgnoredIssues(
						issueParams( { page, perPage, severity } )
				  ),
		enabled,
		refetchInterval:
			active === 'results' ? resultsRefresh( scanActive ) : false,
	} );

// One read of the open findings of both sources, counted per area (core, php, plugin,
// theme) with each area's severity split. The area tiles, the per-area strip and the
// "Results Found" counter all draw on it, so the three share one request.
const areaCountsQuery = ( { runId, enabled = true, scanActive = false } ) => ( {
	queryKey: queryKeys.scanIssues( {
		results: true,
		runId,
		areaCounts: true,
	} ),
	queryFn: () =>
		getScanResults( {
			...runParam( runId ),
			status: ISSUE_STATUS.NEW,
			per_page: 1,
			with_counts: 1,
		} ),
	enabled,
	refetchInterval: resultsRefresh( scanActive ),
} );

// The open findings per area, each with its severity split — the area tiles and the
// per-area summary strip.
export const useScanAreaCounts = ( {
	runId,
	enabled = true,
	scanActive = false,
} ) =>
	useQuery( {
		...areaCountsQuery( { runId, enabled, scanActive } ),
		select: ( res ) => res?.counts_by_component ?? null,
	} );

// ── Inventory + updates ───────────────────────────────────────────────────────

// Installed components with their pending updates, and the run's open findings
// grouped under each plugin and theme. It changes on an update made here (the
// mutation invalidates it), on a background detection and while a scan files
// findings under its components.
//
// One timer per key: every observer keeps its own `refetchInterval`, so two
// polling observers mounted at different moments re-read the same route twice
// per interval (TM-3376). The area strip's observer (`useScanAreas`) polls; an
// observer mounted inside it passes `poll: false` and follows the cache.
export const useScanInventory = ( {
	runId,
	enabled = true,
	scanActive = false,
	poll = true,
} ) =>
	useQuery( {
		queryKey: queryKeys.scanInventory( runId ?? null ),
		queryFn: () => getScanInventory( runId ? { run_id: runId } : {} ),
		enabled,
		// Its rows carry the background findings too, re-read with the area tiles.
		refetchInterval: poll && inventoryRefresh( scanActive ),
	} );

export const useScanUpdateMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationKey: queryKeys.scanUpdates(),
		mutationFn: ( { type, items } ) => installScanUpdates( type, items ),
		// A request cut off mid-install does not mean nothing was installed.
		meta: {
			errorToast: __(
				'The updates could not be confirmed. The list shows what is installed now.'
			),
		},
		// The server closes the update findings an installed update resolves and
		// recounts the run, so the findings and the run go stale with the inventory —
		// after a failed request too, which a proxy may have cut off mid-install.
		// Security Tasks is re-read by the shared MutationCache after a success;
		// invalidating it here as well cancelled that read in flight and sent the
		// same route a second time (TM-3376). A failure is not seen there, so it
		// is invalidated here only then.
		onSettled: ( _data, error ) => {
			qc.invalidateQueries( { queryKey: queryKeys.scanInventoryAll() } );
			qc.invalidateQueries( { queryKey: queryKeys.scanIssuesAll() } );
			qc.invalidateQueries( { queryKey: queryKeys.scanRunAll() } );
			if ( error ) {
				qc.invalidateQueries( { queryKey: queryKeys.securityTasks() } );
			}
		},
	} );
};

// Every update install running on the page, whichever button started it.
export const useScanUpdatesPending = () =>
	useMutationState( {
		filters: { mutationKey: queryKeys.scanUpdates(), status: 'pending' },
		select: ( mutation ) => mutation.state.variables,
	} );

// "Results Found (n)": the open findings of both sources, under the severity
// filter — the Scan Results list total. Summed from the per-area counts the area tiles
// already read (the same query key, so one request), not asked for again.
export const useScanResultsCount = ( {
	runId,
	severity,
	enabled = true,
	scanActive = false,
} ) =>
	useQuery( {
		...areaCountsQuery( { runId, enabled, scanActive } ),
		// One timer per key: the area tiles' observer (`useScanAreaCounts`)
		// re-reads it, and this counter follows the cache.
		refetchInterval: false,
		select: ( res ) => countFindings( res?.counts_by_component, severity ),
	} );

// "Ignored Results (n)": every ignored issue under the severity filter, read as the
// `total` of a one-row page. Keyed under `scanIssues`, so every issue invalidation reaches it.
export const useScanIgnoredCount = ( { severity, enabled = true } ) =>
	useQuery( {
		queryKey: queryKeys.scanIssues( { ignoredCount: true, severity } ),
		queryFn: () =>
			getIgnoredIssues(
				issueParams( { page: 1, perPage: 1, severity } )
			),
		enabled,
		select: ( res ) => res?.total ?? 0,
	} );

export const useScanIssueMutations = () => {
	const qc = useQueryClient();
	// Repair, Delete file, Mark as fixed and Ignore change a finding, so the stage
	// cards (the live status's per-check totals) and the run's counters, which the
	// server recounts, go stale with the list.
	const invalidateScanData = () => {
		qc.invalidateQueries( { queryKey: queryKeys.scanIssuesAll() } );
		qc.invalidateQueries( { queryKey: queryKeys.scanInventoryAll() } );
		qc.invalidateQueries( { queryKey: queryKeys.scanStatus() } );
		qc.invalidateQueries( { queryKey: queryKeys.scanRunAll() } );
		// A deleted file leaves a restorable copy: the Deleted Files list gains it.
		qc.invalidateQueries( { queryKey: queryKeys.scanDeletedFiles() } );
	};
	// For a change made outside these mutations (a direct API call), which the
	// shared MutationCache does not see: Security Tasks goes stale too.
	const invalidate = () => {
		invalidateScanData();
		qc.invalidateQueries( { queryKey: queryKeys.securityTasks() } );
	};

	// A background-monitoring row is ignored through its own route.
	const updateFinding = ( id, status ) =>
		isMonitoringId( id )
			? updateScanResult( id, status )
			: updateScanIssue( id, status );

	const updateMutation = useMutation( {
		mutationFn: ( { id, status } ) => updateFinding( id, status ),
		// The shared MutationCache re-reads Security Tasks after a success.
		onSuccess: invalidateScanData,
	} );

	// Ignores several findings in one user action (a plugin or theme row's
	// "Don't show again") through one bulk request, `POST /scanner/results/ignore`,
	// which takes scan issues and background-monitoring rows alike. The edge
	// rate-limits each route apart and bans the admin's IP address past 30
	// requests per second, and every finding's own PATCH is a route of its own,
	// so one PATCH per finding banned the admin on a component with 60 or more
	// findings (TM-3376). More findings than one request carries go in requests
	// of IGNORE_RESULTS_MAX_IDS, one after another, never in parallel. One
	// mutation, so the shared MutationCache and the invalidation below run once
	// per action. Takes the ids, or `{ ids, status }` to snooze them instead
	// (`ignored_until`, the row's "Snooze").
	//
	// Partial failure: every request is sent, whatever the earlier ones
	// answered. If any finding failed — reported in a request's `failed`, or a
	// request refused as a whole — the mutation fails with the first error, so
	// the shared error toast is shown once. The data is re-read once either
	// way, since the findings that were ignored changed it.
	const ignoreManyMutation = useMutation( {
		mutationFn: async ( variables ) => {
			const { ids, status = ISSUE_STATUS.IGNORED } = Array.isArray(
				variables
			)
				? { ids: variables }
				: variables;
			let failure = null;
			for (
				let start = 0;
				start < ids.length;
				start += IGNORE_RESULTS_MAX_IDS
			) {
				try {
					const answer = await ignoreScanResults(
						ids.slice( start, start + IGNORE_RESULTS_MAX_IDS ),
						status
					);
					failure = failure ?? answer?.failed?.[ 0 ] ?? null;
				} catch ( error ) {
					failure = failure ?? error;
				}
			}
			if ( failure ) {
				throw failure;
			}
		},
		meta: {
			errorToast: __(
				'Not every finding could be ignored. The list shows the current state.'
			),
		},
		// The shared MutationCache re-reads Security Tasks after a success; a
		// failure is not seen there, so it is invalidated here only then.
		onSettled: ( _data, error ) => {
			invalidateScanData();
			if ( error ) {
				qc.invalidateQueries( { queryKey: queryKeys.securityTasks() } );
			}
		},
	} );

	const deleteMutation = useMutation( {
		mutationFn: ( id ) => deleteScanIssue( id ),
		meta: { successToast: __( 'Issue marked as fixed' ) },
		// The shared MutationCache re-reads Security Tasks after a success.
		onSuccess: invalidateScanData,
	} );

	return { updateMutation, ignoreManyMutation, deleteMutation, invalidate };
};

// ── Deleted files (the restorable copies of what the scanner deleted) ─────────

// Not polled: the list changes only by this page's own delete and restore, which
// invalidate it. A failed read throws, so the tab says "unavailable" instead of "none".
// One page per read, and `total` counts every page: the tab pages through the copies and the
// counter reads one row for the total alone.
export const useScanDeletedFiles = ( {
	page = 1,
	perPage = 25,
	enabled = true,
} = {} ) =>
	useQuery( {
		queryKey: queryKeys.scanDeletedFiles( { page, perPage } ),
		queryFn: () => getDeletedFiles( { page, per_page: perPage } ),
		placeholderData: keepPreviousData,
		enabled,
	} );

export const useRestoreDeletedFileMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( id ) => restoreDeletedFile( id ),
		// The restore dialog shows the server's refusal itself, in the dialog.
		meta: { skipErrorToast: true },
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.scanDeletedFiles() } ),
	} );
};
