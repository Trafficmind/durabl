import { useEffect, useRef, useCallback } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { advanceScan } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { DONE_STATUSES } from '../../../hooks/useScanApi';

// Consecutive 2 s status polls with no backend progress (updated_at unchanged)
// before we conclude the background loopback/cron transport is stuck. ~6 s.
const ADVANCE_STALL_TICKS = 3;
// Delay between browser-driven chunks once we're driving, so the loop can't
// hot-spin the server if a step returns instantly.
const ADVANCE_LOOP_DELAY_MS = 500;

const isSettledStatus = ( status ) =>
	DONE_STATUSES.has( status?.status ) ||
	( ! status?.is_locked && ! status?.is_running );

// Drives a scan forward from the open admin tab when the background transport
// (loopback / WP-Cron) is blocked — e.g. an edge WAF (Really Simple SSL, a CDN
// proxy) 403ing the self-request, or a single-worker host that can't serve a
// loopback at all. Top layer of the transport hierarchy: needs no server
// self-reach, only the admin's own authenticated request.
//
// It watches the 2 s status poll: while a scan is active but the backend's
// `updated_at` heartbeat hasn't advanced for ADVANCE_STALL_TICKS polls, it takes
// over and runs chunks back-to-back via POST /advance until the run settles. On a
// healthy scan `updated_at` advances every poll, so it never triggers and never
// interferes; even a spurious fire is a no-op thanks to the server's atomic step
// lock. Not a react-query mutation because it's a self-chaining loop, not a
// one-shot; a ref guards against starting a second loop.
//
// `pollTick` MUST be the query's `dataUpdatedAt` (fresh on every successful poll,
// even when the payload is byte-identical), NOT `status.updated_at`: a stall is by
// definition `status.updated_at` frozen, so keying the effect on it would stop the
// effect firing exactly when stall detection needs to run. The effect keys on the
// per-poll tick and compares `status.updated_at` against lastProgressRef in its body.
export const useScanAdvanceDriver = ( { status, active, runId, pollTick } ) => {
	const qc = useQueryClient();
	const lastProgressRef = useRef( null );
	const staleTicksRef = useRef( 0 );
	const drivingRef = useRef( false );
	const stopRef = useRef( false );

	// Runs chunks back-to-back until the run settles or a stop is signalled.
	// Self-managed: it updates lastProgressRef before pushing fresh status into
	// the cache, so the status-driven effect below sees "no new progress" and
	// won't tear down or restart the loop mid-flight.
	const drive = useCallback(
		async ( id ) => {
			try {
				while ( ! stopRef.current ) {
					// eslint-disable-next-line no-await-in-loop
					const fresh = await advanceScan( id );
					if ( fresh ) {
						lastProgressRef.current = fresh.updated_at ?? null;
						qc.setQueryData( queryKeys.scanStatus(), fresh );
					}
					if ( stopRef.current || isSettledStatus( fresh ) ) {
						break;
					}
					// eslint-disable-next-line no-await-in-loop
					await new Promise( ( resolve ) =>
						setTimeout( resolve, ADVANCE_LOOP_DELAY_MS )
					);
				}
			} catch {
				// Swallow: the 2 s poll and the server-side watchdog recover, and
				// the next stall detection restarts the driver if still needed.
			} finally {
				drivingRef.current = false;
				staleTicksRef.current = 0;
			}
		},
		[ qc ]
	);

	// Signal any in-flight loop to stop when the component unmounts.
	useEffect(
		() => () => {
			stopRef.current = true;
		},
		[]
	);

	// Per-poll stall detection.
	useEffect( () => {
		if ( ! active || ! runId ) {
			stopRef.current = true;
			lastProgressRef.current = null;
			staleTicksRef.current = 0;
			return;
		}

		const progress = status?.updated_at ?? null;

		// Progress advanced since the last poll → background transport is alive.
		if ( progress !== lastProgressRef.current ) {
			lastProgressRef.current = progress;
			if ( ! drivingRef.current ) {
				staleTicksRef.current = 0;
			}
			return;
		}

		// Already driving, or not stalled long enough yet.
		if ( drivingRef.current ) {
			return;
		}
		staleTicksRef.current += 1;
		if ( staleTicksRef.current < ADVANCE_STALL_TICKS ) {
			return;
		}

		// Background chain looks stuck — take over from the browser.
		drivingRef.current = true;
		stopRef.current = false;
		drive( runId );
		// Keyed on the per-poll tick, not status.updated_at — see the header note:
		// a stall freezes updated_at, so it can't be the trigger for detecting one.
		// `status` is read fresh each tick and deliberately kept out of the deps.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ pollTick, active, runId, drive ] );
};
