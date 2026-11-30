import { __ } from 'lib/i18n';
import { ReputationCard } from '../../../common/ReputationCard';
import { useIpStatusCard } from './hooks/useIpStatusCard';

/**
 * Server IP Reputation card (Figma 10406:64277) — free on every plan: the
 * server's outbound IP against each blocklist, from the server-side snapshot.
 *
 * @param {Object}  root0              Props.
 * @param {boolean} root0.scanActive   Whether a scan is currently running.
 * @param {?number} root0.currentRunId The run the page currently displays.
 * @param {boolean} root0.checkInRun   Whether that run included Spam Check.
 * @param {*}       [root0.bottom]     Drawn at the card's foot (the firewall
 *                                     threat intelligence box).
 */
export const IpStatusCard = ( {
	scanActive,
	currentRunId,
	checkInRun,
	bottom = null,
} ) => {
	const { rows, unavailable, off, onEnable } = useIpStatusCard( {
		scanActive,
		currentRunId,
		checkInRun,
	} );

	return (
		<ReputationCard
			title={ __( 'Server IP reputation' ) }
			rows={ rows }
			unavailable={ unavailable }
			off={ off }
			onEnable={ onEnable }
			bottom={ bottom }
		/>
	);
};
