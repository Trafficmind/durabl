import { __ } from 'lib/i18n';

import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';
import { PageHeader } from 'components/PageHeader';
import { QuickActionSets } from 'components/QuickActionsMenu';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { useTabbedPage } from 'hooks/useTabbedPage';
import { canManageNetwork, canManageSite } from 'lib/networkScope';
import { tabsForScope } from 'lib/tabScope';

import { TABS, TAB_LABELS, TAB_SHORT_LABELS } from './constants';
import { LoginSecurityTabsProvider } from './tabs';
import { LoginSecurityPasskeys } from './passkeys';
import { LoginSecurityMy2fa } from './my2fa';
import { LoginSecurityActivity } from './activity';
import { LoginSecuritySettings, LoginSecuritySettingsDraft } from './settings';

import styles from './common.module.css';

const TAB_ORDER = [ TABS.SETTINGS, TABS.MY_2FA, TABS.PASSKEYS, TABS.ACTIVITY ];

// What a subsite keeps: both personal tabs. Settings describes how the whole
// installation protects its login form, and its routes will demand network reach —
// mounting it on a subsite would only fetch a 403.
const SUBSITE_TABS = [ TABS.MY_2FA, TABS.PASSKEYS ];

// What an account without `manage_options` keeps: the same two personal tabs.
// Activity (Brute Force) and Settings are this *site's* administration, and
// their routes keep the ordinary `manage_options` baseline — a role a policy
// merely requires a factor from must still be able to reach its own Passkeys
// and 2FA, see `Admin::page_capability()`.
const PERSONAL_TABS = [ TABS.MY_2FA, TABS.PASSKEYS ];

// A tab with a short label carries both; CSS shows one by the screen's width.
const tabLabel = ( key ) =>
	TAB_SHORT_LABELS[ key ] ? (
		<>
			<span className={ styles.labelFull }>{ TAB_LABELS[ key ] }</span>
			<span className={ styles.labelShort }>
				{ TAB_SHORT_LABELS[ key ] }
			</span>
		</>
	) : (
		TAB_LABELS[ key ]
	);

const renderTab = ( key ) => {
	switch ( key ) {
		case TABS.PASSKEYS:
			return <LoginSecurityPasskeys />;
		case TABS.MY_2FA:
			return <LoginSecurityMy2fa />;
		case TABS.ACTIVITY:
			return <LoginSecurityActivity />;
		case TABS.SETTINGS:
			return <LoginSecuritySettings />;
		default:
			return null;
	}
};

export const LoginSecurity = () => {
	// The screen as well as the capability (`Scope::manages_network_here()`), so a
	// network administrator opening this page inside a subsite's admin sees the same
	// tabs that subsite's own administrator does. A second, independent pass narrows
	// the same way for an account without `manage_options` — the page itself is open
	// to every signed-in account, but only the two personal tabs are.
	const tabs = tabsForScope(
		tabsForScope( TAB_ORDER, canManageNetwork(), SUBSITE_TABS ),
		canManageSite(),
		PERSONAL_TABS
	);
	// A `?subpage=settings` bookmarked from the network admin falls back to the first
	// tab here rather than landing a subsite on an empty panel.
	const { activeTab, setActiveTab } = useTabbedPage( tabs );

	const onSettings = TABS.SETTINGS === activeTab;

	// The Settings draft wraps the whole page, so an edit outlives a switch to
	// another tab. Its reads wait until the tab is open.
	return (
		<LoginSecuritySettingsDraft active={ onSettings }>
			<PageContainer direction="column">
				<PageHeader
					// One header for every tab, per the design.
					title={ __( 'Login Security' ) }
					subtitle={ __(
						'Protect accounts with two-factor authentication and passkeys'
					) }
					showPeriod={ false }
					// The menu shows itself only to a screen that manages the site.
					quickActions={ QuickActionSets.LOGIN_SECURITY }
					className={ styles.pageHeader }
				>
					<SegmentedTabs
						tabs={ tabs.map( ( key ) => ( {
							key,
							label: tabLabel( key ),
						} ) ) }
						activeKey={ activeTab }
						onSelect={ setActiveTab }
						label={ __( 'Login Security tabs' ) }
					/>
				</PageHeader>

				<PageErrorBanner />

				{ /* The tabs a feature-off notice may offer to open, and the setter
				     that opens one — the panel below is a sibling of the tab bar, so
				     a notice inside it has no other way to reach either. */ }
				<LoginSecurityTabsProvider
					value={ { tabs, goToTab: setActiveTab } }
				>
					{ renderTab( activeTab ) }
				</LoginSecurityTabsProvider>
			</PageContainer>
		</LoginSecuritySettingsDraft>
	);
};
