import { __ } from 'lib/i18n';
import classNames from 'classnames';

import { PageHeader } from 'components/PageHeader';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { PremiumUpsellModal } from 'components/PremiumUpsellModal';
import { useGate } from 'hooks/useFeatureGate';
import { useGatedPageLicenseSync } from 'lib/licenseSync';
import { useTabbedPage } from 'hooks/useTabbedPage';
import { PAGE_GATES } from 'lib/pageGates';
import { inert } from 'lib/inert';
import { useCdnConfigQuery } from './hooks/useCdnConfigApi';
import { CdnControl, CdnControlIntro, CdnControlPitch } from './control';
import { CdnStatistics } from './statistics';
import { CdnEvents } from './events';
import { CdnSettings } from './settings';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';

import styles from './cdn.module.css';

const TABS = [
	{ key: 'control', label: __( 'Control' ) },
	{ key: 'statistics', label: __( 'Statistics' ) },
	{ key: 'events', label: __( 'Events' ) },
	{ key: 'settings', label: __( 'Settings' ) },
];

// Tab keys double as the `?subpage=` slug used to deep-link a tab
// (e.g. `?page=durabl-cdn&subpage=statistics`). The first is the default
// tab and carries no param.
const TAB_KEYS = TABS.map( ( tab ) => tab.key );

// Header copy follows the active tab (the Statistics Figma frame titles the
// page itself and carries the period selector); other tabs keep the generic
// CDN header.
const TAB_HEADERS = {
	settings: {
		title: __( 'CDN Settings' ),
		subtitle: __( 'Review CDN storage and synchronization activity' ),
	},
	events: {
		title: __( 'CDN Event Log' ),
		subtitle: __(
			'Review CDN file operations, storage changes and system events'
		),
	},
	statistics: {
		title: __( 'CDN Statistics' ),
		subtitle: __( 'Review CDN storage and synchronization activity' ),
	},
};

// Control, the default tab.
const DEFAULT_HEADER = {
	title: __( 'CDN Control' ),
	subtitle: __(
		'Automatically uploads eligible static assets to Trafficmind storage and synchronizes changes'
	),
};

const renderTab = ( key, period ) => {
	switch ( key ) {
		case 'control':
			return <CdnControl />;
		case 'statistics':
			return <CdnStatistics period={ period } />;
		case 'events':
			return <CdnEvents period={ period } />;
		case 'settings':
			return <CdnSettings />;
		default:
			return null;
	}
};

export const Cdn = () => {
	const { activeTab, setActiveTab, period, setPeriod } = useTabbedPage(
		TAB_KEYS,
		{ withPeriod: true }
	);
	const { unlocked, reason, capability, loading } = useGate(
		PAGE_GATES.cdn.requires
	);
	// A gated screen always re-reads the license, so a just-bought (or
	// cancelled) add-on shows here without the page-load sync's 60s window.
	useGatedPageLicenseSync();

	// Warm the Settings config as soon as the CDN page opens (regardless of the
	// active tab), so switching Control → Settings paints the toggles at their
	// real state straight away instead of flashing the defaults while a cold fetch
	// resolves. Shares the `cdnConfig` query key with the Settings tab, so this
	// only ever fires one request.
	useCdnConfigQuery();

	if ( loading ) {
		return null;
	}

	const isControl = activeTab === 'control';

	return (
		<PageContainer direction="column" className={ styles.page }>
			<CdnControlPitch />

			<PageHeader
				className={ styles.header }
				actionsClassName={ styles.headerActions }
				title={ ( TAB_HEADERS[ activeTab ] || DEFAULT_HEADER ).title }
				subtitle={
					( TAB_HEADERS[ activeTab ] || DEFAULT_HEADER ).subtitle
				}
				showPeriod={ activeTab !== 'settings' }
				period={ period }
				onPeriodChange={ setPeriod }
			>
				<SegmentedTabs
					tabs={ TABS }
					activeKey={ activeTab }
					onSelect={ setActiveTab }
					label={ __( 'CDN sections' ) }
					className={ styles.tabs }
				/>
			</PageHeader>

			{ isControl && <CdnControlIntro /> }

			{ /* No `feature` prop: the CDN does not need a linked domain, so
			     there is no feature to name in the link-a-domain notice. */ }
			<PageErrorBanner />

			<PageContainer
				direction="column"
				className={ classNames( styles.tabContent, {
					[ styles.tabContentGated ]: reason,
				} ) }
			>
				<div
					className={ styles.lockScope }
					inert={ inert( ! unlocked ) }
				>
					{ renderTab( activeTab, period ) }
				</div>
				{ reason && (
					<PremiumUpsellModal
						reason={ reason }
						capability={ capability }
						title={ __( 'Unlock Global CDN' ) }
						subtitle={ __(
							'Deliver static assets through the CDN'
						) }
						features={ [
							__( 'Global CDN edge caching' ),
							__( 'Automatic asset synchronization' ),
							__( 'Secure SFTP credentials' ),
							__( 'Storage and bandwidth analytics' ),
							__( 'Detailed file synchronization logs' ),
						] }
					/>
				) }
			</PageContainer>
		</PageContainer>
	);
};
