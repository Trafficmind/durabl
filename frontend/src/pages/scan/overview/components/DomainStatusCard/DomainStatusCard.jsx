import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { ReputationCard } from '../../../common/ReputationCard';
import styles from '../../../scan.module.css';
import { useDomainStatusCard } from './hooks/useDomainStatusCard';

/**
 * Domain Status card (Figma 10406:63703): the site's domain against each
 * reputation provider, from the server-side snapshot. Without the
 * `domain_reputation` capability the gateway checks Google Safe Browsing alone
 * and returns the other providers locked; they are listed with a padlock and a
 * note leading to the add-on that grants it.
 *
 * @param {Object}  root0              Props.
 * @param {boolean} root0.scanActive   Whether a scan is currently running.
 * @param {?number} root0.currentRunId The run the page currently displays.
 * @param {boolean} root0.isPremium    Whether the plan has `domain_reputation`.
 * @param {boolean} root0.checkInRun   Whether that run included Spamvertising.
 */
export const DomainStatusCard = ( {
	scanActive,
	currentRunId,
	isPremium,
	checkInRun,
} ) => {
	const {
		rows,
		upsell,
		unavailable,
		upgradeText,
		unlockLabel,
		handleUnlock,
		off,
		onEnable,
	} = useDomainStatusCard( {
		scanActive,
		currentRunId,
		isPremium,
		checkInRun,
	} );

	return (
		<ReputationCard
			title={ __( 'Domain reputation' ) }
			rows={ rows }
			unavailable={ unavailable }
			off={ off }
			onEnable={ onEnable }
			footer={
				upsell && (
					<div className={ styles.repUpsell }>
						<span className={ styles.repUpsellText }>
							{ upsell === 'rescan'
								? __(
										'Run a new scan to see how every provider classifies your domain'
								  )
								: upgradeText }
						</span>
						{ upsell === 'upgrade' && (
							<Button
								className={ styles.repUpsellAction }
								onClick={ handleUnlock }
							>
								{ unlockLabel }
							</Button>
						) }
					</div>
				)
			}
		/>
	);
};
