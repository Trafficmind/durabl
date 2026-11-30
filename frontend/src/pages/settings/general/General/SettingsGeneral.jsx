import { ActivationBanner } from '../components/ActivationBanner';
import { PendingDisconnectNotice } from '../components/PendingDisconnectNotice';
import { SetupChecklist } from '../components/SetupChecklist';
import { SettingsPrivacy } from '../components/Privacy';
import { SubscriptionCard } from '../components/SubscriptionCard';
import { DomainCard } from '../components/DomainCard';
import { useSettingsGeneral } from './hooks/useSettingsGeneral';
import styles from './styles.module.css';

/**
 * Settings → General (Settings design, tabbed board): activating Trafficmind
 * protection, the Subscription and Domain cards side by side, Getting started,
 * Privacy and data with the reset at its foot.
 *
 * @param {Object}   props
 * @param {Function} props.onSelectTab  opens a Settings tab
 * @param {Function} props.onConnect    opens the Connect account dialog
 * @param {Function} props.onDisconnect opens the Disconnect confirmation
 */
export const SettingsGeneral = ( { onSelectTab, onConnect, onDisconnect } ) => {
	const { focusSubscription, focusDomain, subscriptionLanded } =
		useSettingsGeneral();

	return (
		<>
			<PendingDisconnectNotice />
			<ActivationBanner
				onActivate={ focusSubscription }
				onConnect={ onConnect }
				onDisconnect={ onDisconnect }
				onFinishDomain={ focusDomain }
			/>
			<div className={ styles.account }>
				<SubscriptionCard landed={ subscriptionLanded } />
				<DomainCard />
			</div>
			<SetupChecklist onOpenTab={ onSelectTab } />
			<SettingsPrivacy />
		</>
	);
};
