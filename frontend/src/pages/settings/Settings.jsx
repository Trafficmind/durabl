import { PageHeader } from 'components/PageHeader';
import { QuickActionSets } from 'components/QuickActionsMenu';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';
import { Note } from 'components/Note';
import { __ } from 'lib/i18n';
import { SettingsGeneral } from './general';
import { SettingsHardening } from './hardening';
import { SettingsHeaders } from './headers';
import { SettingsNotifications } from './notifications';
import { SettingsOrigin } from './origin';
import {
	ConnectAccountDialog,
	DisconnectAccountModal,
	useConnectAccount,
} from './components/ConnectAccountDialog';
import {
	UnsavedChangesBar,
	UnsavedChangesProvider,
} from 'components/UnsavedChanges';
import { useCheckoutReturn } from './hooks/useCheckoutReturn';
import { useSettingsTabs } from './hooks/useSettingsTabs';
import { SettingsTabs, TAB_LABEL, TAB_SUBTITLE } from './tabs';
import styles from './settings.module.css';

const TAB_CONTENT = {
	[ SettingsTabs.GENERAL ]: SettingsGeneral,
	[ SettingsTabs.HARDENING ]: SettingsHardening,
	[ SettingsTabs.HEADERS ]: SettingsHeaders,
	[ SettingsTabs.NOTIFICATIONS ]: SettingsNotifications,
	[ SettingsTabs.ORIGIN ]: SettingsOrigin,
};

/**
 * Settings (Settings design, tabbed board): the shared page header — the WAF
 * summary, Quick actions and the account every page has — with the open tab's
 * title and the tab bar; then that tab; then the "Unsaved changes" bar while a
 * form holds an edit.
 */
export const Settings = () => {
	// The other half of the checkout: the buyer returns to this page, so the
	// license is re-read here.
	const checkoutReturn = useCheckoutReturn();
	const { tab, setTab, tabs, mounted, landing } = useSettingsTabs();
	// One Connect dialog for the page, opened by the activation banner and by the
	// header's account block — which, once connected, opens the Disconnect
	// confirmation instead, as does the banner's step in a domain conflict.
	const connection = useConnectAccount();

	return (
		<UnsavedChangesProvider onReveal={ setTab }>
			<PageContainer direction="column">
				<PageHeader
					title={ TAB_LABEL[ tab ] }
					subtitle={ TAB_SUBTITLE[ tab ] }
					showPeriod={ false }
					quickActions={ QuickActionSets.SETTINGS }
					onConnect={ connection.openAccount }
				>
					<SegmentedTabs
						tabs={ tabs }
						activeKey={ tab }
						onSelect={ setTab }
						label={ __( 'Settings sections' ) }
					/>
				</PageHeader>
				<PageErrorBanner />
				{ checkoutReturn.refused && (
					<Note
						tone="caution"
						description={ __(
							'Your bank or wallet did not confirm it, and nothing was charged. Try again from Plans.'
						) }
						onClose={ checkoutReturn.dismiss }
						fill
					>
						{ __( 'The payment was not completed' ) }
					</Note>
				) }
				{ checkoutReturn.processing && (
					<Note
						description={ __(
							'Your plan switches on as soon as the payment is confirmed.'
						) }
						fill
					>
						{ __( 'Your payment is being processed' ) }
					</Note>
				) }
				{ checkoutReturn.late && (
					<Note
						description={ __(
							'Your plan switches on as soon as the payment is confirmed. Reload the page in a few minutes.'
						) }
						onClose={ checkoutReturn.dismiss }
						fill
					>
						{ __( 'Your payment is still being processed' ) }
					</Note>
				) }
				{ mounted.map( ( key ) => {
					const Content = TAB_CONTENT[ key ];
					return (
						<div
							key={ key }
							role="tabpanel"
							aria-label={ TAB_LABEL[ key ] }
							className={ styles.panel }
							hidden={ key !== tab }
						>
							<Content
								active={ key === tab }
								onSelectTab={ setTab }
								onConnect={ connection.show }
								onDisconnect={ connection.askDisconnect }
								landing={
									landing?.tab === key ? landing : null
								}
							/>
						</div>
					);
				} ) }
				<UnsavedChangesBar />
				<ConnectAccountDialog connect={ connection } />
				<DisconnectAccountModal
					open={ connection.confirmingDisconnect }
					busy={ connection.disconnecting }
					reportNote={ connection.disconnectReportNote }
					cancelNote={ connection.disconnectCancelNote }
					onConfirm={ connection.disconnect }
					onCancel={ connection.cancelDisconnect }
				/>
			</PageContainer>
		</UnsavedChangesProvider>
	);
};
