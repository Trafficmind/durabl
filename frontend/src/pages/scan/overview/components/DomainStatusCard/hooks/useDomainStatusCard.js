import { __ } from 'lib/i18n';
import { canManageNetwork } from 'lib/networkScope';
import { reconnectUrl } from 'lib/installationState';
import {
	useHeldByAnotherAccount,
	useReconnectRequired,
} from 'hooks/useLicense';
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
 * locked row. The upgrade note, the padlock and the button keep the texts
 * approved for the Free plan; a paid plan without `domain_reputation` (CDN,
 * Edge protection) sees the same ones. The button leads to the Plans page,
 * where every paywall leads — except while the panel rejects the token: the
 * plan may hold every check already, so the note says why and the button
 * reconnects; and while the plan is another account's, where the note says that
 * account changes it and no button is offered.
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

	const reconnect = useReconnectRequired();
	// Another account's key: that account changes the plan, so the note says
	// so and offers nothing to buy.
	const elsewhere = useHeldByAnotherAccount();
	if ( elsewhere && 'upgrade' === upsell ) {
		upsell = 'note';
	}
	const elsewhereText = __(
		'This site’s plan belongs to another Trafficmind account. Change it from that account.'
	);
	// Each translated unconditionally; only the value is chosen.
	const sellText = __(
		'Choose a paid plan to see how other providers classify your domain'
	);
	const reconnectText = __(
		"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
	);
	const sellLabel = __( 'Unlock all checks' );
	const reconnectLabel = __( 'Reconnect account' );
	let upgradeText = sellText;
	if ( reconnect ) {
		upgradeText = reconnectText;
	} else if ( elsewhere ) {
		upgradeText = elsewhereText;
	}
	const unlockLabel = reconnect ? reconnectLabel : sellLabel;

	const handleUnlock = () =>
		window.location.assign( reconnect ? reconnectUrl() : plansUrl );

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
