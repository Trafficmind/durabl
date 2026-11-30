import { SignInOverview } from '../components/SignInOverview';
import { SignInTodo } from '../components/SignInTodo';
import { TwoFactorSettingsCard } from '../components/TwoFactorSettingsCard';
import { PasskeysSettingsCard } from '../components/PasskeysSettingsCard';
import { GeneralSettingsCard } from '../components/GeneralSettingsCard';
import { CustomLoginSettingsCard } from '../components/CustomLoginSettingsCard';
import { BruteForceSettingsCard } from '../components/BruteForceSettingsCard';
import { RecaptchaSettingsCard } from '../components/RecaptchaSettingsCard';
import { WooCommerceSettingsCard } from '../components/WooCommerceSettingsCard';
import { SettingsActions } from '../components/SettingsActions';
import { useSettingsDraft } from '../SettingsDraft';

import styles from './styles.module.css';

/**
 * Login Security → Settings, in page order (pinned by
 * test/LoginSecuritySettings.test.js). The draft the cards edit lives in
 * `SettingsDraft` around the whole page; the unsaved-changes bar that saves or
 * discards it is the tab's last element.
 */
export const LoginSecuritySettings = () => {
	const draft = useSettingsDraft();

	return (
		// Holds the cards for the draft's refused save, which focuses the field
		// the server named; laid out as if it were not there.
		<div ref={ draft?.formRef } className={ styles.cards }>
			<div className={ styles.row }>
				<SignInOverview />
				<SignInTodo />
			</div>
			<TwoFactorSettingsCard />
			<PasskeysSettingsCard />
			<GeneralSettingsCard />
			<CustomLoginSettingsCard />
			<BruteForceSettingsCard />
			<RecaptchaSettingsCard />
			<WooCommerceSettingsCard />
			<SettingsActions />
		</div>
	);
};
