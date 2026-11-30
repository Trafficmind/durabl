import { __ } from 'lib/i18n';
import { canManageNetwork } from 'lib/networkScope';
import { useScanReputation } from '../../../../hooks/useScanApi';
import {
	hasDomainRunRows,
	projectDomainStatus,
} from '../../../hooks/reputationCardData';
import {
	belongsToCurrentRun,
	couldNotCheck,
} from '../../../hooks/scanCardHelpers';
import { reputationOff } from '../../../hooks/reputationOff';

const { adminUrls = {} } = window.durabl ?? {};

// Where the add-on is bought.
const plansUrl = adminUrls.plans ?? 'admin.php?page=durabl-plans';

/**
 * Domain Status card logic: projects the stored domain-reputation snapshot
 * (`SpamvertisingCheck`) into one verdict per provider. While a scan runs the
 * snapshot is polled, so the verdicts update in place.
 *
 * Only a snapshot whose `run_id` matches the page's current run shows real
 * verdicts — the snapshot is never cleared when a new scan starts, so a
 * leftover from a prior run must not read as this run's answer.
 *
 * `upsell` names the note under locked rows: `upgrade` without the
 * `domain_reputation` capability (the button only for someone who can buy it),
 * `rescan` once it is held while the snapshot still predates it, `null` with no
 * locked row. The upgrade note and button stay generic, which reads right with
 * or without a paid plan, and the button leads to the Plans page, where every
 * paywall leads.
 * Without a result of the current run the card still lists the providers —
 * the panel's current list (the backend's `catalogue`), else the prior
 * snapshot's — with no verdict: an empty circle, a padlock for one the plan
 * does not cover, or a grey `Couldn’t check` pill for every checkable one when a finished run
 * that included the check left no result (`unavailable`). With no provider to name, `unavailable` makes the
 * card say "Could not check" rather than "Not scanned yet". `off` (with `onEnable`)
 * says the checks do not run at all without their consent
 * (`reputationOff`); the providers stay listed, every one without a verdict.
 *
 * @param {Object}  root0              Args.
 * @param {boolean} root0.scanActive   Whether a scan is currently running.
 * @param {?number} root0.currentRunId The run the page currently displays.
 * @param {boolean} root0.isPremium    Whether the plan has `domain_reputation`.
 * @param {boolean} root0.checkInRun   Whether that run included Spamvertising.
 */
export const useDomainStatusCard = ( {
	scanActive,
	currentRunId,
	isPremium,
	checkInRun,
} = {} ) => {
	const { data } = useScanReputation( { scanActive } );
	const offState = reputationOff( data );
	const snap = data?.spamvertising ?? null;
	const matched = belongsToCurrentRun( snap?.run_id, currentRunId );

	const unavailable = couldNotCheck( {
		loaded: undefined !== data,
		hasRows: hasDomainRunRows( snap, matched ),
		scanActive,
		currentRunId,
		checkInRun,
	} );

	const { hasLocked, ...card } = projectDomainStatus(
		snap,
		matched,
		scanActive,
		{
			catalogue: data?.catalogue?.spamvertising,
			failed: unavailable,
			off: offState.off,
		}
	);

	let upsell = null;
	if ( hasLocked ) {
		upsell = isPremium ? 'rescan' : 'upgrade';
	}
	if ( 'upgrade' === upsell && ! canManageNetwork() ) {
		upsell = 'note';
	}

	const upgradeText = __(
		'Choose a paid plan to see how other providers classify your domain'
	);
	const unlockLabel = __( 'Unlock all checks' );

	const handleUnlock = () => window.location.assign( plansUrl );

	return {
		...card,
		upsell,
		unavailable,
		upgradeText,
		unlockLabel,
		handleUnlock,
		...offState,
	};
};
