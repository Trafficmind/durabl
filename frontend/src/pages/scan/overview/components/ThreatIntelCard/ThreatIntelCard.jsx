import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { useThreatIntelCard } from './hooks/useThreatIntelCard';

import styles from '../../../scan.module.css';

// Each translated on its own and chosen by key, never between two `__()` calls
// (frontend/CLAUDE.md → i18n).
const TEXTS = {
	// The token is rejected: the licence reads free whatever the plan, so the
	// card claims no plan and says what to do instead.
	reconnect: __(
		"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
	),
	off: __(
		'IP reputation protection is off, so the firewall does not check visitors against the IP reputation list. Turn it on under Settings → Privacy and data.'
	),
	premium: __(
		'The firewall blocks known malicious IP addresses using an IP reputation list that is refreshed daily'
	),
	free: __(
		'Threat intelligence identifies known malicious IP addresses. On the Free plan, the feed is updated with a 30-day delay.'
	),
};

/**
 * Firewall Threat Intelligence, the box at the foot of Server IP reputation
 * (Figma 10951:92819): the IP reputation list the firewall blocks with, and how
 * fresh it is — every 30 days without `threat_intel_daily`, with the way to
 * daily updates, and daily with it. While its consent is off the layer does not
 * run, and the box says so in place of the plan's sentence, with the way to turn
 * it on in place of the upgrade.
 *
 * @param {Object}  root0
 * @param {boolean} root0.isPremium Whether the plan has `threat_intel_daily`.
 */
export const ThreatIntelCard = ( { isPremium } ) => {
	const {
		textKey,
		canEnable,
		canUpgrade,
		upgradeLabel,
		handleEnable,
		handleUpgrade,
	} = useThreatIntelCard( isPremium );

	return (
		<div className={ `${ styles.repUpsell } ${ styles.intelUpsell }` }>
			<div className={ styles.intelText }>
				<span className={ styles.intelTitle }>
					{ __( 'Firewall threat intelligence' ) }
				</span>
				<span className={ styles.repUpsellText }>
					{ TEXTS[ textKey ] }
				</span>
			</div>
			{ canEnable && (
				<Button
					className={ styles.repUpsellAction }
					onClick={ handleEnable }
				>
					{ __( 'Turn On in Settings' ) }
				</Button>
			) }
			{ canUpgrade && (
				<Button
					className={ styles.repUpsellAction }
					onClick={ handleUpgrade }
				>
					{ upgradeLabel }
				</Button>
			) }
		</div>
	);
};
