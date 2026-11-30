import { __ } from 'lib/i18n';
import { useScanActionMutations } from '../../../../hooks/useScanApi';
import { SCAN_STATUS, RUN_STATUS } from '../../../../constants';

const TERMINAL_RUN_STATUSES = [
	RUN_STATUS.COMPLETE,
	RUN_STATUS.FAILED,
	RUN_STATUS.TIMED_OUT,
	RUN_STATUS.STOPPED,
];

// Start/Stop behaviour consumed by ScanTypeCard: derives the running state and
// button label, and owns start/stop with the "already stopped elsewhere" reconcile.
// A stop leaves the shown run to the status it re-reads: the stopped run may give way
// to the last complete one and be deleted, so nothing is read by its id meanwhile.
export const useScanActions = ( {
	onScanStarted,
	onScanSettled,
	scanStatus,
	currentRun,
} ) => {
	const { startMutation, stopMutation } = useScanActionMutations();
	// A stopped run's last step is still running: the server refuses a start until it ends.
	const stopping = !! scanStatus?.is_stopping;
	const loading =
		startMutation.isPending || stopMutation.isPending || stopping;

	const currentRunTerminal =
		currentRun && TERMINAL_RUN_STATUSES.includes( currentRun.status );
	// `is_locked` is the backend's source of truth for the start guard: while it
	// is true, starting a scan is refused with 409, so the button must show STOP
	// (not an enabled "start new scan") regardless of the possibly-stale raw
	// status or which run the run query happens to point at.
	const scanRunning =
		!! scanStatus?.is_locked ||
		( ! currentRunTerminal &&
			( scanStatus?.status === SCAN_STATUS.RUNNING ||
				currentRun?.status === RUN_STATUS.PENDING ||
				currentRun?.status === RUN_STATUS.RUNNING ) );

	const handleStartScan = () => {
		startMutation.mutate( undefined, {
			onSuccess: ( run ) => onScanStarted?.( run ),
		} );
	};

	const handleStopScan = () => {
		if ( ! currentRun?.id ) {
			return;
		}
		stopMutation.mutate(
			{ runId: currentRun.id },
			{
				onError: ( err ) => {
					if ( err?.code === 'scan_not_running' ) {
						onScanSettled?.();
					}
				},
			}
		);
	};

	const buttonLabel = ( () => {
		switch ( true ) {
			case scanRunning:
				return loading ? __( 'Stopping…' ) : __( 'Stop scan' );
			case stopping:
				return __( 'Stopping…' );
			case loading:
				return __( 'Starting…' );
			default:
				return __( 'Start scan' );
		}
	} )();

	return {
		scanRunning,
		stopping,
		loading,
		buttonLabel,
		handleStartScan,
		handleStopScan,
	};
};
