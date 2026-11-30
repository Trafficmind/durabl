import { useScanReputation } from '../../../../hooks/useScanApi';
import {
	hasIpResult,
	projectIpStatus,
} from '../../../hooks/reputationCardData';
import {
	belongsToCurrentRun,
	couldNotCheck,
} from '../../../hooks/scanCardHelpers';
import { reputationOff } from '../../../hooks/reputationOff';

/**
 * Server IP Reputation card logic: projects the stored IP blacklist snapshot
 * (`SpamCheck`) into one verdict per provider. The source list comes entirely
 * from the backend (the Go gateway owns which blocklists are consulted) —
 * nothing is hardcoded. While a scan runs the snapshot is polled.
 *
 * Only a snapshot whose `run_id` matches the page's current run shows real
 * verdicts. Without one the card still lists the providers — the panel's
 * current list (the backend's `catalogue`), else the prior snapshot's — with
 * no verdict:
 * an empty circle, or a grey `Couldn’t check` pill for each when a finished run that included the
 * check left no result (`unavailable`). With no provider to name, `unavailable`
 * makes the card say "Could not check" rather than "Not scanned yet". `off` (with
 * `onEnable`) says the checks do not run at all without their consent
 * (`reputationOff`); the providers stay listed, every one without a verdict.
 *
 * @param {Object}  root0              Args.
 * @param {boolean} root0.scanActive   Whether a scan is currently running.
 * @param {?number} root0.currentRunId The run the page currently displays.
 * @param {boolean} root0.checkInRun   Whether that run included Spam Check.
 */
export const useIpStatusCard = ( {
	scanActive,
	currentRunId,
	checkInRun,
} = {} ) => {
	const { data } = useScanReputation( { scanActive } );
	const offState = reputationOff( data );
	const snap = data?.spam_check ?? null;
	const matched = belongsToCurrentRun( snap?.run_id, currentRunId );

	const unavailable = couldNotCheck( {
		loaded: undefined !== data,
		hasRows: hasIpResult( snap, matched ),
		scanActive,
		currentRunId,
		checkInRun,
	} );

	return {
		...projectIpStatus( snap, matched, scanActive, {
			catalogue: data?.catalogue?.spam_check,
			failed: unavailable,
			off: offState.off,
		} ),
		unavailable,
		...offState,
	};
};
