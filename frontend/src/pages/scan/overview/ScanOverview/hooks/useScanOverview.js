import { useState, useEffect, useMemo, useRef } from '@wordpress/element';
import { useFeatureGate } from 'hooks/useFeatureGate';
import { FeatureKeys } from 'lib/featureKeys';
import { nextRunCheckIds, normalizeScanOptions } from 'lib/scanScore';
import {
	useScanStatus,
	useScanRun,
	useScanSettings,
	DONE_STATUSES,
} from '../../../hooks/useScanApi';
import { useScanAdvanceDriver } from './useScanAdvanceDriver';
import { RUN_STATUS, SCAN_STATUS } from '../../../constants';

const DONE_RUN_STATUSES = new Set( [
	RUN_STATUS.COMPLETE,
	RUN_STATUS.FAILED,
	RUN_STATUS.STOPPED,
	RUN_STATUS.TIMED_OUT,
] );

/**
 * Owns the Scan page orchestration: status/run polling, local scan-active
 * state, the enabled-check set derived from settings, and the action callbacks.
 */
export const useScanOverview = () => {
	const [ scanActive, setScanActive ] = useState( false );
	const [ currentRunId, setCurrentRunId ] = useState( null );
	// Scan Results' card — the Progress card's tasks bring it into view.
	const resultsRef = useRef( null );

	// The Malware Scan card is free: the local signature check it shows needs no
	// subscription (TM-2969). The reputation cards are free too (TM-2948), but
	// Domain Status asks every provider only with `domain_reputation` (Google
	// Safe Browsing alone otherwise), and the threat intelligence list is daily
	// only with `threat_intel_daily` — each card asks for its own capability.
	const { unlocked: domainReputation } = useFeatureGate(
		FeatureKeys.DOMAIN_REPUTATION
	);
	const { unlocked: dailyThreatIntel } = useFeatureGate(
		FeatureKeys.THREAT_INTEL_DAILY
	);

	// ── Queries with automatic polling while scan is active ──────────────────
	// Polls at 2s while active, then stops once the backend reports the scan
	// settled (not locked/running) — no perpetual idle polling.
	const statusQuery = useScanStatus( { scanActive } );
	const runQuery = useScanRun( { runId: currentRunId } );
	const { settingsQuery } = useScanSettings();

	const scanStatus = statusQuery.data ?? null;
	const currentRun = runQuery.data ?? null;

	// Top transport layer: when the background loopback/cron chain stalls (edge
	// WAF, single-worker), drive the scan forward from this open tab. No-op on a
	// healthy scan; the run id follows the live status so it works before the
	// currentRunId state has synced.
	useScanAdvanceDriver( {
		status: scanStatus,
		active: scanActive,
		runId: scanStatus?.run_id
			? parseInt( scanStatus.run_id, 10 )
			: currentRunId,
		// dataUpdatedAt changes on every successful poll even when the payload is
		// identical, so it — not the frozen status.updated_at — drives stall detection.
		pollTick: statusQuery.dataUpdatedAt,
	} );
	const scanOptions = useMemo(
		() => normalizeScanOptions( settingsQuery.data ),
		[ settingsQuery.data ]
	);
	const { preset, checks, intent, generalOptions } = scanOptions;

	// ── Enabled check ids, derived from the cached settings query ────────────
	const enabledCheckIds = useMemo(
		() =>
			settingsQuery.data
				? nextRunCheckIds( generalOptions, checks, intent )
				: null,
		[ checks, intent, generalOptions, settingsQuery.data ]
	);

	// Checks in scope for the run the overview is showing. The stage list is a
	// results view of the last/active run, so it must reflect that run — not live
	// settings, which only affect the next scan. The backend freezes the
	// option->enabled map at scan start into scan_status.scan_options; map it
	// through the static option->check relationship. Falls back to live settings
	// when no run has recorded a snapshot yet (fresh install / pending), where the
	// list is a preview of the next scan.
	const runEnabledCheckIds = useMemo( () => {
		const runOptions = scanStatus?.scan_options;
		if ( ! runOptions || Object.keys( runOptions ).length === 0 ) {
			return enabledCheckIds;
		}
		return new Set(
			generalOptions
				.filter( ( opt ) => runOptions[ opt.id ] )
				.map( ( opt ) => opt.check_id )
		);
	}, [ scanStatus?.scan_options, generalOptions, enabledCheckIds ] );

	// ── Sync local state from status query ───────────────────────────────────
	// `is_locked` is the backend's authoritative "a scan is active" predicate
	// (running heartbeat OR a pending/running run row); it stays true while the
	// raw status option is stale, so it — not the raw status — decides polling.
	useEffect( () => {
		if ( ! scanStatus ) {
			return;
		}
		if (
			scanStatus.is_locked ||
			scanStatus.status === SCAN_STATUS.RUNNING
		) {
			setScanActive( true );
		} else if ( DONE_STATUSES.has( scanStatus.status ) ) {
			setScanActive( false );
		}
		if ( scanStatus.run_id ) {
			setCurrentRunId( parseInt( scanStatus.run_id, 10 ) );
		}
	}, [ scanStatus ] );

	// ── Fetch the closed run once so finished_at is available for the activity header.
	useEffect( () => {
		if ( ! scanStatus || ! DONE_STATUSES.has( scanStatus.status ) ) {
			return;
		}

		// The sync effect above adopts scanStatus.run_id into currentRunId;
		// wait until it has so the refetch targets the settled run's query.
		const settledRunId = scanStatus.run_id
			? parseInt( scanStatus.run_id, 10 )
			: currentRunId;
		if ( ! settledRunId || currentRunId !== settledRunId ) {
			return;
		}
		// No data yet means the enabled query's own initial fetch is already
		// delivering a fresh row — refetching here would just duplicate it.
		if ( ! currentRun ) {
			return;
		}
		if (
			currentRun.id === settledRunId &&
			DONE_RUN_STATUSES.has( currentRun.status )
		) {
			return;
		}

		runQuery.refetch();
		// Deps are intentionally narrowed to the consumed fields: the whole
		// runQuery/currentRun objects change identity on every fetch-state
		// update, which would re-run the effect (and re-refetch) needlessly.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [
		scanStatus,
		currentRunId,
		currentRun?.id,
		currentRun?.status,
		runQuery.refetch,
	] );

	// ── Stop polling once the run query reports a finished status ────────────
	// Guard on the backend lock: a terminal currentRun must not stop polling
	// while a scan is still locked (e.g. currentRun points at an old run, or a
	// new run is pending) — otherwise the page latches idle and never recovers.
	useEffect( () => {
		if (
			currentRun &&
			DONE_RUN_STATUSES.has( currentRun.status ) &&
			! scanStatus?.is_locked
		) {
			setScanActive( false );
		}
	}, [ currentRun, scanStatus?.is_locked ] );

	// ── Callbacks for ScanTypeCard's Start/Stop button (optimistic UI updates) ──
	const handleScanStarted = ( run ) => {
		setCurrentRunId( run.id );
		setScanActive( true );
	};

	// A stop (or one found already made elsewhere) moves nothing here: the status
	// re-read names the run to show — the stopped one may have given way to the last
	// complete run and been deleted — and the sync effect above adopts it together
	// with the idle state, so the paused reads resume on that run, never the old id.
	const handleScanSettled = () => {
		statusQuery.refetch();
	};

	const handleIssueDeleted = () => {
		// currentRun counter update stays local — no refetch needed
		runQuery.refetch();
	};

	return {
		// The malware card's progress chart draws the status payload.
		statusUnavailable: statusQuery.isError,
		scanStatus,
		currentRun,
		currentRunId,
		noRun: !! scanStatus && ! scanStatus.run_id,
		// A failed refetch keeps the data it last read; only a read that never succeeded is unavailable.
		runUnavailable:
			( statusQuery.isError && ! statusQuery.data ) ||
			( runQuery.isError && ! runQuery.data ),
		preset,
		checks,
		runEnabledCheckIds,
		scanActive,
		domainReputation,
		dailyThreatIntel,
		handleScanStarted,
		handleScanSettled,
		handleIssueDeleted,
		resultsRef,
		handleShowResults: () =>
			resultsRef.current?.scrollIntoView( {
				behavior: 'smooth',
				block: 'start',
			} ),
	};
};
