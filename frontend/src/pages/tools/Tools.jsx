import { __ } from 'lib/i18n';

import { KeyRoundIcon, LockLucideIcon, SearchIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { PageHeader } from 'components/PageHeader';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { TABS } from './constants';
import LiveTraffic from './components/LiveTraffic';
import { ToolsAuditLog } from './auditLog';
import { ToolsDatabase } from './database';
import { ToolsImportExport } from './importExport';
import { ToolsSettings } from './settings';
import { ToolsSiteInformation } from './siteInformation';
import {
	MaintenanceModePanel,
	PasswordGeneratorPanel,
	WhoisLookupPanel,
} from './panels';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';
import { PANELS, panelId, useToolsPage } from './hooks/useToolsPage';
import { boardStroke } from './lib/iconStroke';
import styles from './common.module.css';

const HEADER_ICON = { size: 16, strokeWidth: boardStroke( 16 ) };

// The header's three tools (Tools design), in the board's order. Each opens a
// floating panel, or closes it when open.
const HEADER_TOOLS = [
	{
		key: PANELS.WHOIS,
		label: __( 'Whois Lookup' ),
		icon: (
			<SearchIcon
				width={ 16 }
				height={ 16 }
				strokeWidth={ boardStroke( 16 ) }
			/>
		),
	},
	{
		key: PANELS.PASSWORD,
		label: __( 'Password Generator' ),
		icon: <KeyRoundIcon size={ 16 } />,
	},
	{
		key: PANELS.MAINTENANCE,
		label: __( 'Maintenance Mode' ),
		icon: <LockLucideIcon { ...HEADER_ICON } />,
	},
];

export const Tools = () => {
	const {
		tabs,
		activeTab,
		header,
		liveTrafficFilters,
		liveTrafficKey,
		showInLiveTraffic,
		panels,
		isPanelOpen,
		togglePanel,
		editMaintenancePage,
		openDatabase,
		openClientIpSettings,
		selectTab,
	} = useToolsPage();

	return (
		<PageContainer direction="column">
			<PageHeader
				title={ header.title }
				subtitle={ header.subtitle }
				showPeriod={ false }
				actions={ HEADER_TOOLS.map( ( tool ) => (
					<Button
						key={ tool.key }
						variant="secondary"
						icon={ tool.icon }
						ariaExpanded={ isPanelOpen( tool.key ) }
						ariaControls={
							isPanelOpen( tool.key )
								? panelId( tool.key )
								: undefined
						}
						onClick={ () => togglePanel( tool.key ) }
					>
						{ tool.label }
					</Button>
				) ) }
				className={ styles.pageHeader }
			>
				<SegmentedTabs
					tabs={ tabs }
					activeKey={ activeTab }
					onSelect={ selectTab }
					label={ __( 'Tools tabs' ) }
				/>
			</PageHeader>

			<PageErrorBanner />

			{ /* What the shared log records, the client-IP resolution and the
			     maintenance page are each one setting for the whole network. */ }
			{ activeTab === TABS.SETTINGS && <ToolsSettings /> }
			{ /* Every blog's traffic on a network. */ }
			{ activeTab === TABS.LIVE_TRAFFIC && (
				<LiveTraffic
					key={ liveTrafficKey }
					initialFilters={ liveTrafficFilters }
				/>
			) }
			{ activeTab === TABS.AUDIT_LOG && <ToolsAuditLog /> }
			{ activeTab === TABS.SITE_INFORMATION && (
				<ToolsSiteInformation
					onOpenDatabase={ openDatabase }
					onOpenClientIpSettings={ openClientIpSettings }
				/>
			) }
			{ activeTab === TABS.DATABASE && <ToolsDatabase /> }
			{ activeTab === TABS.IMPORT_EXPORT && <ToolsImportExport /> }

			{ /* The header's tools float over the page without blocking it, and
			     stay open across tab switches. Rendered in the order they were
			     opened, whichever is on top: reordering them would blur the
			     element focused inside one. */ }
			{ panels.map( ( { key, props } ) => {
				if ( PANELS.WHOIS === key ) {
					return (
						<WhoisLookupPanel
							key={ key }
							panel={ props }
							onShowInLiveTraffic={ showInLiveTraffic }
						/>
					);
				}
				if ( PANELS.PASSWORD === key ) {
					return (
						<PasswordGeneratorPanel key={ key } panel={ props } />
					);
				}
				return (
					<MaintenanceModePanel
						key={ key }
						panel={ props }
						onEditPage={ editMaintenancePage }
					/>
				);
			} ) }
		</PageContainer>
	);
};
